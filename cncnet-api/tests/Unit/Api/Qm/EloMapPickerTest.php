<?php

namespace Tests\Unit\Api\Qm;

use App\Http\Services\QuickMatchService;
use App\Models\QmMap;
use Illuminate\Support\Collection;
use ReflectionMethod;
use Tests\TestCase;

class EloMapPickerTest extends TestCase
{
    private function maps(): Collection
    {
        return collect([1, 1, 2, 3])->map(function ($tier, $i) {
            $m = new QmMap();
            $m->id = $i + 1;
            $m->map_tier = $tier;
            $m->description = "map{$i}";

            return $m;
        });
    }

    private function pick(int $elo, bool $any)
    {
        $service = new QuickMatchService();
        $method = new ReflectionMethod($service, 'eloMapPicker');
        $method->setAccessible(true);

        return $method->invoke($service, $this->maps(), $elo, $any);
    }

    private function tiers(int $elo, bool $any, int $runs): array
    {
        $byId = $this->maps()->pluck('map_tier', 'id')->map(fn ($t) => (int) $t)->all();
        $tiers = [];
        for ($i = 0; $i < $runs; $i++)
        {
            $tiers[] = $byId[$this->pick($elo, $any)];
        }

        return $tiers;
    }

    public function test_default_rating_player_gets_tier_one_map(): void
    {
        $this->assertSame([1], array_values(array_unique($this->tiers(1200, false, 50))));
    }

    public function test_rating_below_threshold_gets_tier_one_map(): void
    {
        $this->assertSame([1], array_values(array_unique($this->tiers(1100, false, 50))));
    }

    public function test_rating_above_threshold_can_get_higher_tiers(): void
    {
        $this->assertGreaterThan(1, max($this->tiers(1201, false, 200)));
    }

    public function test_match_any_map_bypasses_tier_one_at_default_rating(): void
    {
        $this->assertGreaterThan(1, max($this->tiers(1200, true, 200)));
    }
}
