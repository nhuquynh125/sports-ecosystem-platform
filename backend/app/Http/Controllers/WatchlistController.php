<?php

namespace App\Http\Controllers;

use App\Models\AthleteProfile;
use App\Models\Watchlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Private coach watchlist. Routes are wrapped in `role:coach,admin`. */
class WatchlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $page = max(1, (int) $request->query('page', 1));
        $size = min(100, max(1, (int) $request->query('page_size', 20)));

        $pg = Watchlist::with(['athleteProfile.user:id,username,full_name,avatar_url', 'athleteProfile.latestReport'])
            ->where('coach_id', $actor->id)
            ->latest('id')
            ->paginate($size, ['*'], 'page', $page);

        $items = $pg->getCollection()->map(fn (Watchlist $w) => [
            'id' => $w->id,
            'notes' => $w->notes,
            'created_at' => $w->created_at?->toIso8601String(),
            'athlete' => ScoutController::formatProfile($w->athleteProfile) + [
                'latest_report' => ScoutController::formatReportSummary($w->athleteProfile->latestReport),
            ],
        ])->all();

        return response()->json([
            'items' => $items,
            'total' => $pg->total(),
            'page' => $pg->currentPage(),
            'page_size' => $pg->perPage(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validate([
            'athlete_profile_id' => ['required', 'integer', 'exists:athlete_profiles,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $profile = AthleteProfile::with('user')->find($data['athlete_profile_id']);
        if ($reason = ScoutController::denyReason($actor, $profile->user)) {
            return response()->json(['detail' => $reason], 403);
        }
        if (Watchlist::where('coach_id', $actor->id)->where('athlete_profile_id', $profile->id)->exists()) {
            return response()->json(['detail' => 'Athlete is already on your watchlist'], 409);
        }

        $entry = Watchlist::create([
            'coach_id' => $actor->id,
            'athlete_profile_id' => $profile->id,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json([
            'id' => $entry->id,
            'notes' => $entry->notes,
            'created_at' => $entry->created_at?->toIso8601String(),
            'athlete' => ScoutController::formatProfile($profile->load('latestReport')) + [
                'latest_report' => ScoutController::formatReportSummary($profile->latestReport),
            ],
        ], 201);
    }

    public function destroy(Request $request, int $athlete_profile_id): JsonResponse|Response
    {
        $deleted = Watchlist::where('coach_id', $request->user()->id)
            ->where('athlete_profile_id', $athlete_profile_id)
            ->delete();

        return $deleted ? response()->noContent() : response()->json(['detail' => 'Athlete is not on your watchlist'], 404);
    }
}
