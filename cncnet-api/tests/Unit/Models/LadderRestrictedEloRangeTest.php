<?php

namespace Tests\Unit\Models;

use App\Models\Ladder;
use App\Models\QmLadderRules;
use App\Models\User;
use App\Models\UserSettings;
use Tests\TestCase;

class LadderRestrictedEloRangeTest extends TestCase
{
    private function ladder(?int $range, string $type = Ladder::TWO_VS_TWO): Ladder
    {
        $rules = null;
        if ($range !== null)
        {
            $rules = new QmLadderRules();
            $rules->restricted_elo_range = $range;
        }

        $ladder = new Ladder();
        $ladder->ladder_type = $type;
        $ladder->setRelation('qmLadderRules', $rules);

        return $ladder;
    }

    private function user(?bool $allowed2v2): User
    {
        $settings = null;
        if ($allowed2v2 !== null)
        {
            $settings = new UserSettings();
            $settings->allow_2v2_ladders = $allowed2v2;
        }

        $user = new User();
        $user->setRelation('userSettings', $settings);

        return $user;
    }

    public function test_flagged_user_is_locked_when_range_is_zero(): void
    {
        $ladder = $this->ladder(0);

        $this->assertTrue($ladder->isRanked2v2LockedFor($this->user(false)));
        $this->assertFalse($ladder->isRanked2v2RestrictedFor($this->user(false)));
        $this->assertFalse($ladder->isRanked2v2LockedFor($this->user(true)));
    }

    public function test_flagged_user_is_restricted_when_range_is_above_zero(): void
    {
        $ladder = $this->ladder(200);

        $this->assertSame(200, $ladder->restrictedEloRange());
        $this->assertTrue($ladder->isRanked2v2RestrictedFor($this->user(false)));
        $this->assertFalse($ladder->isRanked2v2LockedFor($this->user(false)));
        $this->assertFalse($ladder->isRanked2v2RestrictedFor($this->user(true)));
    }

    public function test_user_without_settings_is_neither_locked_nor_restricted(): void
    {
        $this->assertFalse($this->ladder(0)->isRanked2v2LockedFor($this->user(null)));
        $this->assertFalse($this->ladder(200)->isRanked2v2RestrictedFor($this->user(null)));
    }

    public function test_range_is_zero_on_other_ladder_types_and_without_rules(): void
    {
        $oneVsOne = $this->ladder(200, Ladder::ONE_VS_ONE);

        $this->assertSame(0, $oneVsOne->restrictedEloRange());
        $this->assertFalse($oneVsOne->isRanked2v2LockedFor($this->user(false)));
        $this->assertFalse($oneVsOne->isRanked2v2RestrictedFor($this->user(false)));
        $this->assertSame(0, $this->ladder(null)->restrictedEloRange());
        $this->assertTrue($this->ladder(null)->isRanked2v2LockedFor($this->user(false)));
    }
}
