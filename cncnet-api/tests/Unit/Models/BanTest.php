<?php

namespace Tests\Unit\Models;

use App\Models\Ban;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class BanTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make24HourBan($user, $admin): Ban
    {
        return new Ban([
            'admin_id' => $admin->id,
            'user_id' => $user->id,
            'ban_type' => Ban::BAN24H,
            'internal_note' => 'note',
            'plubic_reason' => 'Toxic chat',
        ]);
    }

    public function test_the_24_hour_type_is_in_the_start_now_range_and_existing_types_keep_their_values(): void
    {
        $this->assertSame(4, Ban::BAN24H);
        $this->assertGreaterThanOrEqual(Ban::START_NOW_BEGIN, Ban::BAN24H);
        $this->assertLessThanOrEqual(Ban::START_NOW_END, Ban::BAN24H);

        $this->assertSame(0, Ban::BAN48H);
        $this->assertSame(1, Ban::BAN1WEEK);
        $this->assertSame(2, Ban::BAN2WEEK);
        $this->assertSame(3, Ban::BAN_SHADOW);
        $this->assertSame(100, Ban::PERMBAN);

        $others = [Ban::BAN48H, Ban::BAN1WEEK, Ban::BAN2WEEK, Ban::BAN_SHADOW, Ban::PERMBAN];
        $this->assertNotContains(Ban::BAN24H, $others);
    }

    public function test_starting_a_new_24_hour_ban_sets_expiry_to_24_hours_from_now_and_returns_the_ban_message(): void
    {
        $now = Carbon::parse('2026-12-06 12:00:00');
        Carbon::setTestNow($now);
        $user = $this->makeUser('banned');
        $admin = $this->makeUser('mod');
        $ban = $this->make24HourBan($user, $admin);

        $message = $ban->checkStartBan(true);

        $this->assertTrue($ban->expires->equalTo($now->copy()->addHours(24)));
        $this->assertTrue($ban->fresh()->expires->equalTo($now->copy()->addHours(24)));
        $this->assertStringStartsWith('You are BANNED!', $message);
        $this->assertStringContainsString('Toxic chat', $message);
    }

    public function test_restarting_a_started_24_hour_ban_never_extends_it_and_only_blocks_while_unexpired(): void
    {
        $now = Carbon::parse('2026-12-06 12:00:00');
        Carbon::setTestNow($now);
        $ban = $this->make24HourBan($this->makeUser('banned'), $this->makeUser('mod'));
        $ban->checkStartBan(true);
        $expires = $now->copy()->addHours(24);

        Carbon::setTestNow($now->copy()->addHour());
        $message = $ban->checkStartBan(true);
        $this->assertTrue($ban->expires->equalTo($expires));
        $this->assertStringStartsWith('You are BANNED!', $message);

        Carbon::setTestNow($now->copy()->addHours(25));
        $this->assertNull($ban->checkStartBan(true));
        $this->assertTrue($ban->expires->equalTo($expires));
    }

    public function test_an_active_24_hour_ban_blocks_the_user_with_and_without_starting(): void
    {
        $now = Carbon::parse('2026-12-06 12:00:00');
        Carbon::setTestNow($now);
        $user = $this->makeUser('banned');
        $this->make24HourBan($user, $this->makeUser('mod'))->checkStartBan(true);

        Carbon::setTestNow($now->copy()->addHour());
        $user = $user->fresh();

        $started = $user->getBan(true);
        $this->assertStringStartsWith('You are BANNED!', $started);
        $this->assertStringContainsString('Toxic chat', $started);
        $this->assertStringContainsString('23 hours from now', $started);
        $this->assertStringStartsWith('You are BANNED!', $user->getBan());
    }

    public function test_an_expired_24_hour_ban_no_longer_blocks_the_user(): void
    {
        $now = Carbon::parse('2026-12-06 12:00:00');
        Carbon::setTestNow($now);
        $user = $this->makeUser('banned');
        $this->make24HourBan($user, $this->makeUser('mod'))->checkStartBan(true);

        Carbon::setTestNow($now->copy()->addHours(24)->addMinute());
        $user = $user->fresh();

        $this->assertNull($user->getBan(true));
        $this->assertNull($user->getBan());
    }

    public function test_24_hour_ban_is_described_and_styled_and_existing_descriptions_are_unchanged(): void
    {
        $this->assertSame('24 Hours', Ban::typeToDescription(Ban::BAN24H));
        $this->assertSame('Starts immediately', Ban::banStyle(Ban::BAN24H));

        $this->assertSame('48 Hours', Ban::typeToDescription(Ban::BAN48H));
        $this->assertSame('1 Week', Ban::typeToDescription(Ban::BAN1WEEK));
        $this->assertSame('2 Weeks', Ban::typeToDescription(Ban::BAN2WEEK));
        $this->assertSame('Permanent', Ban::typeToDescription(Ban::PERMBAN));
        $this->assertSame('Never match anyone', Ban::typeToDescription(Ban::BAN_SHADOW));
    }
}
