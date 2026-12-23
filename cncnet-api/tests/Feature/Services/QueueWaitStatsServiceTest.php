<?php

namespace Tests\Feature\Services;

use App\Http\Services\QueueWaitStatsService;
use App\Models\Ladder;
use App\Models\QmQueueSession;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QueueWaitStatsServiceTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2024, 4, 20, 20, 0, 0));
        $this->ladder = Ladder::factory()->create();
    }

    private function makeSession(array $attributes = []): QmQueueSession
    {
        $ended = array_key_exists('ended_at', $attributes) ? $attributes['ended_at'] : now()->subHour();
        $wait = $attributes['wait_seconds'] ?? 0;

        return QmQueueSession::create($attributes + [
            'ladder_id' => $this->ladder->id,
            'player_id' => 1,
            'user_id' => 1,
            'joined_at' => ($ended ?? now())->copy()->subSeconds($wait),
            'ended_at' => $ended,
            'outcome' => $ended ? 'matched' : null,
            'wait_seconds' => $ended ? $wait : null,
        ]);
    }

    private function summary(string $period = '24h'): array
    {
        Cache::flush();

        return app(QueueWaitStatsService::class)->summary($this->ladder, $period);
    }

    private function queued(array $attributes): QmQueueSession
    {
        $entryId = DB::table('qm_queue_entries')->insertGetId([
            'qm_match_player_id' => 1,
            'ladder_history_id' => 1,
            'rating' => 0,
            'points' => 0,
        ]);

        return $this->makeSession($attributes + ['ended_at' => null, 'qm_queue_entry_id' => $entryId]);
    }

    private function twoVsTwo(): void
    {
        $this->ladder->ladder_type = Ladder::TWO_VS_TWO;
        $this->ladder->save();
    }

    public function test_only_matched_player_sessions_count_as_waits(): void
    {
        foreach ([10, 20, 30, 40, 100] as $wait)
        {
            $this->makeSession(['wait_seconds' => $wait]);
        }
        $this->makeSession(['outcome' => 'gave_up', 'wait_seconds' => 5000]);
        $this->makeSession(['outcome' => 'ai_match', 'wait_seconds' => 5000]);

        $summary = $this->summary();

        $this->assertEquals(30, $summary['median']);
        $this->assertEquals(76, round($summary['p90']));
    }

    public function test_give_up_rate_ignores_the_other_outcomes(): void
    {
        $counts = ['matched' => 6, 'gave_up' => 2, 'left_quickly' => 5, 'matched_elsewhere' => 4, 'ai_match' => 3, 'removed' => 2, 'refused' => 7];
        foreach ($counts as $outcome => $count)
        {
            for ($i = 0; $i < $count; $i++)
            {
                $this->makeSession(['outcome' => $outcome, 'wait_seconds' => $outcome === 'matched' ? 60 : 9000]);
            }
        }

        $summary = $this->summary();

        $this->assertEquals(0.25, $summary['give_up_rate']);
        $this->assertEquals(60, $summary['median']);
        $this->assertEquals(60, $summary['p90']);
        $this->assertEquals($counts, $summary['outcomes']);
    }

    public function test_observers_do_not_change_the_figures(): void
    {
        $this->makeSession(['wait_seconds' => 60]);
        $this->makeSession(['wait_seconds' => 900, 'is_observer' => true]);
        $this->makeSession(['outcome' => 'gave_up', 'is_observer' => true]);

        $summary = $this->summary();

        $this->assertEquals(60, $summary['median']);
        $this->assertEquals(0.0, $summary['give_up_rate']);
        $this->assertSame(1, $summary['outcomes']['matched']);
    }

    public function test_period_limits_the_sessions(): void
    {
        $this->makeSession(['ended_at' => now()->subHours(2)]);
        $this->makeSession(['ended_at' => now()->subDays(3)]);
        $this->makeSession(['ended_at' => now()->subDays(20)]);

        $this->assertSame(1, $this->summary('24h')['outcomes']['matched']);
        $this->assertSame(2, $this->summary('7d')['outcomes']['matched']);
        $this->assertSame(3, $this->summary('30d')['outcomes']['matched']);
    }

    public function test_other_ladders_are_left_out(): void
    {
        $other = Ladder::factory()->create();
        $this->makeSession(['ladder_id' => $other->id]);
        $this->makeSession(['ladder_id' => $other->id, 'outcome' => 'gave_up']);
        $this->queued(['ladder_id' => $other->id]);
        $service = app(QueueWaitStatsService::class);

        $this->assertSame(0, $this->summary()['outcomes']['matched']);
        $this->assertCount(0, $service->waitingNow($this->ladder));
        $this->assertSame(0, $service->recentMatches($this->ladder, '24h')->total());
        $this->assertSame(0, $service->gaveUp($this->ladder, '24h')->total());
    }

    public function test_waiting_players_are_sorted_by_longest_wait(): void
    {
        foreach ([50, 200, 90] as $seconds)
        {
            $this->queued(['joined_at' => now()->subSeconds($seconds)]);
        }

        $waiting = app(QueueWaitStatsService::class)->waitingNow($this->ladder);

        $this->assertEquals(
            [200, 90, 50],
            $waiting->map(fn ($s) => (int) $s->joined_at->diffInSeconds(now()))->all()
        );
    }

    public function test_open_session_without_a_queue_entry_is_not_waiting(): void
    {
        $this->makeSession(['ended_at' => null, 'qm_queue_entry_id' => 999999]);

        $this->assertCount(0, app(QueueWaitStatsService::class)->waitingNow($this->ladder));
    }

    public function test_matched_soon_covers_10_minutes_on_any_ladder(): void
    {
        $left = now()->subHour();
        $other = Ladder::factory()->create();
        $soon = $this->makeSession(['user_id' => 1, 'outcome' => 'gave_up', 'ended_at' => $left]);
        $late = $this->makeSession(['user_id' => 2, 'outcome' => 'gave_up', 'ended_at' => $left]);
        $observed = $this->makeSession(['user_id' => 3, 'outcome' => 'gave_up', 'ended_at' => $left]);
        $this->makeSession(['user_id' => 1, 'ladder_id' => $other->id, 'ended_at' => $left->copy()->addMinutes(9)]);
        $this->makeSession(['user_id' => 2, 'ladder_id' => $other->id, 'ended_at' => $left->copy()->addMinutes(11)]);
        $this->makeSession(['user_id' => 3, 'ended_at' => $left->copy()->addMinute(), 'is_observer' => true]);

        $rows = app(QueueWaitStatsService::class)->gaveUp($this->ladder, '24h')->getCollection()->keyBy('id');

        $this->assertTrue($rows[$soon->id]->matched_soon);
        $this->assertFalse($rows[$late->id]->matched_soon);
        $this->assertFalse($rows[$observed->id]->matched_soon);
    }

    public function test_restricted_players_are_compared_with_everyone_else(): void
    {
        $this->twoVsTwo();
        $restricted = ['is_restricted' => true];
        $this->makeSession($restricted + ['wait_seconds' => 300]);
        $this->makeSession($restricted + ['outcome' => 'gave_up', 'last_no_match_reason' => 'restricted_range']);
        $this->makeSession($restricted + ['outcome' => 'gave_up', 'last_no_match_reason' => 'restricted_range']);
        $this->makeSession($restricted + ['outcome' => 'gave_up', 'last_no_match_reason' => 'too_few_players']);
        $this->makeSession($restricted + ['outcome' => 'refused', 'player_id' => 7]);
        $this->makeSession($restricted + ['outcome' => 'refused', 'player_id' => 7]);
        $this->makeSession(['wait_seconds' => 40]);

        $section = $this->summary()['restricted'];

        $this->assertSame(4, $section['restricted']['attempts']);
        $this->assertEquals(0.25, $section['restricted']['match_rate']);
        $this->assertEquals(300, $section['restricted']['median']);
        $this->assertEquals(300, $section['restricted']['p90']);
        $this->assertSame(1, $section['others']['attempts']);
        $this->assertEquals(40, $section['others']['median']);
        $this->assertSame(
            [['reason' => 'restricted_range', 'total' => 2], ['reason' => 'too_few_players', 'total' => 1]],
            $section['reasons']
        );
        $this->assertCount(1, $section['refused']);
        $this->assertSame([7, 2], [$section['refused'][0]['player_id'], $section['refused'][0]['total']]);
    }

    public function test_waits_are_grouped_by_the_hour_of_joining(): void
    {
        $this->makeSession(['wait_seconds' => 60, 'ended_at' => Carbon::create(2024, 4, 19, 14, 6, 0), 'joined_at' => Carbon::create(2024, 4, 19, 14, 5, 0)]);
        $this->makeSession(['wait_seconds' => 120, 'ended_at' => Carbon::create(2024, 4, 18, 14, 52, 0), 'joined_at' => Carbon::create(2024, 4, 18, 14, 50, 0)]);

        $hours = $this->summary('7d')['hours'];

        $this->assertSame(2, $hours[14]['matched']);
        $this->assertEquals(90, $hours[14]['median']);
        $this->assertSame(0, $hours[15]['matched']);
        $this->assertNull($hours[15]['median']);
    }

    private function namedLadders(string ...$names): array
    {
        return array_map(fn ($name) => Ladder::factory()->create(['name' => $name]), $names);
    }

    private function matched(Ladder $ladder, int $count = 1, int $daysAgo = 0): void
    {
        for ($i = 0; $i < $count; $i++)
        {
            DB::table('qm_matches')->insert([
                'ladder_id' => $ladder->id,
                'qm_map_id' => 1,
                'seed' => 1,
                'tier' => 1,
                'created_at' => now()->subDays($daysAgo),
            ]);
        }
    }

    /** Names in activity order, given the ladders in name order as the controller loads them. */
    private function sortedNames(array $ladders): array
    {
        $byName = collect($ladders)->sortBy('name')->values();

        return app(QueueWaitStatsService::class)->sortByActivity($byName)->pluck('name')->all();
    }

    public function test_ladders_are_sorted_by_matches_made_in_the_last_7_days(): void
    {
        $ladders = $this->namedLadders('Alpha', 'Bravo', 'Charlie');
        [, $bravo, $charlie] = $ladders;
        $this->matched($bravo);
        $this->matched($charlie, 3, daysAgo: 6);

        $this->assertSame(['Charlie', 'Bravo', 'Alpha'], $this->sortedNames($ladders));
    }

    public function test_ladders_with_equal_or_no_activity_are_sorted_by_name(): void
    {
        $ladders = $this->namedLadders('Echo', 'Delta', 'Charlie', 'Bravo', 'Alpha');
        [, $delta, $charlie, $bravo] = $ladders;
        $this->matched($charlie, 3);
        $this->matched($delta);
        $this->matched($bravo);

        $this->assertSame(['Charlie', 'Bravo', 'Delta', 'Alpha', 'Echo'], $this->sortedNames($ladders));
    }

    public function test_matches_made_8_days_ago_do_not_count_as_activity(): void
    {
        $ladders = $this->namedLadders('Alpha', 'Bravo');
        [$alpha, $bravo] = $ladders;
        $this->matched($alpha);
        $this->matched($bravo, 5, daysAgo: 8);

        $this->assertSame(['Alpha', 'Bravo'], $this->sortedNames($ladders));
    }

    public function test_activity_does_not_need_queue_sessions(): void
    {
        $ladders = $this->namedLadders('Alpha', 'Bravo');
        $this->matched($ladders[1], 2);

        $this->assertSame(0, QmQueueSession::count());
        $this->assertSame(['Bravo', 'Alpha'], $this->sortedNames($ladders));
    }

    public function test_activity_is_read_once_for_all_users_within_60_seconds(): void
    {
        $ladders = $this->namedLadders('Alpha', 'Bravo', 'Charlie');
        [, $bravo, $charlie] = $ladders;
        $this->matched($charlie, 2);
        $this->matched($bravo);
        DB::enableQueryLog();
        DB::flushQueryLog();

        // all ladders for site staff, then only a moderator's own
        $this->assertSame(['Charlie', 'Bravo', 'Alpha'], $this->sortedNames($ladders));
        $this->assertSame(['Bravo', 'Alpha'], $this->sortedNames([$ladders[0], $bravo]));

        $this->assertCount(1, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'qm_matches')));
        DB::disableQueryLog();
    }

    public function test_ladder_without_sessions_has_no_figures(): void
    {
        $this->twoVsTwo();

        $summary = $this->summary();

        $this->assertNull($summary['median']);
        $this->assertNull($summary['p90']);
        $this->assertNull($summary['give_up_rate']);
        $this->assertNull($summary['restricted']['restricted']['match_rate']);
        $this->assertSame([], $summary['restricted']['refused']);
        $this->assertSame(0, array_sum($summary['outcomes']));
    }
}
