<?php

namespace App\Services;

use App\Models\MatchPlayer;
use App\Models\PerformanceMetric;
use App\Models\PickupMatch;
use App\Models\TeamMember;
use App\Models\TournamentMatch;
use Illuminate\Support\Facades\DB;

class PerformanceIntegrationService
{
    /**
     * Increment performance_metrics for both a specific sport and the user's overall (sport_id = null) row.
     */
    public function incrementMetric(
        int $userId,
        int $sportId,
        int $matchesDelta = 0,
        int $winsDelta = 0,
        int $goalsOrPointsDelta = 0,
        int $eloDelta = 0
    ): void {
        if ($matchesDelta === 0 && $winsDelta === 0 && $goalsOrPointsDelta === 0 && $eloDelta === 0) {
            return;
        }

        foreach ([$sportId, null] as $targetSportId) {
            $metric = PerformanceMetric::firstOrNew([
                'user_id' => $userId,
                'sport_id' => $targetSportId,
            ]);

            if (! $metric->exists) {
                $metric->matches_played = 0;
                $metric->wins = 0;
                $metric->goals_or_points = 0;
                $metric->weekly_distance_km = 0;
                $metric->elo_rating = 1000;
            }

            $metric->matches_played = max(0, (int) $metric->matches_played + $matchesDelta);
            $metric->wins = max(0, (int) $metric->wins + $winsDelta);
            $metric->goals_or_points = max(0, (int) $metric->goals_or_points + $goalsOrPointsDelta);
            $metric->elo_rating = max(100, (int) $metric->elo_rating + $eloDelta);
            $metric->save();
        }
    }

    /**
     * Credit participating players when a SportHub pickup match completes.
     * Uses `match_players.attended` to guarantee each participant is counted once per match.
     */
    public function recordPickupMatchCompleted(PickupMatch $match): void
    {
        DB::transaction(function () use ($match) {
            $hostPlayer = MatchPlayer::firstOrCreate(
                ['match_id' => $match->id, 'user_id' => $match->host_id],
                ['status' => 'joined', 'attended' => false]
            );

            $players = MatchPlayer::where('match_id', $match->id)
                ->where('status', 'joined')
                ->get();

            foreach ($players as $player) {
                if (! $player->attended) {
                    $player->attended = true;
                    $player->save();

                    $this->incrementMetric(
                        userId: (int) $player->user_id,
                        sportId: (int) $match->sport_id,
                        matchesDelta: 1
                    );
                }
            }
        });
    }

    /**
     * Credit a rated player's performance metrics when a SportHub rating is submitted.
     */
    public function recordPickupMatchRating(
        PickupMatch $match,
        MatchPlayer $ratedPlayer,
        int $skillScore,
        bool $awardWin
    ): void {
        DB::transaction(function () use ($match, $ratedPlayer, $skillScore, $awardWin) {
            $matchesDelta = 0;
            if (! $ratedPlayer->attended) {
                $ratedPlayer->attended = true;
                $ratedPlayer->save();
                $matchesDelta = 1;
            }

            $winsDelta = ($awardWin && $skillScore >= 4) ? 1 : 0;
            $eloDelta = $winsDelta > 0 ? 10 : 0;

            $this->incrementMetric(
                userId: (int) $ratedPlayer->user_id,
                sportId: (int) $match->sport_id,
                matchesDelta: $matchesDelta,
                winsDelta: $winsDelta,
                goalsOrPointsDelta: max(0, $skillScore),
                eloDelta: $eloDelta
            );
        });
    }

    /**
     * Update participating team members' performance metrics when a SportArena tournament match result is saved.
     *
     * @param  array<int, int>  $previousGoalCountsByPlayer
     * @param  array<int, int>  $newGoalCountsByPlayer
     */
    public function recordTournamentMatchResult(
        TournamentMatch $match,
        int $sportId,
        bool $wasAlreadyCompleted,
        array $previousGoalCountsByPlayer,
        array $newGoalCountsByPlayer
    ): void {
        DB::transaction(function () use (
            $match,
            $sportId,
            $wasAlreadyCompleted,
            $previousGoalCountsByPlayer,
            $newGoalCountsByPlayer
        ) {
            if (! $wasAlreadyCompleted) {
                $homeScore = (int) $match->home_score;
                $awayScore = (int) $match->away_score;

                $homeMembers = TeamMember::where('team_id', $match->home_team_id)->pluck('user_id')->all();
                $awayMembers = TeamMember::where('team_id', $match->away_team_id)->pluck('user_id')->all();

                $homeWin = $homeScore > $awayScore ? 1 : 0;
                $awayWin = $awayScore > $homeScore ? 1 : 0;

                $homeElo = $homeScore > $awayScore ? 15 : ($homeScore < $awayScore ? -10 : 2);
                $awayElo = $awayScore > $homeScore ? 15 : ($awayScore < $homeScore ? -10 : 2);

                foreach (array_unique($homeMembers) as $userId) {
                    $this->incrementMetric((int) $userId, $sportId, 1, $homeWin, 0, $homeElo);
                }

                foreach (array_unique($awayMembers) as $userId) {
                    $this->incrementMetric((int) $userId, $sportId, 1, $awayWin, 0, $awayElo);
                }
            }

            $allScorerIds = array_unique(array_merge(
                array_keys($previousGoalCountsByPlayer),
                array_keys($newGoalCountsByPlayer)
            ));

            foreach ($allScorerIds as $playerId) {
                $delta = ($newGoalCountsByPlayer[$playerId] ?? 0) - ($previousGoalCountsByPlayer[$playerId] ?? 0);
                if ($delta !== 0) {
                    $this->incrementMetric((int) $playerId, $sportId, 0, 0, $delta, $delta > 0 ? $delta * 3 : 0);
                }
            }
        });
    }
}
