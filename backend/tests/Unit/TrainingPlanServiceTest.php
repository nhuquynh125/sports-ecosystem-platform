<?php

namespace Tests\Unit;

use App\Services\AI\TrainingPlanService;
use App\Services\SportIQ\GoalService;
use App\Services\SportIQ\MetricsService;
use PHPUnit\Framework\TestCase;

class TrainingPlanServiceTest extends TestCase
{
    private TrainingPlanService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TrainingPlanService(new MetricsService(), new GoalService());
    }

    public function test_parses_vietnamese_goal_string_correctly(): void
    {
        $parsed = $this->service->parseGoal('5km 35 phút → 28 phút');

        $this->assertSame(5.0, $parsed['current_distance_km']);
        $this->assertSame(5.0, $parsed['target_distance_km']);
        $this->assertSame(35.0, $parsed['current_time_min']);
        $this->assertSame(28.0, $parsed['target_time_min']);
        $this->assertSame(7.0, $parsed['current_pace']);
        $this->assertSame(5.6, $parsed['target_pace']);
        $this->assertGreaterThanOrEqual(4, $parsed['total_weeks']);
    }

    public function test_schedule_enforces_ten_percent_weekly_volume_cap_and_mandatory_rest(): void
    {
        $parsed = $this->service->parseGoal('5km 35 phút → 28 phút', ['total_weeks' => 6]);
        $schedule = $this->service->buildSchedule($parsed);

        $this->assertCount(6, $schedule['weeks']);
        $this->assertLessThanOrEqual(10.0, $schedule['max_increase_pct']);

        $volumes = $schedule['weekly_volumes'];
        for ($i = 1; $i < count($volumes); $i++) {
            $this->assertLessThanOrEqual(
                round($volumes[$i - 1] * 1.10, 2) + 0.01,
                $volumes[$i],
                sprintf('Week %d volume (%.2f) exceeded +10%% of Week %d (%.2f)', $i + 1, $volumes[$i], $i, $volumes[$i - 1]),
            );
        }

        foreach ($schedule['weeks'] as $week) {
            $types = array_column($week['days'], 'session_type');
            $this->assertContains('easy', $types);
            $this->assertContains('long', $types);
            $this->assertContains('interval', $types);
            $this->assertContains('rest', $types);

            $restCount = count(array_filter($types, fn ($t) => $t === 'rest'));
            $this->assertGreaterThanOrEqual(2, $restCount);

            // Verify interval and long never occur back-to-back
            for ($d = 1; $d < count($types); $d++) {
                $pair = [$types[$d - 1], $types[$d]];
                $this->assertFalse(
                    in_array('interval', $pair, true) && in_array('long', $pair, true),
                    'Hard interval and long sessions must not be scheduled back-to-back',
                );
            }
        }
    }
}
