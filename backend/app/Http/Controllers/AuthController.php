<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254', 'unique:users,email'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'unique:users,username', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'password' => ['required', 'string', 'min:8', 'max:128', 'regex:/^(?=.*[a-zA-Z])(?=.*[0-9]).+$/'],
            'full_name' => ['required', 'string', 'min:1', 'max:150'],
            'role' => ['sometimes', 'string', 'in:player,venue_owner,organizer,coach'],
        ], [
            'password.regex' => 'Password must contain both letters and digits.',
            'username.regex' => "Username may only contain letters, digits, '_', '.' and '-'.",
        ]);

        if (($data['role'] ?? 'player') === 'admin') {
            return response()->json(['detail' => 'Cannot self-assign admin role.'], 403);
        }

        $user = User::create([
            'email' => $data['email'],
            'username' => $data['username'],
            'password_hash' => Hash::make($data['password']),
            'full_name' => $data['full_name'],
            'role' => $data['role'] ?? 'player',
        ]);

        $roleName = $data['role'] ?? 'player';
        $role = Role::where('name', $roleName)->first();
        if ($role) {
            $user->roles()->attach($role->id, ['assigned_at' => now()]);
        }

        return response()->json(UserController::formatUser($user->load('roles')), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:1', 'max:128'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password_hash)) {
            return response()->json(['detail' => 'Invalid credentials.'], 401);
        }

        if (! $user->is_active) {
            return response()->json(['detail' => 'Account is locked.'], 403);
        }

        $user->update(['last_login_at' => now()]);
        $user->load('roles');

        $token = JWTAuth::fromUser($user);
        $ttl = config('jwt.ttl', 60);

        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => $ttl * 60,
            'user' => UserController::formatUser($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(UserController::buildMePayload($request->user()));
    }

    public function logout(): JsonResponse
    {
        JWTAuth::invalidate(JWTAuth::getToken());

        return response()->json(['detail' => 'Successfully logged out.']);
    }

    public function refresh(): JsonResponse
    {
        $newToken = JWTAuth::refresh(JWTAuth::getToken());

        return response()->json([
            'access_token' => $newToken,
            'token_type' => 'bearer',
            'expires_in' => config('jwt.ttl', 60) * 60,
        ]);
    }
}
