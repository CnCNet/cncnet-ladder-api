<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserDeletionStateTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private function schedule(User $user, string $date): void
    {
        DB::table('users')->where('id', $user->id)->update(['deletion_scheduled_for' => $date]);
    }

    public function test_group_scheduled_date_is_the_earliest_across_the_group(): void
    {
        [$primary, $d1, $d2] = $this->makeGroup('a', 2);
        $this->schedule($d1, '2026-12-12 10:00:00');
        $this->schedule($d2, '2026-12-10 10:00:00');

        $date = $primary->fresh()->groupDeletionScheduledFor();

        $this->assertInstanceOf(Carbon::class, $date);
        $this->assertSame('2026-12-10 10:00:00', $date->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-10 10:00:00', $d1->fresh()->groupDeletionScheduledFor()->format('Y-m-d H:i:s'));
    }

    public function test_group_scheduled_date_ignores_anonymized_members(): void
    {
        [$primary, $d1] = $this->makeGroup('b', 1);
        $this->schedule($d1, '2026-12-10 10:00:00');
        DB::table('users')->where('id', $d1->id)->update(['anonymized_at' => now()]);

        $this->assertNull($primary->fresh()->groupDeletionScheduledFor());
    }

    public function test_group_scheduled_date_is_null_when_none_is_set(): void
    {
        [$primary] = $this->makeGroup('c', 1);

        $this->assertNull($primary->groupDeletionScheduledFor());
    }

    public function test_group_scheduled_date_runs_one_query_when_called_twice(): void
    {
        [$primary, $d1] = $this->makeGroup('d', 1);
        $this->schedule($d1, '2026-12-10 10:00:00');
        $user = $primary->fresh();

        DB::enableQueryLog();
        $user->groupDeletionScheduledFor();
        $user->groupDeletionScheduledFor();

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_is_anonymized_follows_the_anonymized_at_column(): void
    {
        $user = $this->makeUser('e');
        $this->assertFalse($user->isAnonymized());

        DB::table('users')->where('id', $user->id)->update(['anonymized_at' => now()]);
        $this->assertTrue($user->fresh()->isAnonymized());
    }

    public function test_activity_log_only_watches_group_and_chat_allowed(): void
    {
        $this->assertSame(['group', 'chat_allowed'], (new User())->getActivitylogOptions()->logAttributes);
    }
}
