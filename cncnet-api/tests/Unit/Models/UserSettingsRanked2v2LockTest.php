<?php

namespace Tests\Unit\Models;

use App\Models\UserSettings;
use Tests\TestCase;

class UserSettingsRanked2v2LockTest extends TestCase
{
    private function lockedFor($value): bool
    {
        $settings = new UserSettings();
        $settings->unrestricted_2v2 = $value;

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

    public function test_old_column_name_still_counts_before_the_rename_migration(): void
    {
        $settings = new UserSettings();
        $settings->allow_2v2_ladders = 0;
        $this->assertTrue($settings->isRanked2v2Locked());

        $settings->allow_2v2_ladders = 1;
        $this->assertFalse($settings->isRanked2v2Locked());
    }

    public function test_json_keeps_the_old_key_for_api_clients(): void
    {
        $settings = new UserSettings();
        $settings->unrestricted_2v2 = 0;

        $json = json_decode($settings->toJson(), true);

        $this->assertSame(0, $json['allow_2v2_ladders']);
        $this->assertArrayNotHasKey('unrestricted_2v2', $json);
    }
}
