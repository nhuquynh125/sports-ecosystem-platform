<?php

namespace Tests\Unit;

use App\Services\AI\SmartMatchService;
use Tests\TestCase;

class SmartMatchV2Test extends TestCase
{
    public function test_v1_and_v2_weights_sum_to_one_and_include_co_play_history(): void
    {
        $this->assertEqualsWithDelta(1.0, array_sum(SmartMatchService::V1_WEIGHTS), 1e-6);
        $this->assertEqualsWithDelta(1.0, array_sum(SmartMatchService::V2_WEIGHTS), 1e-6);
        $this->assertCount(6, SmartMatchService::V1_WEIGHTS);
        $this->assertCount(7, SmartMatchService::V2_WEIGHTS);
        $this->assertArrayHasKey('co_play_history', SmartMatchService::V2_WEIGHTS);
        $this->assertGreaterThan(0.0, SmartMatchService::V2_WEIGHTS['co_play_history']);
    }

    public function test_offline_evaluation_returns_precision_recall_ndcg_and_v2_improves_over_v1(): void
    {
        $service = new SmartMatchService();
        $result = $service->evaluate(3);

        $this->assertSame(3, $result['k']);
        $this->assertSame('v2', $result['version']);
        $this->assertCount(3, $result['metrics_table']);

        $metrics = collect($result['metrics_table'])->keyBy('metric');
        $this->assertTrue($metrics->has('Precision@3'));
        $this->assertTrue($metrics->has('Recall@3'));
        $this->assertTrue($metrics->has('NDCG@3'));

        $p3 = $metrics->get('Precision@3');
        $r3 = $metrics->get('Recall@3');
        $ndcg3 = $metrics->get('NDCG@3');

        $this->assertGreaterThan($p3['v1'], $p3['v2']);
        $this->assertGreaterThanOrEqual($r3['v1'], $r3['v2']);
        $this->assertGreaterThan($ndcg3['v1'], $ndcg3['v2']);
        $this->assertLessThanOrEqual(1.0, $p3['v2']);
        $this->assertLessThanOrEqual(1.0, $ndcg3['v2']);
    }
}
