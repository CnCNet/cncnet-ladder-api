<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\LadderHistory;
use App\Models\Map;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\QmQueueSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

class QueueWaitPageTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private Ladder $ladder;
    private User $staff;
    private int $nextPlayer = 1;
    private int $nextMatch = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow(Carbon::create(2024, 4, 20, 20, 0, 0));
        $this->ladder = $this->makeLadder('Alpha ladder', Ladder::TWO_VS_TWO);
        $this->staff = $this->makeUser('staff');
        $this->staff->group = User::Admin;
        $this->staff->save();
    }

    private function makeLadder(string $name, string $type = Ladder::ONE_VS_ONE): Ladder
    {
        $ladder = Ladder::factory()->create(['name' => $name]);
        $ladder->ladder_type = $type;
        $ladder->save();

        return $ladder;
    }

    private function player(string $name): Player
    {
        return Player::create([
            'user_id' => $this->makeUser($name)->id,
            'username' => $name,
            'ladder_id' => $this->ladder->id,
        ]);
    }

    private function makeSession(array $attributes = [], ?Player $player = null): QmQueueSession
    {
        $player ??= $this->player('player' . $this->nextPlayer++);
        $ended = array_key_exists('ended_at', $attributes) ? $attributes['ended_at'] : now()->subHour();
        $wait = $attributes['wait_seconds'] ?? 10;

        return QmQueueSession::create($attributes + [
            'ladder_id' => $this->ladder->id,
            'player_id' => $player->id,
            'user_id' => $player->user_id,
            'joined_at' => ($ended ?? now())->copy()->subSeconds($wait),
            'ended_at' => $ended,
            'outcome' => $ended ? 'matched' : null,
            'wait_seconds' => $ended ? $wait : null,
            'qm_match_id' => $ended ? $this->nextMatch++ : null,
        ]);
    }

    private function waiting(string $name, int $seconds, array $attributes = []): QmQueueSession
    {
        $entryId = DB::table('qm_queue_entries')->insertGetId([
            'qm_match_player_id' => 1,
            'ladder_history_id' => 1,
            'rating' => 0,
            'points' => 0,
        ]);

        return $this->makeSession($attributes + [
            'ended_at' => null,
            'joined_at' => now()->subSeconds($seconds),
            'qm_queue_entry_id' => $entryId,
        ], $this->player($name));
    }

    private function page(string $query = '', ?Ladder $ladder = null)
    {
        Cache::flush();
        $ladder ??= $this->ladder;

        return $this->actingAs($this->staff)->get("/admin/queue-wait/{$ladder->id}{$query}")->assertOk();
    }

    /** The HTML of one card, found by its heading. */
    private function section(string $html, string $heading): string
    {
        $start = strpos($html, "<h3>{$heading}</h3>");
        $this->assertNotFalse($start, "No section '{$heading}'");
        $end = strpos($html, '<h3>', $start + 4);

        return substr($html, $start, $end === false ? null : $end - $start);
    }

    public function test_page_shows_all_sections_for_a_2v2_ladder(): void
    {
        foreach ([10, 20, 30, 40, 100] as $wait)
        {
            $this->makeSession(['wait_seconds' => $wait]);
        }

        $this->page()->assertSeeInOrder([
            'Summary', '1m 16s', '90th percentile wait', 'Give-up rate', '30s', 'Median wait', 'Waiting now',
            'Restricted players', 'Recent matches', 'Gave up', 'Waits by hour',
        ]);
    }

    public function test_restricted_section_is_absent_on_other_ladders(): void
    {
        foreach ([Ladder::ONE_VS_ONE, Ladder::CLAN_MATCH] as $type)
        {
            $this->page(ladder: $this->makeLadder("Other {$type}", $type))->assertDontSee('<h3>Restricted players</h3>', false);
        }
    }

    public function test_selector_lists_only_allowed_ladders(): void
    {
        $other = $this->makeLadder('Mike ladder');
        $hidden = $this->makeLadder('Hidden ladder');
        $user = $this->makeUser('mod');
        foreach ([$this->ladder, $other] as $ladder)
        {
            $ladderAdmin = new LadderAdmin();
            $ladderAdmin->user_id = $user->id;
            $ladderAdmin->ladder_id = $ladder->id;
            $ladderAdmin->moderator = true;
            $ladderAdmin->admin = false;
            $ladderAdmin->tester = false;
            $ladderAdmin->save();
        }

        $html = $this->actingAs($user)->get("/admin/queue-wait/{$this->ladder->id}")->assertOk()->getContent();
        preg_match('/<select[^>]*aria-label="Ladder".*?<\/select>/s', $html, $select);

        $this->assertStringContainsString('Alpha ladder', $select[0]);
        $this->assertStringContainsString('Mike ladder', $select[0]);
        $this->assertStringNotContainsString($hidden->name, $select[0]);
    }

    public function test_unknown_period_falls_back_to_24_hours(): void
    {
        $this->makeSession(['outcome' => 'gave_up', 'ended_at' => now()->subDays(3)], $this->player('oldtimer'));

        $this->page('?period=abc')->assertDontSee('oldtimer')->assertSee('No sessions ended in this period.');
        $this->page('?period[]=7d')->assertDontSee('oldtimer');
        $this->page('?period=7d')->assertSee('oldtimer');
    }

    public function test_longest_player_wait_in_a_match_is_highlighted_and_observers_are_ignored(): void
    {
        foreach ([5, 60, 90, 200] as $wait)
        {
            $this->makeSession(['wait_seconds' => $wait, 'qm_match_id' => 500]);
        }
        $this->makeSession(['wait_seconds' => 900, 'qm_match_id' => 500, 'is_observer' => true]);

        $matches = $this->section($this->page()->getContent(), 'Recent matches');

        foreach (['5s', '1m 0s', '1m 30s', '3m 20s', '15m 0s'] as $wait)
        {
            $this->assertStringContainsString(">{$wait}</span>", $matches);
        }
        $this->assertSame(1, substr_count($matches, 'queue-wait-longest'));
        $this->assertMatchesRegularExpression('/queue-wait-longest[^>]*>3m 20s</', $matches);
    }

    public function test_match_without_a_qm_match_row_is_listed_without_a_link(): void
    {
        $this->makeSession(['qm_match_id' => 424242], $this->player('pruned'));

        $matches = $this->section($this->page()->getContent(), 'Recent matches');

        $this->assertStringContainsString('pruned', $matches);
        $this->assertStringNotContainsString('/games/', $matches);
    }

    public function test_gave_up_list_shows_exit_type_quick_exits_and_later_matches(): void
    {
        $back = $this->player('cameback');
        $this->makeSession(['outcome' => 'gave_up', 'exit_type' => 'quit', 'ended_at' => now()->subHour()], $back);
        $this->makeSession(['ended_at' => now()->subHour()->addMinutes(9)], $back);
        $this->makeSession(['outcome' => 'left_quickly', 'exit_type' => 'client_gone', 'ended_at' => now()->subHours(2)], $this->player('dropped'));

        $list = $this->section($this->page()->getContent(), 'Gave up');
        [, $first, $second] = explode('<tr>', substr($list, strpos($list, '<tbody>')));

        $this->assertStringContainsString('cameback', $first);
        $this->assertStringContainsString('Quit', $first);
        $this->assertStringContainsString('Matched soon after', $first);
        $this->assertStringNotContainsString('Left quickly', $first);
        $this->assertStringContainsString('dropped', $second);
        $this->assertStringContainsString('Client gone', $second);
        $this->assertStringContainsString('Left quickly', $second);
        $this->assertStringNotContainsString('Matched soon after', $second);
    }

    public function test_restricted_players_have_a_badge_in_every_list(): void
    {
        $restricted = ['is_restricted' => true];
        $this->waiting('waiter', 20, $restricted);
        $this->makeSession($restricted, $this->player('winner'));
        $this->makeSession($restricted + ['outcome' => 'gave_up'], $this->player('quitter'));
        $this->makeSession($restricted + ['outcome' => 'refused'], $this->player('refusee'));
        $this->waiting('freewaiter', 10);
        $this->makeSession([], $this->player('freewinner'));
        $this->makeSession(['outcome' => 'gave_up'], $this->player('freequitter'));

        $html = $this->page()->getContent();
        preg_match_all('/<span class="queue-wait-player">\s*<span>(\w+)<\/span>(\s*<span class="badge text-bg-warning">Restricted<\/span>)?/', $html, $found, PREG_SET_ORDER);

        $names = [];
        foreach ($found as $match)
        {
            $this->assertSame(!str_starts_with($match[1], 'free'), isset($match[2]), $match[1]);
            $names[$match[1]] = true;
        }
        $this->assertEqualsCanonicalizing(
            ['waiter', 'winner', 'quitter', 'refusee', 'freewaiter', 'freewinner', 'freequitter'],
            array_keys($names)
        );
    }

    public function test_pagers_keep_the_period(): void
    {
        for ($i = 0; $i < 26; $i++)
        {
            $this->makeSession();
            $this->makeSession(['outcome' => 'gave_up']);
        }

        $html = $this->page('?period=7d')->getContent();

        $this->assertSame(25, substr_count($this->section($html, 'Recent matches'), 'queue-wait-player'));
        $this->assertSame(25, substr_count($this->section($html, 'Gave up'), 'queue-wait-player'));
        $this->assertStringContainsString('period=7d&amp;matches_page=2', $html);
        $this->assertStringContainsString('period=7d&amp;gaveup_page=2', $html);
        $this->assertSame(1, substr_count($this->section($this->page('?period=7d&matches_page=2')->getContent(), 'Recent matches'), 'queue-wait-player'));
    }

    public function test_empty_ladder_shows_empty_states(): void
    {
        $this->page()
            ->assertSee('No sessions ended in this period.')
            ->assertSee('Nobody is waiting.')
            ->assertSee('No restricted player gave up.')
            ->assertSee('No attempts were refused.')
            ->assertSee('No matches to show.')
            ->assertSee('Nobody gave up.')
            ->assertSee('No matched players in this period.')
            ->assertSee('—')
            ->assertDontSee('0%')
            ->assertDontSee('>0s<', false);
    }

    public function test_refresh_endpoint_returns_only_the_waiting_list(): void
    {
        $this->waiting('second', 50);
        $this->waiting('observer', 90, ['is_observer' => true]);
        $this->waiting('first', 200, ['last_no_match_reason' => 'points_gap']);
        $this->makeSession([], $this->player('finished'));

        $this->actingAs($this->staff)->get("/admin/queue-wait/{$this->ladder->id}/waiting")
            ->assertOk()
            ->assertSeeInOrder(['first', '3m 20s', 'Points gap', 'observer', 'Observer', '1m 30s', 'second', '50s'])
            ->assertDontSee('finished')
            ->assertDontSee('Recent matches')
            ->assertDontSee('<html', false);

        $this->assertMatchesRegularExpression('/>2<\/div>\s*<div class="text-muted">Waiting now</', $this->page()->getContent());
    }

    public function test_renamed_player_is_shown_with_the_new_name(): void
    {
        $player = $this->player('beforename');
        $this->makeSession(['outcome' => 'gave_up'], $player);
        $this->makeSession(['outcome' => 'refused'], $player);
        $this->page()->assertSee('beforename');

        $player->username = 'aftername';
        $player->save();

        $this->page()->assertSee('aftername')->assertDontSee('beforename');
    }

    public function test_query_count_does_not_grow_with_rows(): void
    {
        $count = function (int $rows): int
        {
            $this->ladder = $this->makeLadder("Ladder with {$rows}", Ladder::TWO_VS_TWO);
            for ($i = 0; $i < $rows; $i++)
            {
                $this->makeSession();
                $this->makeSession(['outcome' => 'gave_up', 'is_restricted' => true]);
                $this->makeSession(['outcome' => 'refused', 'is_restricted' => true]);
                $this->waiting("waiter{$rows}x{$i}", 10);
            }

            Cache::flush();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($this->staff->fresh())->get("/admin/queue-wait/{$this->ladder->id}")->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        // the first request also pays for one-off lookups
        $count(1);

        $this->assertSame($count(2), $count(25));
    }

    /** Names in the ladder selector, in the order shown. */
    private function selectorNames(string $html): array
    {
        preg_match('/<select[^>]*aria-label="Ladder".*?<\/select>/s', $html, $select);
        preg_match_all('/<option[^>]*>([^<]*)<\/option>/', $select[0], $options);

        return $options[1];
    }

    private function matchMade(Ladder $ladder, int $daysAgo = 0): void
    {
        DB::table('qm_matches')->insert([
            'ladder_id' => $ladder->id,
            'qm_map_id' => 1,
            'seed' => 1,
            'tier' => 1,
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_selector_lists_the_most_active_ladder_first_for_every_period(): void
    {
        $this->makeLadder('Bravo ladder');
        $charlie = $this->makeLadder('Charlie ladder');
        $delta = $this->makeLadder('Delta ladder');
        // Charlie is busiest over 7 days, though Delta has the most in the last 24 hours
        for ($i = 0; $i < 3; $i++)
        {
            $this->matchMade($charlie, daysAgo: 3);
        }
        $this->matchMade($delta);

        foreach (['', '?period=24h', '?period=7d', '?period=30d'] as $period)
        {
            $this->assertSame(
                ['Charlie ladder', 'Delta ladder', 'Alpha ladder', 'Bravo ladder'],
                $this->selectorNames($this->page($period)->getContent()),
                $period
            );
        }
    }

    public function test_moderator_selector_is_sorted_and_lists_only_their_ladders(): void
    {
        $busy = $this->makeLadder('Mike ladder');
        $hidden = $this->makeLadder('Hidden ladder');
        $this->matchMade($busy);
        for ($i = 0; $i < 3; $i++)
        {
            $this->matchMade($hidden);
        }
        $user = $this->makeUser('mod');
        foreach ([$this->ladder, $busy] as $ladder)
        {
            $ladderAdmin = new LadderAdmin();
            $ladderAdmin->user_id = $user->id;
            $ladderAdmin->ladder_id = $ladder->id;
            $ladderAdmin->moderator = true;
            $ladderAdmin->admin = false;
            $ladderAdmin->tester = false;
            $ladderAdmin->save();
        }
        Cache::flush();

        $html = $this->actingAs($user)->get("/admin/queue-wait/{$this->ladder->id}")->assertOk()->getContent();

        $this->assertSame(['Mike ladder', 'Alpha ladder'], $this->selectorNames($html));
    }

    /** A matched session backed by real match, game and map rows. */
    private function makeRecordedMatch(LadderHistory $history, string $mapName): int
    {
        $ladderId = $history->ladder_id;
        $map = Map::factory()->create(['ladder_id' => $ladderId, 'spawn_count' => 2, 'filename' => 'test.map']);
        $qmMap = QmMap::factory()->create([
            'ladder_id' => $ladderId,
            'map_pool_id' => 1,
            'map_id' => $map->id,
            'description' => $mapName,
            'valid' => 1,
            'bit_idx' => 0,
            'spawn_order' => '0,0',
            'allowed_sides' => '0',
        ]);
        $gameId = DB::table('games')->insertGetId(['ladder_history_id' => $history->id]);
        $matchId = DB::table('qm_matches')->insertGetId([
            'ladder_id' => $ladderId,
            'qm_map_id' => $qmMap->id,
            'game_id' => $gameId,
            'seed' => 1,
            'tier' => 1,
            'created_at' => now(),
        ]);
        $this->makeSession(['ladder_id' => $ladderId, 'qm_match_id' => $matchId]);

        return $gameId;
    }

    private function history(Ladder $ladder): LadderHistory
    {
        return LadderHistory::factory()->create([
            'ladder_id' => $ladder->id,
            'starts' => now()->startOfMonth(),
            'ends' => now()->endOfMonth(),
        ]);
    }

    public function test_recent_match_shows_the_game_link_and_map_name(): void
    {
        $history = $this->history($this->ladder);
        $gameId = $this->makeRecordedMatch($history, 'Frozen Crossing');

        $matches = $this->section($this->page()->getContent(), 'Recent matches');

        $this->assertStringContainsString("href=\"/ladder/{$history->short}/{$this->ladder->abbreviation}/games/{$gameId}\"", $matches);
        $this->assertStringContainsString('Frozen Crossing', $matches);
    }

    public function test_query_count_is_the_same_for_2_and_25_matches_with_games_and_maps(): void
    {
        $count = function (int $matches): int
        {
            $this->ladder = $this->makeLadder("Ladder with {$matches} matches");
            $history = $this->history($this->ladder);
            for ($i = 0; $i < $matches; $i++)
            {
                $this->makeRecordedMatch($history, "Map {$i}");
            }

            Cache::flush();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $html = $this->actingAs($this->staff->fresh())->get("/admin/queue-wait/{$this->ladder->id}")->assertOk()->getContent();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($matches, substr_count($this->section($html, 'Recent matches'), '/games/'));

            return $queries;
        };

        // the first request also pays for one-off lookups
        $count(1);

        $this->assertSame($count(2), $count(25));
    }

    public function test_admin_index_links_to_the_dashboard(): void
    {
        $user = $this->makeUser('mod');
        $ladderAdmin = new LadderAdmin();
        $ladderAdmin->user_id = $user->id;
        $ladderAdmin->ladder_id = $this->ladder->id;
        $ladderAdmin->moderator = true;
        $ladderAdmin->admin = false;
        $ladderAdmin->tester = false;
        $ladderAdmin->save();

        $this->actingAs($user)->get('/admin')->assertOk()->assertSee(route('admin.queue-wait'), false);
    }
}
