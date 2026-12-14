<?php

namespace Database\Seeders\Concerns;

use App\Models\Goal;
use App\Services\SportIQ\GoalService;
use App\Services\SportIQ\MetricsService;
use Illuminate\Support\Facades\DB;

/**
 * SportIQ demo data for DatabaseSeeder: workouts, goals and performance_metrics.
 *
 *  - the demo player (player@sporthub.local) gets ~74 workouts over 120 days (football + running),
 *    3 active and 3 completed goals;
 *  - up to 60 other seeded players get 8+ workouts over 60 days (their profile sport, some also run)
 *    and 1-2 goals each;
 *  - performance_metrics are written through MetricsService::recalculate() (weekly km, 30-day pace),
 *    goals through GoalService::evaluate() (current_value + status), so the seeded rows match exactly
 *    what the API would compute. matches_played / wins / goals_or_points / elo_rating are not derived
 *    from workouts by the service, so they are filled in here.
 *
 * Needs these members of the host seeder: $faker-backed helpers between() chance() pick() sample()
 * weighted() insertChunks(), plus $now, $today, $sportIds, $usersByRole, $demo, $playerSport, $counts.
 * Everything here uses the host's seeded Faker, so reseeding is deterministic.
 */
trait SeedsSportIQ
{
    private function seedSportIQ(): void
    {
        $metrics = app(MetricsService::class);
        $goals = app(GoalService::class);
        $demoPlayer = $this->demo['player'];

        // ---------------------------------------------------------------- who trains, and how much
        $others = array_values(array_diff($this->usersByRole['player'], [$demoPlayer]));
        $plans = [
            $demoPlayer => ['days' => 120, 'chance' => 62, 'min' => 60, 'sports' => ['football' => 70, 'running' => 30]],
        ];
        foreach ($this->sample($others, min(60, count($others))) as $userId) {
            $main = $this->playerSport[$userId] ?? 'football';
            $plans[$userId] = [
                'days'   => 60,
                'chance' => $this->between(18, 40),
                'min'    => 8,
                'sports' => ($main !== 'running' && $this->chance(30)) ? [$main => 75, 'running' => 25] : [$main => 100],
            ];
        }

        // ---------------------------------------------------------------- workouts
        $rows = [];
        $sportsUsed = [];  // user id => [slug => true]
        $matchCount = [];  // user id => [slug => number of 'match' workouts]
        foreach ($plans as $userId => $plan) {
            $offsets = [];
            for ($off = $plan['days'] - 1; $off >= 0; $off--) {
                if ($this->chance($plan['chance'])) {
                    $offsets[] = $off;
                }
            }
            if (count($offsets) < $plan['min']) {
                $free = array_values(array_diff(range(0, $plan['days'] - 1), $offsets));
                $offsets = array_merge($offsets, $this->sample($free, $plan['min'] - count($offsets)));
            }
            rsort($offsets);

            foreach ($offsets as $off) {
                $slug = count($plan['sports']) > 1
                    ? $this->weighted($plan['sports'])
                    : (string) array_key_first($plan['sports']);
                $row = $this->sqWorkoutRow($userId, $slug, $off, $plan['days']);
                $rows[] = $row;
                $sportsUsed[$userId][$slug] = true;
                if ($row['workout_type'] === 'match') {
                    $matchCount[$userId][$slug] = ($matchCount[$userId][$slug] ?? 0) + 1;
                }
            }
        }
        $this->insertChunks('workouts', $rows);

        // ---------------------------------------------------------------- goals
        // [sport, metric, wants to be completed, created N days ago, deadline in N days]
        $demoGoals = [
            ['football', 'distance_km', false, 20, 18],
            ['football', 'weekly_sessions', true, 14, 14],
            ['football', 'target_time_min', true, 28, -3],
            ['running', 'target_pace', false, 21, 25],
            ['running', 'distance_km', true, 30, -2],
            ['running', 'weekly_sessions', false, 10, 20],
        ];
        foreach ($demoGoals as [$slug, $metric, $done, $createdAgo, $deadlineIn]) {
            $this->sqGoal($goals, $demoPlayer, $slug, $metric, $done, $createdAgo, $deadlineIn);
        }

        foreach (array_keys($plans) as $userId) {
            if ($userId === $demoPlayer) {
                continue;
            }
            $slug = $this->playerSport[$userId] ?? 'football';
            $pool = $slug === 'running' ? Goal::METRICS : ['distance_km', 'target_time_min', 'weekly_sessions'];
            foreach ($this->sample($pool, $this->chance(50) ? 2 : 1) as $metric) {
                $done = $this->chance(45);
                $this->sqGoal(
                    $goals, $userId, $slug, $metric, $done,
                    $this->between(10, 30),
                    $done ? $this->between(-5, 10) : $this->between(7, 35),
                );
            }
        }

        // ---------------------------------------------------------------- performance_metrics
        $metricRows = 0;
        foreach ($sportsUsed as $userId => $slugs) {
            $total = ['matches' => 0, 'wins' => 0, 'points' => 0, 'elo' => []];

            foreach (array_keys($slugs) as $slug) {
                $metric = $metrics->recalculate($userId, $this->sportIds[$slug]);

                $matches = $matchCount[$userId][$slug] ?? 0;
                $wins = (int) round($matches * $this->between(38, 72) / 100);
                $points = match ($slug) {
                    'football'   => $this->between(0, (int) ceil($matches * 1.2)),
                    'basketball' => $matches * $this->between(8, 22),
                    'badminton'  => $matches * $this->between(14, 32),
                    'tennis'     => $matches * $this->between(7, 18),
                    default      => 0,
                };
                $elo = 1000 + $this->between(-80, 240);

                DB::table('performance_metrics')->where('id', $metric->id)->update([
                    'matches_played'  => $matches,
                    'wins'            => $wins,
                    'goals_or_points' => $points,
                    'elo_rating'      => $elo,
                ]);

                $total['matches'] += $matches;
                $total['wins'] += $wins;
                $total['points'] += $points;
                $total['elo'][] = $elo;
                $metricRows++;
            }

            // Overall row (sport_id NULL): weekly km / pace across all sports come from the service.
            $overall = $metrics->recalculate($userId, null);
            DB::table('performance_metrics')->where('id', $overall->id)->update([
                'matches_played'  => $total['matches'],
                'wins'            => $total['wins'],
                'goals_or_points' => $total['points'],
                'elo_rating'      => (int) round(array_sum($total['elo']) / count($total['elo'])),
            ]);
            $metricRows++;
        }
        $this->counts['performance_metrics'] = ($this->counts['performance_metrics'] ?? 0) + $metricRows;
    }

    // -------------------------------------------------------------------- goals

    /**
     * Builds a goal whose target is derived from the player's real workouts, so it ends up in the
     * requested state once GoalService::evaluate() has run: a "completed" goal gets a target at or
     * below current progress, an "active" goal a target above it with a deadline still ahead.
     * If a completed goal is not reachable with the data at hand it falls back to an active one.
     */
    private function sqGoal(GoalService $goals, int $userId, string $slug, string $metric, bool $wantDone, int $createdDaysAgo, int $deadlineInDays): void
    {
        $created = $this->today->copy()->subDays($createdDaysAgo)->setTime(9, 0);
        $goal = new Goal([
            'user_id'       => $userId,
            'sport_id'      => $this->sportIds[$slug],
            'title'         => 'pending',
            'target_metric' => $metric,
            'current_value' => 0,
            'target_value'  => 1,
            'deadline'      => $this->today->copy()->addDays($deadlineInDays)->toDateString(),
            'status'        => 'active',
        ]);
        // GoalService counts workouts from the goal's creation day, so backdate it.
        $goal->created_at = $created;
        $goal->updated_at = $created;

        $current = $goals->currentValue($goal);
        $target = $wantDone ? $this->sqDoneTarget($metric, $current) : null;

        if ($target === null) {
            if ($goal->deadline->lt($this->today)) {
                // An active goal cannot already be past its deadline (it would be evaluated as expired).
                $goal->deadline = $this->today->copy()->addDays(14)->toDateString();
                $current = $goals->currentValue($goal);
            }
            $target = $this->sqActiveTarget($metric, $current);
        }

        $goal->target_value = $target;
        $goal->title = $this->sqGoalTitle($metric, $target, $this->sqProfile($slug)['name']);

        // Sets current_value + status from the workouts and INSERTs the row.
        $goals->evaluate($goal);
        $this->counts['goals'] = ($this->counts['goals'] ?? 0) + 1;
    }

    /** Target at or below current progress, or null when progress is too small to look credible. */
    private function sqDoneTarget(string $metric, float $current): ?float
    {
        return match ($metric) {
            'distance_km'     => ($t = floor($current * 0.85)) >= 1 ? $t : null,
            'target_time_min' => ($t = floor($current * 0.85 / 10) * 10) >= 30 ? $t : null,
            'weekly_sessions' => $current >= 1 ? (float) min(5, (int) floor($current)) : null,
            // lower pace is better: a target slower than the best pace so far counts as reached
            'target_pace'     => $current > 0 ? round($current * 1.08, 1) : null,
            default           => null,
        };
    }

    /** Target strictly beyond current progress (for target_pace: strictly faster, i.e. smaller). */
    private function sqActiveTarget(string $metric, float $current): float
    {
        return match ($metric) {
            'distance_km'     => max(5.0, ceil(($current * 1.4 + 1) / 5) * 5),
            'target_time_min' => max(120.0, ceil(($current * 1.4 + 10) / 30) * 30),
            'weekly_sessions' => max(3.0, floor($current) + 1),
            'target_pace'     => $current > 0 ? round(max(3.0, $current * 0.93), 1) : 5.5,
            default           => 5.0,
        };
    }

    private function sqGoalTitle(string $metric, float $target, string $sportName): string
    {
        $sport = strtolower($sportName);

        return match ($metric) {
            'distance_km'     => sprintf('Log %s km of %s training', rtrim(rtrim(number_format($target, 1, '.', ''), '0'), '.'), $sport),
            'target_time_min' => sprintf('Train %d minutes of %s', (int) $target, $sport),
            'weekly_sessions' => sprintf('Do %d %s sessions per week', (int) $target, $sport),
            'target_pace'     => sprintf('Run a session at %s min/km or faster', $this->sqPaceLabel($target)),
            default           => 'Personal goal',
        };
    }

    private function sqPaceLabel(float $minPerKm): string
    {
        $seconds = (int) round($minPerKm * 60);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    // -------------------------------------------------------------------- workouts

    /** @return array<string,mixed> one row for the workouts table */
    private function sqWorkoutRow(int $userId, string $slug, int $daysAgo, int $span): array
    {
        $profile = $this->sqProfile($slug);
        $type = $this->weighted($profile['types']);
        // Older sessions are a little slower, so pace trends improve towards today.
        $improve = 1 + 0.08 * ($daysAgo / max(1, $span)) + $this->between(-4, 4) / 100;

        $distance = null;
        if ($type === 'strength') {
            $duration = $this->between(30, 65);
            $perMin = 6.5;
            $hr = [105, 138];
        } elseif ($type === 'match') {
            if ($slug === 'running') {
                // a race or time trial: distance first, duration from a race pace
                $distance = (float) $this->pick([5.0, 8.0, 10.0, 10.0, 15.0, 21.1]);
                $duration = (int) round($distance * $this->between(480, 590) / 100 * $improve);
            } else {
                $duration = $this->between($profile['match_min'][0], $profile['match_min'][1]);
                $distance = $this->between(
                    (int) round($profile['match_km'][0] * 10),
                    (int) round($profile['match_km'][1] * 10),
                ) / 10;
            }
            $perMin = 10.5;
            $hr = [146, 172];
        } else { // easy | long | interval: duration first, distance from a pace
            [$dMin, $dMax, $pMin, $pMax] = $this->sqRunSpec($slug, $type);
            $duration = $this->between($dMin, $dMax);
            $pace = $this->between($pMin, $pMax) / 100 * $improve;
            $distance = round($duration / $pace, 2);
            $perMin = $type === 'interval' ? 12.0 : 9.0;
            $hr = $type === 'interval' ? [158, 178] : [128, 150];
        }

        $date = $this->today->copy()->subDays($daysAgo);
        $created = $date->copy()->setTime($this->between(7, 21), $this->between(0, 59));
        if ($created->gt($this->now)) {
            $created = $this->now->copy();
        }

        return [
            'user_id'          => $userId,
            'sport_id'         => $this->sportIds[$slug],
            'workout_date'     => $date->toDateString(),
            'workout_type'     => $type,
            'duration_minutes' => max(1, (int) $duration),
            'distance_km'      => $distance,
            'calories'         => (int) round($duration * $perMin * $this->between(90, 112) / 100),
            'avg_heart_rate'   => $this->between($hr[0], $hr[1]),
            'notes'            => $this->chance(30) ? $this->pick($this->sqNotes($type)) : null,
            'created_at'       => $this->ts($created),
            'updated_at'       => $this->ts($created),
        ];
    }

    /** @return array{name:string,types:array<string,int>,match_min:array{0:int,1:int},match_km:array{0:float,1:float}} */
    private function sqProfile(string $slug): array
    {
        return match ($slug) {
            'football'   => ['name' => 'Football', 'types' => ['easy' => 22, 'interval' => 16, 'strength' => 16, 'match' => 40, 'long' => 6], 'match_min' => [60, 95], 'match_km' => [4.5, 9.5]],
            'badminton'  => ['name' => 'Badminton', 'types' => ['easy' => 5, 'interval' => 15, 'strength' => 20, 'match' => 60], 'match_min' => [45, 90], 'match_km' => [1.2, 3.2]],
            'basketball' => ['name' => 'Basketball', 'types' => ['easy' => 10, 'interval' => 20, 'strength' => 20, 'match' => 50], 'match_min' => [40, 80], 'match_km' => [2.5, 5.5]],
            'tennis'     => ['name' => 'Tennis', 'types' => ['easy' => 8, 'interval' => 12, 'strength' => 18, 'match' => 62], 'match_min' => [60, 110], 'match_km' => [1.8, 4.5]],
            default      => ['name' => 'Running', 'types' => ['easy' => 42, 'long' => 14, 'interval' => 24, 'strength' => 10, 'match' => 10], 'match_min' => [30, 120], 'match_km' => [5.0, 21.1]],
        };
    }

    /** @return array{0:int,1:int,2:int,3:int} [min minutes, max minutes, min pace x100, max pace x100] (pace in min/km) */
    private function sqRunSpec(string $slug, string $type): array
    {
        if ($slug === 'running') {
            return match ($type) {
                'long'     => [60, 100, 600, 720],
                'interval' => [25, 45, 450, 540],
                default    => [30, 55, 580, 700],
            };
        }

        return match ($type) {
            'long'     => [45, 75, 620, 740],
            'interval' => [20, 35, 480, 580],
            default    => [20, 40, 600, 740],
        };
    }

    /** @return string[] */
    private function sqNotes(string $type): array
    {
        return match ($type) {
            'easy'     => ['Easy recovery pace, legs felt fresh.', 'Relaxed jog before the evening game.', 'Slow and steady, focused on breathing.'],
            'long'     => ['Steady long run along the beach road.', 'Long run, kept the heart rate low.', 'Hot and humid, slowed down on purpose.'],
            'interval' => ['6 x 400 m repeats with jog recoveries.', 'Fartlek session, strong finish.', 'Short sprints, hard but controlled.'],
            'strength' => ['Legs and core circuit.', 'Gym session: squats, lunges and planks.', 'Mobility and core work.'],
            default    => ['Pickup game with the regular crew.', 'Competitive match, good intensity.', 'Friendly game, lost narrowly.', 'Played the full match without subs.'],
        };
    }
}
