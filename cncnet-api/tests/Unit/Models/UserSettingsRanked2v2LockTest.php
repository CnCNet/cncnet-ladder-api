<?php

namespace Tests\Unit\Models;

use App\Models\UserSettings;
use Tests\TestCase;

class UserSettingsRanked2v2LockTest extends TestCase
{
    private function lockedFor($value): bool
    {
        $settings = new UserSettings();
        $settings->allow_2v2_ladders = $value;

        return $settings->isRanked2v2Locked();
    }

    public function test_unsaved_settings_count_as_allowed(): void
    {
        $this->assertFalse($this->lockedFor(null));
    }

    public function test_zero_or_false_is_locked(): void
    {
        $this->assertTrue($this->lockedFor(0));
        $this->assertTrue($this->lockedFor(false));
    }

    public function test_one_or_true_is_allowed(): void
    {
        $this->assertFalse($this->lockedFor(1));
        $this->assertFalse($this->lockedFor(true));
    }
}
