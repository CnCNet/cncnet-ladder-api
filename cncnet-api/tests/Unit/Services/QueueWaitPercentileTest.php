<?php

namespace Tests\Unit\Services;

use App\Http\Services\QueueWaitStatsService;
use Tests\TestCase;

class QueueWaitPercentileTest extends TestCase
{
    public function test_median_and_90th_percentile_are_interpolated(): void
    {
        $waits = [10, 20, 30, 40, 100];

        $this->assertEquals(30, QueueWaitStatsService::percentile($waits, 0.5));
        $this->assertEquals(76, round(QueueWaitStatsService::percentile($waits, 0.9)));
    }

    public function test_percentile_of_one_value_and_of_none(): void
    {
        $this->assertEquals(42, QueueWaitStatsService::percentile([42], 0.9));
        $this->assertNull(QueueWaitStatsService::percentile([], 0.5));
    }

    public function test_rate_is_null_without_data(): void
    {
        $this->assertNull(QueueWaitStatsService::rate(0, 0));
        $this->assertEquals(0.25, QueueWaitStatsService::rate(2, 6));
    }
}
