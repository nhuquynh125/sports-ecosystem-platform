<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;

class AuthAndAdminRbacTest extends FeatureTestCase
{
    public function test_register_creates_user_with_selected_role_and_rejects_duplicate_or_admin_role(): void
    {
        $suffix = uniqid();
        $res = $this->postJson('/api/v1/auth/register', [
            'email' => "newplayer_{$suffix}@example.com",
            'username' => "newplayer_{$suffix}",
            'password' => 'Secret1234',
            'full_name' => 'New Player',
            'role' => 'coach',
        ]);

        $res->assertCreated()
            ->assertJsonPath('email', "newplayer_{$suffix}@example.com")
            ->assertJsonPath('roles.0', 'coach');

        // Duplicate email rejected with 422
        $this->postJson('/api/v1/auth/register', [
            'email' => "newplayer_{$suffix}@example.com",
            'username' => "other_{$suffix}",
            'password' => 'Secret1234',
            'full_name' => 'Duplicate Email',
        ])->assertStatus(422);

        // Cannot self-assign admin role
        $this->postJson('/api/v1/auth/register', [
            'email' => "badadmin_{$suffix}@example.com",
            'username' => "badadmin_{$suffix}",
            'password' => 'Secret1234',
            'full_name' => 'Bad Admin',
            'role' => 'admin',
        ])->assertStatus(422);
    }

    public function test_login_returns_jwt_rejects_invalid_credentials_and_blocks_locked_user(): void
    {
        [$user] = $this->makeUserWithRole('player', 'login_u');

        $ok = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ]);
        $ok->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'user'])
            ->assertJsonPath('token_type', 'bearer');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPass99',
        ])->assertUnauthorized();

        $user->update(['is_active' => false]);
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertForbidden();
    }

    public function test_me_requires_valid_jwt_and_returns_authenticated_user_profile(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        [$user, $token] = $this->makeUserWithRole('organizer', 'me_u');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('email', $user->email)
            ->assertJsonPath('roles.0', 'organizer');
    }

    public function test_jwt_refresh_issues_new_token_and_logout_invalidates_token(): void
    {
        [$user] = $this->makeUserWithRole('player', 'jwt_u');

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk();

        $token = $loginRes->json('access_token');

        $refreshRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in']);

        $newToken = $refreshRes->json('access_token');
        $this->assertNotEmpty($newToken);

        $this->withHeader('Authorization', "Bearer {$newToken}")
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);

        $this->withHeader('Authorization', "Bearer {$newToken}")
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$newToken}")
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_rbac_role_guards_enforce_permissions_across_modules(): void
    {
        [, $playerToken] = $this->makeUserWithRole('player', 'rbac_p');
        [, $coachToken] = $this->makeUserWithRole('coach', 'rbac_c');
        [, $ownerToken] = $this->makeUserWithRole('venue_owner', 'rbac_o');

        // Player blocked from admin, venue owner, organizer, and coach endpoints
        $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson('/api/v1/admin/users')
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson('/api/v1/venues/owner/mine')
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$playerToken}")
            ->getJson('/api/v1/scout/athletes')
            ->assertForbidden();

        // Coach allowed on /scout/athletes but blocked on /admin/analytics
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->getJson('/api/v1/scout/athletes')
            ->assertOk();
        $this->withHeader('Authorization', "Bearer {$coachToken}")
            ->getJson('/api/v1/admin/analytics')
            ->assertForbidden();

        // Venue owner allowed on /venues/owner/mine but blocked on tournament creation
        $this->withHeader('Authorization', "Bearer {$ownerToken}")
            ->getJson('/api/v1/venues/owner/mine')
            ->assertOk();
        $this->withHeader('Authorization', "Bearer {$ownerToken}")
            ->postJson('/api/v1/tournaments', ['name' => 'Blocked Cup', 'sport_id' => 1])
            ->assertForbidden();
    }

    public function test_admin_can_lock_user_prevent_self_lock_and_update_roles(): void
    {
        [$admin, $adminToken] = $this->makeUserWithRole('admin', 'adm_ctrl');
        [$target] = $this->makeUserWithRole('player', 'tgt_ctrl');

        // Self-lock prevented
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/v1/admin/users/{$admin->id}/status", ['is_active' => false])
            ->assertStatus(400);

        // Lock target user
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/v1/admin/users/{$target->id}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('is_active', false);

        $this->assertFalse((bool) $target->fresh()->is_active);

        // Update roles and send notification
        $roleRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("/api/v1/admin/users/{$target->id}/roles", [
                'roles' => ['player', 'organizer'],
            ]);

        $roleRes->assertOk();
        $this->assertEqualsCanonicalizing(['player', 'organizer'], $roleRes->json('roles'));

        $this->assertTrue(
            Notification::where('user_id', $target->id)
                ->where('type', 'roles_updated')
                ->exists()
        );
    }
}
