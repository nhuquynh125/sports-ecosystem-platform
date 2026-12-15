<?php

namespace Tests\Feature;

use App\Models\Sport;
use Illuminate\Support\Carbon;

class SportIQTest extends FeatureTestCase
{
    private function runningSport(): Sport
    {
        return Sport::firstOrCreate(
            ['slug' => 'running'],
            ['name' => 'Running', 'description' => 'Road & track running', 'is_active' => true],
        );
    }

    public function test_logging_and_deleting_workouts_recalculates_sport_and_overall_metrics(): void
    {
        $running = $this->runningSport();
        [, $token] = $this->makeUserWithRole('player', 'siq_wk');

        // 10 km in 50 min => pace 5.0 min/km
        $w1 = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/workouts', [
                'sport_id' => $running->id,
                'workout_date' => Carbon::today()->toDateString(),
                'workout_type' => 'long',
                'duration_minutes' => 50,
                'distance_km' => 10.0,
            ])
            ->assertCreated()
            ->assertJsonPath('metrics.sport.weekly_distance_km', 10)
            ->assertJsonPath('metrics.sport.avg_pace_min_per_km', 5)
            ->assertJsonPath('metrics.overall.weekly_distance_km', 10);

        $workoutId = $w1->json('workout.id');

        // Delete workout recalculates weekly_distance_km back to 0
        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/v1/sportiq/workouts/{$workoutId}")
            ->assertOk()
            ->assertJsonPath('metrics.sport.weekly_distance_km', 0)
            ->assertJsonPath('metrics.overall.weekly_distance_km', 0);
    }

    public function test_goals_recalculate_and_autocomplete_when_workouts_are_logged(): void
    {
        $running = $this->runningSport();
        [, $token] = $this->makeUserWithRole('player', 'siq_goal');

        $goalRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/goals', [
                'sport_id' => $running->id,
                'title' => 'Run 12 km this week',
                'target_metric' => 'distance_km',
                'target_value' => 12.0,
                'deadline' => Carbon::today()->addDays(14)->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('current_value', 0);

        $goalId = $goalRes->json('id');

        // Log 7 km -> still active, current_value = 7
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/workouts', [
                'sport_id' => $running->id,
                'workout_date' => Carbon::today()->toDateString(),
                'workout_type' => 'easy',
                'duration_minutes' => 42,
                'distance_km' => 7.0,
            ])
            ->assertCreated()
            ->assertJsonPath('updated_goals.0.id', $goalId)
            ->assertJsonPath('updated_goals.0.current_value', 7)
            ->assertJsonPath('updated_goals.0.status', 'active');

        // Log 6 km more -> total 13 km >= 12 -> auto-completed
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/workouts', [
                'sport_id' => $running->id,
                'workout_date' => Carbon::today()->toDateString(),
                'workout_type' => 'long',
                'duration_minutes' => 36,
                'distance_km' => 6.0,
            ])
            ->assertCreated()
            ->assertJsonPath('updated_goals.0.status', 'completed');
    }

    public function test_generated_training_plan_enforces_ten_percent_weekly_volume_progression_rule(): void
    {
        $running = $this->runningSport();
        [, $token] = $this->makeUserWithRole('player', 'siq_plan');

        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/training-plans/generate', [
                'sport_id' => $running->id,
                'goal_description' => '10km 60 phút → 50 phút',
                'total_weeks' => 6,
            ])
            ->assertCreated()
            ->assertJsonPath('total_weeks', 6);

        $byWeek = collect($res->json('details'))
            ->sortBy('week_number')
            ->groupBy('week_number');
        $this->assertCount(6, $byWeek);

        $weeklyDistances = $byWeek
            ->map(fn ($days) => round((float) $days->sum('target_distance_km'), 2))
            ->values()
            ->all();

        for ($i = 1; $i < count($weeklyDistances); $i++) {
            $prevKm = $weeklyDistances[$i - 1];
            $currKm = $weeklyDistances[$i];
            $this->assertLessThanOrEqual(
                round($prevKm * 1.10, 2) + 0.02,
                $currKm,
                "Week {$i} exceeded +10% rule",
            );
        }

        // Verify no back-to-back interval + long within each week
        foreach ($byWeek as $days) {
            $types = $days->sortBy('day_of_week')->pluck('session_type')->values()->all();
            $this->assertGreaterThanOrEqual(2, count(array_filter($types, fn ($t) => $t === 'rest')));
            for ($d = 1; $d < count($types); $d++) {
                $pair = [$types[$d - 1], $types[$d]];
                $this->assertFalse(in_array('interval', $pair, true) && in_array('long', $pair, true));
            }
        }
    }

    public function test_toggling_training_plan_detail_syncs_workout_and_blocks_other_users(): void
    {
        $running = $this->runningSport();
        [, $token] = $this->makeUserWithRole('player', 'siq_tog_1');
        [, $otherToken] = $this->makeUserWithRole('player', 'siq_tog_2');

        $plan = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/sportiq/training-plans/generate', [
                'sport_id' => $running->id,
                'goal_description' => '5km 35 phút → 28 phút',
                'total_weeks' => 4,
            ])
            ->assertCreated()
            ->json();

        $detail = collect($plan['details'])->first(fn ($d) => $d['session_type'] !== 'rest');
        $this->assertNotNull($detail);

        $toggle = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/sportiq/training-plan-details/{$detail['id']}/toggle")
            ->assertOk()
            ->assertJsonPath('detail.is_completed', true)
            ->assertJsonPath('plan.completed_sessions', 1);

        $this->assertNotNull($toggle->json('detail.workout_id'));

        $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->patchJson("/api/v1/sportiq/training-plan-details/{$detail['id']}/toggle")
            ->assertNotFound();
    }
}
