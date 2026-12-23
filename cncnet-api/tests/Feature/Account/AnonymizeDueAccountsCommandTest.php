<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use App\DataTransferObjects\AnonymizationResult;
use App\Mail\AccountAnonymizedMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AnonymizeDueAccountsCommandTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scheduleFor(User $user, $when): void
    {
        DB::table('users')->where('id', $user->id)->update(['deletion_scheduled_for' => $when]);
    }

    public function test_only_overdue_users_are_anonymized(): void
    {
        $a = $this->makeUser('a');
        $b = $this->makeUser('b');
        $c = $this->makeUser('c');
        $this->scheduleFor($a, now()->subMinute());
        $this->scheduleFor($b, now()->addDay());

        $this->artisan('accounts:anonymize-due')->assertExitCode(0);

        $this->assertNotNull($a->fresh()->anonymized_at);
        $this->assertNull($b->fresh()->anonymized_at);
        $this->assertSame('b', $b->fresh()->name);
        $this->assertNull($c->fresh()->anonymized_at);
    }

    public function test_requested_deletion_is_anonymized_after_the_grace_period(): void
    {
        $user = $this->makeUser('bob');
        $this->actingAs($user)->post('/account/deletion', ['password' => 'bob', 'confirm_deletion' => '1']);

        Carbon::setTestNow(now()->addDays(7)->addMinute());
        $this->artisan('accounts:anonymize-due');

        $this->assertNotNull($user->fresh()->anonymized_at);
    }

    public function test_cancelled_deletion_is_not_anonymized(): void
    {
        $user = $this->makeUser('bob');
        $this->actingAs($user)->post('/account/deletion', ['password' => 'bob', 'confirm_deletion' => '1']);
        $this->actingAs($user)->post('/account/deletion/cancel');

        Carbon::setTestNow(now()->addDays(8));
        $this->artisan('accounts:anonymize-due');

        $this->assertNull($user->fresh()->anonymized_at);
    }

    public function test_a_user_who_cancels_after_selection_but_before_the_locked_read_is_skipped(): void
    {
        $user = $this->makeUser('bob');
        $this->scheduleFor($user, now()->subMinute());
        $fired = false;

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$fired, $user)
        {
            if ($fired)
            {
                return;
            }
            $fired = true;
            DB::table('users')->where('id', $user->id)->update([
                'deletion_requested_at' => null,
                'deletion_scheduled_for' => null,
            ]);
        });

        $this->artisan('accounts:anonymize-due')->assertExitCode(0);

        $this->assertTrue($fired);
        $this->assertNull($user->fresh()->anonymized_at);
        $this->assertSame('bob', $user->fresh()->name);
        Mail::assertNothingSent();
    }

    public function test_a_group_with_two_overdue_members_is_anonymized_once(): void
    {
        [$primary, $dup] = $this->makeGroup('g', 1);
        $this->scheduleFor($primary, now()->subHour());
        $this->scheduleFor($dup, now()->subHour());

        $this->artisan('accounts:anonymize-due');

        Mail::assertSent(AccountAnonymizedMail::class, 2);
        $this->assertNotNull($primary->fresh()->anonymized_at);
        $this->assertNotNull($dup->fresh()->anonymized_at);
    }

    public function test_running_the_command_twice_anonymizes_once_and_sends_no_extra_mail(): void
    {
        $user = $this->makeUser('twice');
        $this->seedSideTables($user);
        $this->makeActiveBan($user);
        $this->scheduleFor($user, now()->subHour());

        $this->artisan('accounts:anonymize-due');
        $hashes = DB::table('ban_evasion_hashes')->count();
        $this->artisan('accounts:anonymize-due')->expectsOutputToContain('0');

        Mail::assertSent(AccountAnonymizedMail::class, 1);
        $this->assertSame($hashes, DB::table('ban_evasion_hashes')->count());
    }

    public function test_one_failing_group_does_not_stop_the_next(): void
    {
        $bad = $this->makeUser('bad');
        $good = $this->makeUser('good');
        $this->scheduleFor($bad, now()->subHour());
        $this->scheduleFor($good, now()->subHour());

        $real = app(AnonymizeUserAction::class);
        $mock = \Mockery::mock(AnonymizeUserAction::class);
        $mock->shouldReceive('execute')->andReturnUsing(function (User $user) use ($real, $bad)
        {
            if ($user->id === $bad->id)
            {
                throw new \RuntimeException('boom');
            }

            return $real->execute($user);
        });
        $this->app->instance(AnonymizeUserAction::class, $mock);

        $this->artisan('accounts:anonymize-due')->assertExitCode(0);

        $this->assertNull($bad->fresh()->anonymized_at);
        $this->assertNotNull($good->fresh()->anonymized_at);
    }

    public function test_the_command_is_scheduled_hourly(): void
    {
        // The schedule is registered when the console application starts.
        Artisan::call('list');

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'accounts:anonymize-due'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
