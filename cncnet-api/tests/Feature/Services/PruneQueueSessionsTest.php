<?php

namespace Tests\Feature\Services;

use App\Models\QmQueueSession;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneQueueSessionsTest extends TestCase
{
    use RefreshDatabase;

    private function sessionStarted(int $daysAgo): QmQueueSession
    {
        return QmQueueSession::create([
            'ladder_id' => 1,
            'player_id' => 1,
            'user_id' => 1,
            'joined_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_sessions_older_than_90_days_are_deleted(): void
    {
        $old = $this->sessionStarted(91);
        $recent = $this->sessionStarted(89);

        $this->artisan('QmQueueSessions:prune')->assertSuccessful();

        $this->assertNull(QmQueueSession::find($old->id));
        $this->assertNotNull(QmQueueSession::find($recent->id));
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command ?? '', 'QmQueueSessions:prune'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
