<?php

namespace Tests\Unit\Services;

use App\Http\Services\TeamMapTierUnlockService;
use PHPUnit\Framework\TestCase;

class TeamMapTierUnlockPlayerMaxTierTest extends TestCase
{
    public function test_locked_player_gets_tier_one_whatever_preference(): void
    {
        $this->assertSame(1, TeamMapTierUnlockService::playerMaxTier(24, 25, null));
        $this->assertSame(1, TeamMapTierUnlockService::playerMaxTier(24, 25, 2));
        $this->assertSame(1, TeamMapTierUnlockService::playerMaxTier(0, 25, 2));
    }

    public function test_unlocked_player_at_exact_threshold_gets_all_maps_by_default(): void
    {
        $this->assertNull(TeamMapTierUnlockService::playerMaxTier(25, 25, null));
    }

    public function test_unlocked_player_preference_one_and_two_are_honoured(): void
    {
        $this->assertSame(1, TeamMapTierUnlockService::playerMaxTier(40, 25, 1));
        $this->assertSame(2, TeamMapTierUnlockService::playerMaxTier(40, 25, 2));
    }

    public function test_unknown_preference_counts_as_all_maps(): void
    {
        $this->assertNull(TeamMapTierUnlockService::playerMaxTier(40, 25, 3));
        $this->assertSame(2, TeamMapTierUnlockService::playerMaxTier(40, 25, '2'));
    }
}
