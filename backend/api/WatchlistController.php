<?php
namespace App\Http\Controllers\Scout;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Scout\Concerns\ScoutSupport;
use App\Models\AthleteProfile;
use App\Models\Watchlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Private coach watchlist. Routes are wrapped in `role:coach,admin`. */
class WatchlistController extends Controller
{
    use ScoutSupport;

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor();
        [$page, $size] = $this->paging($request);

        $pg = Watchlist::with(['athleteProfile.user:id,username,full_name,avatar_url', 'athleteProfile.latestReport'])
            ->where('coach_id', $actor->id)
            ->latest('id')
            ->paginate($size, ['*'], 'page', $page);

        $items = $pg->getCollection()->map(fn (Watchlist $w) => [
            'id' => $w->id,
            'notes' => $w->notes,
            'created_at' => $w->created_at?->toIso8601String(),
            'athlete' => $this->profilePayload($w->athleteProfile) + [
                'latest_report' => $this->reportSummary($w->athleteProfile->latestReport),
            ],
        ])->all();

        return $this->pageResponse($pg, $items);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            'athlete_profile_id' => ['required', 'integer', 'exists:athlete_profiles,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $profile = AthleteProfile::with('user')->find($data['athlete_profile_id']);
        if ($reason = $this->denyReason($actor, $profile->user)) {
            return $this->error($reason, 403);
        }
        if (Watchlist::where('coach_id', $actor->id)->where('athlete_profile_id', $profile->id)->exists()) {
            return $this->error('Athlete is already on your watchlist', 409);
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
            'athlete' => $this->profilePayload($profile->load('latestReport')) + [
                'latest_report' => $this->reportSummary($profile->latestReport),
            ],
        ], 201);
    }

    public function destroy(int $athlete_profile_id): JsonResponse|\Illuminate\Http\Response
    {
        $deleted = Watchlist::where('coach_id', $this->actor()->id)
            ->where('athlete_profile_id', $athlete_profile_id)
            ->delete();

        return $deleted ? response()->noContent() : $this->error('Athlete is not on your watchlist', 404);
    }
}
