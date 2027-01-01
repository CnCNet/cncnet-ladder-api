<?php

namespace Tests\Feature\MapPolls;

use App\Models\MapPoll;
use App\Models\MapPool;
use App\Models\QmMap;
use App\Models\QmMatch;
use App\Services\MapPolls\MapPollResults;
use App\Services\MapPolls\MapPollService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollStatsTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->travelTo('2027-03-20 12:00:00');
    }

    /** A match with a result, so it counts as a game played. */
    private function playedMatch(QmMap $map, array $entries, array $observers = []): QmMatch
    {
        $match = $this->makeMatchWithVetoes($map, $entries, $observers);
        DB::table('games')->where('id', $match->game_id)->update(['game_report_id' => $match->game_id]);

        return $match;
    }

    /** Stats read with a cold cache, keyed by pool position. */
    private function stats(MapPoll $poll): array
    {
        Cache::flush();
        $poll = MapPoll::with('maps')->find($poll->id);
        $stats = app(MapPollResults::class)->stats($poll);

        return [
            'from' => $stats['from']?->toDateTimeString(),
            'until' => $stats['until']->toDateTimeString(),
            'entries' => $stats['entries'],
            'games' => $poll->maps->map(fn ($map) => $stats['maps'][$map->id]['games'])->all(),
            'vetoes' => $poll->maps->map(fn ($map) => $stats['maps'][$map->id]['vetoes'])->all(),
        ];
    }

    private function page(MapPoll $poll)
    {
        return $this->actingAs($this->makeMod('mod' . ++$this->userCount))
            ->get("/admin/map-polls/{$this->ladder->id}/{$poll->id}")
            ->assertOk();
    }

    public function test_veto_rate_is_per_match_entry_from_the_oldest_retained_match(): void
    {
        [$a, $b] = $this->poolMaps()->all();
        $this->travelTo('2027-03-01 10:00:00');
        $this->playedMatch($a, [[0], [], [], []]);
        $this->travelTo('2027-03-10 10:00:00');
        $this->playedMatch($b, [[0, 1], [], [], []]);
        $this->travelTo('2027-03-20 12:00:00');
        $poll = $this->openPoll();

        $this->assertSame([
            'from' => '2027-03-01 10:00:00',
            'until' => '2027-03-20 12:00:00',
            'entries' => 8,
            'games' => [1, 1, 0, 0],
            'vetoes' => [2, 1, 0, 0],
        ], $this->stats($poll));

        $rows = app(MapPollResults::class)->rows($poll, 'veto', 'desc');
        $this->assertEquals([25, 12.5, 0, 0], $rows->pluck('veto')->all());
        $this->page($poll)->assertSee('25%')->assertSee('1 Mar 2027, 10:00 to');
    }

    public function test_other_pools_later_matches_observers_and_entries_without_choices_do_not_count(): void
    {
        $map = $this->poolMaps()->first();
        $otherPool = MapPool::factory()->create(['ladder_id' => $this->ladder->id]);
        $elsewhere = $map->replicate();
        $elsewhere->map_pool_id = $otherPool->id;
        $elsewhere->save();

        $this->travelTo('2027-03-01 10:00:00');
        $this->playedMatch($elsewhere, [[0], [0]]);
        $this->travelTo('2027-03-10 10:00:00');
        $this->playedMatch($map, [[0], null], [[0]]);
        $poll = $this->openPoll();
        app(MapPollService::class)->close($poll);
        $this->travelTo('2027-03-11 10:00:00');
        $this->playedMatch($map, [[0], [0]]);

        $this->assertSame([
            'from' => '2027-03-10 10:00:00',
            'until' => '2027-03-10 10:00:00',
            'entries' => 1,
            'games' => [1, 0, 0, 0],
            'vetoes' => [1, 0, 0, 0],
        ], $this->stats($poll));
    }

    public function test_a_choice_list_too_short_to_reach_a_map_is_not_a_veto(): void
    {
        $map = $this->poolMaps()->first();
        $match = $this->playedMatch($map, []);
        $this->insertMatchEntry($match, '-2');
        $poll = $this->openPoll();

        $this->assertSame([1, 0, 0, 0], $this->stats($poll)['vetoes']);
    }

    public function test_games_need_a_result_and_must_fall_in_the_period(): void
    {
        $map = $this->poolMaps()->first();
        $history = $this->historyFor($this->ladder);
        $this->insertGame($history->id, ['qm_map_id' => $map->id, 'game_report_id' => 900, 'created_at' => now()->subDays(5)]);
        $this->playedMatch($map, [[]]);
        $this->makeMatchWithVetoes($map, [[]]);
        $this->travel(1)->hours();
        $poll = $this->openPoll();
        app(MapPollService::class)->close($poll);
        $this->insertGame($history->id, ['qm_map_id' => $map->id, 'game_report_id' => 901, 'created_at' => now()->addHour()]);

        $this->assertSame([1, 0, 0, 0], $this->stats($poll)['games']);
    }

    public function test_without_matches_there_are_no_games_and_no_veto_rate(): void
    {
        $poll = $this->openPoll();

        $stats = $this->stats($poll);
        $this->assertNull($stats['from']);
        $this->assertSame([0, 0, 0, 0], $stats['games']);
        $this->page($poll)
            ->assertSee('No Quick Matches are available for this pool')
            ->assertSee('<td class="text-end">—</td>', false);
    }

    private function matchQueries(callable $callback): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $callback();
        $queries = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn ($q) => preg_match('/`(games|qm_matches|qm_match_players)`/', $q))
            ->values()->all();
        DB::disableQueryLog();

        return $queries;
    }

    public function test_results_opened_again_within_ten_minutes_read_the_cache(): void
    {
        $this->playedMatch($this->poolMaps()->first(), [[0]]);
        $poll = $this->openPoll();

        $this->assertNotEmpty($this->matchQueries(fn () => $this->page($poll)));
        $this->travel(9)->minutes();
        $this->assertSame([], $this->matchQueries(fn () => $this->page($poll)));
        $this->travel(2)->minutes();
        $this->assertNotEmpty($this->matchQueries(fn () => $this->page($poll)));
    }

    public function test_saved_figures_are_read_without_the_match_tables_and_survive_pruning(): void
    {
        $this->travelTo('2027-03-01 10:00:00');
        $this->playedMatch($this->poolMaps()->first(), [[0], []]);
        $this->travelTo('2027-03-02 10:00:00');
        $poll = $this->openPoll(closesAt: now()->addHour());
        $open = $this->openPoll($this->makePollLadder('o', 'Other ladder'));
        $this->travelTo('2027-03-02 12:00:00');
        $before = $this->stats($poll);

        Artisan::call('map-polls:save-stats');
        $savedAt = $poll->fresh()->stats_saved_at;
        $this->assertNotNull($savedAt);
        $this->assertNull($open->fresh()->stats_saved_at);

        $this->travelTo('2027-04-01 00:00:00');
        Artisan::call('map-polls:save-stats');
        $this->assertTrue($poll->fresh()->stats_saved_at->equalTo($savedAt));

        Artisan::call('QmMatchPlayers:prune');
        Artisan::call('QmMatches:prune');
        $this->assertSame(0, DB::table('qm_matches')->count());
        $this->assertSame(0, DB::table('qm_match_players')->count());

        Cache::flush();
        $this->assertSame([], $this->matchQueries(fn () => $this->page($poll)->assertSee('50%')));
        $this->assertSame($before, $this->stats($poll));
    }

    public function test_the_command_succeeds_before_the_tables_exist(): void
    {
        $this->withoutPollTables(function ()
        {
            $this->assertSame(0, Artisan::call('map-polls:save-stats'));
        });
    }

    public function test_the_command_is_scheduled_every_ten_minutes_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'map-polls:save-stats'));

        $this->assertNotNull($event);
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
    }
}
