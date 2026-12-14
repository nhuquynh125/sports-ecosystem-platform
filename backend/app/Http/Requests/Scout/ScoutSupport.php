<?php
namespace App\Http\Controllers\Scout\Concerns;

use App\Models\AthleteProfile;
use App\Models\ScoutingReport;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

trait ScoutSupport
{
    protected function actor(): User
    {
        return JWTAuth::parseToken()->authenticate()->loadMissing('roles');
    }

    protected function hasRole(User $user, string ...$roles): bool
    {
        return $user->roles->pluck('name')->intersect($roles)->isNotEmpty();
    }

    protected function isStaff(User $user): bool
    {
        return $this->hasRole($user, 'coach', 'admin');
    }

    /** Null when allowed, otherwise the reason. Coaches only see athletes who opted in (NFR-SEC-08). */
    protected function denyReason(User $actor, User $target): ?string
    {
        if ($actor->id === $target->id || $this->hasRole($actor, 'admin')) {
            return null;
        }
        if (!$this->hasRole($actor, 'coach')) {
            return 'Insufficient permissions';
        }
        return $target->allow_scouting ? null : 'This athlete has not allowed scouting';
    }

    protected function error(string $detail, int $status): JsonResponse
    {
        return response()->json(['detail' => $detail], $status);
    }

    protected function profilePayload(AthleteProfile $p): array
    {
        return [
            'id' => $p->id,
            'user_id' => $p->user_id,
            'user' => $p->relationLoaded('user') && $p->user ? [
                'id' => $p->user->id, 'username' => $p->user->username,
                'full_name' => $p->user->full_name, 'avatar_url' => $p->user->avatar_url,
            ] : null,
            'age' => $p->age, 'gender' => $p->gender,
            'height_cm' => $p->height_cm, 'weight_kg' => $p->weight_kg,
            'sprint_100m_sec' => $p->sprint_100m_sec, 'run_5km_min' => $p->run_5km_min,
            'vertical_jump_cm' => $p->vertical_jump_cm, 'agility_sec' => $p->agility_sec,
            'endurance_level' => $p->endurance_level,
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    protected function reportSummary(?ScoutingReport $r): ?array
    {
        if (!$r) {
            return null;
        }
        return [
            'id' => $r->id,
            'overall_score' => $r->overall_score,
            'benchmark_sport' => $r->percentile_breakdown['benchmark_sport'] ?? null,
            'strengths' => $r->strengths,
            'weaknesses' => $r->weaknesses,
            'recommended_sports' => $r->recommended_sports,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    protected function reportPayload(ScoutingReport $r): array
    {
        return $this->reportSummary($r) + [
            'athlete_profile_id' => $r->athlete_profile_id,
            'percentile_breakdown' => $r->percentile_breakdown,
            'athlete' => $r->relationLoaded('athleteProfile') ? $this->profilePayload($r->athleteProfile) : null,
        ];
    }

    /** @return array{0:int,1:int} [page, page_size] */
    protected function paging(Request $request): array
    {
        return [
            max(1, (int) $request->query('page', 1)),
            min(100, max(1, (int) $request->query('page_size', 20))),
        ];
    }

    /** Standard `{ items, total, page, page_size }` envelope (README §6). */
    protected function pageResponse(LengthAwarePaginator $pg, array $items): JsonResponse
    {
        return response()->json([
            'items' => $items, 'total' => $pg->total(),
            'page' => $pg->currentPage(), 'page_size' => $pg->perPage(),
        ]);
    }
}
