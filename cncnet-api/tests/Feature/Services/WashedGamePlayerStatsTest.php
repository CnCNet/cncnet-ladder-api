<?php

namespace Tests\Feature\Services;

use App\Http\Services\ChartService;
use App\Http\Services\LadderService;
use App\Http\Services\StatsService;
use App\Models\Game;
use App\Models\GameReport;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\PlayerCache;
use App\Models\PlayerCacheUpdate;
use App\Models\QmMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

/**
 * Washed (draw) games count as neither a game played, a win nor a loss.
 */
class WashedGamePlayerStatsTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private $ladder;
    private $history;
    private array $players = [];

    private const DRAW = ['draw' => 1, 'won' => 0, 'points' => 0, 'disconnected' => 1];
    private const WIN = ['won' => 1, 'points' => 10];
    private const LOSS = ['won' => 0, 'defeated' => 1, 'points' => -10];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->ladder = $this->makeLadder(4, true);
        $this->history = $this->makeLadderHistory($this->ladder);

        foreach (['a1', 'a2', 'b1', 'b2'] as $name)
        {
            $this->players[$name] = $this->makePlayerForLadder($name, $this->ladder, $this->makeUser($name));
        }
    }

    /**
     * @param array $rows list of [playerName, attrs]; attrs may include stats2 columns under 'stats'
     */
    private function makeGame(array $rows, bool $best = true, $ladder = null, $history = null, array $gameAttrs = []): GameReport
    {
        $ladder = $ladder ?? $this->ladder;
        $history = $history ?? $this->history;
        $qmMap = QmMap::where('ladder_id', $ladder->id)->first();
        $game = Game::find($this->makeQmMatch($ladder, $qmMap)->game_id);
        $game->ladder_history_id = $history->id;
        foreach ($gameAttrs as $k => $v)
            $game->$k = $v;
        $game->save();

        $first = $this->players[$rows[0][0]];
        $reportId = DB::table('game_reports')->insertGetId([
            'game_id' => $game->id,
            'player_id' => $first->id,
            'best_report' => $best ? 1 : 0,
            'manual_report' => 0,
            'duration' => 100,
            'valid' => 1,
            'finished' => 1,
            'fps' => 30,
            'oos' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($best)
        {
            $game->game_report_id = $reportId;
            $game->save();
        }

        foreach ($rows as $i => [$name, $attrs])
        {
            $stats = $attrs['stats'] ?? [];
            unset($attrs['stats']);
            $this->insertPgr($game->id, $reportId, $this->players[$name]->id, $attrs, $stats, $i);
        }

        return GameReport::find($reportId);
    }

    private function insertPgr(int $gameId, int $reportId, int $playerId, array $attrs, array $stats, int $localId = 0): void
    {
        $pgrId = DB::table('player_game_reports')->insertGetId(array_merge([
            'game_id' => $gameId,
            'game_report_id' => $reportId,
            'player_id' => $playerId,
            'local_id' => $localId,
            'local_team_id' => $localId < 2 ? 0 : 2,
            'team' => $localId < 2 ? 0 : 1,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        $statsId = DB::table('stats2')->insertGetId(array_merge(['player_game_report_id' => $pgrId], $stats));
        DB::table('player_game_reports')->where('id', $pgrId)->update(['stats_id' => $statsId]);
    }

    private function rows(array $a, array $b, array $extra = []): array
    {
        return [['a1', $a + $extra], ['a2', $a + $extra], ['b1', $b + $extra], ['b2', $b + $extra]];
    }

    private function makeWashedGame(array $extra = [], bool $best = true, array $gameAttrs = []): GameReport
    {
        return $this->makeGame($this->rows(self::DRAW, self::DRAW, $extra), $best, null, null, $gameAttrs);
    }

    private function makeWonGame(array $extra = [], array $gameAttrs = []): GameReport
    {
        return $this->makeGame($this->rows(self::WIN, self::LOSS, $extra), true, null, null, $gameAttrs);
    }

    private function seedCache($player, int $games, int $wins, int $points = 100, $history = null, int $fps = 0): PlayerCache
    {
        return PlayerCache::forceCreate([
            'ladder_history_id' => ($history ?? $this->history)->id,
            'player_id' => $player->id,
            'player_name' => $player->username,
            'tier' => 1,
            'points' => $points, 'wins' => $wins, 'games' => $games, 'percentile' => 0, 'fps' => $fps,
        ]);
    }

    private function seedAllCaches(int $games, int $wins, int $points = 100): void
    {
        foreach ($this->players as $p)
            $this->seedCache($p, $games, $wins, $points);
    }

    private function cacheFor($player, $history = null): ?PlayerCache
    {
        return PlayerCache::where('ladder_history_id', ($history ?? $this->history)->id)->where('player_id', $player->id)->first();
    }

    /**
     * a1 gets 3 wins, 2 losses and 1 washed game, tracked through updateCache.
     */
    private function playSeasonThroughUpdateCache(): void
    {
        $service = new LadderService();
        for ($i = 0; $i < 3; $i++)
            $service->updateCache($this->makeWonGame());
        for ($i = 0; $i < 2; $i++)
            $service->updateCache($this->makeGame($this->rows(self::LOSS, self::WIN)));
        $service->updateCache($this->makeWashedGame());
    }

    public function test_update_cache_does_not_count_washed_game(): void
    {
        $this->seedAllCaches(5, 2);

        (new LadderService())->updateCache($this->makeWashedGame());

        foreach ($this->players as $p)
        {
            $cache = $this->cacheFor($p);
            $this->assertEquals(5, $cache->games);
            $this->assertEquals(2, $cache->wins);
            $this->assertEquals(100, $cache->points);
            $this->assertTrue(PlayerCacheUpdate::where('player_cache_id', $cache->id)->exists());
        }
    }

    public function test_update_cache_creates_empty_cache_for_washed_only_game(): void
    {
        (new LadderService())->updateCache($this->makeWashedGame());

        foreach ($this->players as $p)
        {
            $cache = $this->cacheFor($p);
            $this->assertNotNull($cache);
            $this->assertEquals(0, $cache->games);
            $this->assertEquals(0, $cache->wins);
            $this->assertEquals(0, $cache->points);
        }
    }

    public function test_undo_cache_does_not_uncount_washed_game(): void
    {
        $this->seedAllCaches(5, 2);

        (new LadderService())->undoCache($this->makeWashedGame());

        foreach ($this->players as $p)
        {
            $cache = $this->cacheFor($p);
            $this->assertEquals(5, $cache->games);
            $this->assertEquals(2, $cache->wins);
            $this->assertTrue(PlayerCacheUpdate::where('player_cache_id', $cache->id)->exists());
        }
    }

    public function test_auto_wash_replacing_best_report_removes_game(): void
    {
        $this->seedAllCaches(5, 2);
        $service = new LadderService();

        $normal = $this->makeWonGame();
        $service->updateCache($normal);
        $this->assertEquals(6, $this->cacheFor($this->players['a1'])->games);

        $washed = $this->makeGame($this->rows(self::DRAW, self::DRAW), false);
        $service->undoCache($normal);
        $service->updateCache($washed);

        foreach ($this->players as $p)
        {
            $cache = $this->cacheFor($p);
            $this->assertEquals(5, $cache->games);
            $this->assertEquals(2, $cache->wins);
        }
    }

    public function test_rereporting_washed_game_with_winner_counts_it_again(): void
    {
        $this->seedAllCaches(5, 2);
        $service = new LadderService();

        $washed = $this->makeWashedGame();
        $service->undoCache($washed);
        $service->updateCache($this->makeGame($this->rows(['draw' => 0] + self::WIN, ['draw' => 0] + self::LOSS), false));

        foreach (['a1', 'a2'] as $n)
        {
            $this->assertEquals(6, $this->cacheFor($this->players[$n])->games);
            $this->assertEquals(3, $this->cacheFor($this->players[$n])->wins);
        }
        foreach (['b1', 'b2'] as $n)
        {
            $this->assertEquals(6, $this->cacheFor($this->players[$n])->games);
            $this->assertEquals(2, $this->cacheFor($this->players[$n])->wins);
        }
    }

    public function test_washed_spectator_row_is_not_counted(): void
    {
        $observer = $this->makePlayerForLadder('watcher', $this->ladder, $this->makeUser('watcher'));
        $this->players['watcher'] = $observer;

        $rows = $this->rows(self::DRAW, self::DRAW);
        $rows[] = ['watcher', ['spectator' => 1] + self::DRAW];
        $report = $this->makeGame($rows);

        (new LadderService())->updateCache($report);

        $this->assertNull($this->cacheFor($observer));
    }

    public function test_games_excluding_draws_skips_washed_games(): void
    {
        $this->playSeasonThroughUpdateCache();
        $p = $this->players['a1'];

        $this->assertEquals(5, $p->gamesExcludingDraws($this->history));
        $this->assertEquals(3, $p->wins($this->history));
    }

    public function test_total_games_still_counts_washed_games_for_points(): void
    {
        $this->playSeasonThroughUpdateCache();

        $this->assertEquals(6, $this->players['a1']->totalGames($this->history));
    }

    public function test_games_today_excludes_washed_games(): void
    {
        $this->makeWonGame();
        $this->makeWashedGame();

        $this->assertEquals(1, $this->players['a1']->totalGames24Hours($this->history));
    }

    public function test_games_excluding_draws_ignores_spectator_rows(): void
    {
        $observer = $this->makePlayerForLadder('watcher', $this->ladder, $this->makeUser('watcher'));
        $this->players['watcher'] = $observer;
        $rows = $this->rows(self::DRAW, self::DRAW);
        $rows[] = ['watcher', ['spectator' => 1] + self::DRAW];
        $this->makeGame($rows);

        $this->assertEquals(0, $observer->gamesExcludingDraws($this->history));
    }

    public function test_update_player_cache_command_excludes_washed_games(): void
    {
        $this->makeWonGame();
        $this->makeWonGame();
        $this->makeWonGame();
        $this->makeGame($this->rows(self::LOSS, self::WIN));
        $this->makeGame($this->rows(self::LOSS, self::WIN));
        $this->makeWashedGame();

        $cache = $this->seedCache($this->players['a1'], 6, 3);
        $cache->mark();

        $this->artisan('update_player_cache')->assertSuccessful();

        $cache = $this->cacheFor($this->players['a1']);
        $this->assertEquals(5, $cache->games);
        $this->assertEquals(3, $cache->wins);
    }

    public function test_profile_losses_exclude_washed_games(): void
    {
        $this->playSeasonThroughUpdateCache();

        $result = (new LadderService())->getLadderPlayer($this->history, 'a1');

        $this->assertEquals(5, $result['game_count']);
        $this->assertEquals(3, $result['games_won']);
        $this->assertEquals(2, $result['games_lost']);
    }

    public function test_listing_row_excludes_washed_games(): void
    {
        $this->playSeasonThroughUpdateCache();

        $rows = (new LadderService())->getPlayersFromCacheForLadderHistory($this->history);
        $row = collect($rows->items())->firstWhere('player_id', $this->players['a1']->id);

        $this->assertNotNull($row);
        $this->assertEquals(5, $row->games);
        $this->assertEquals(3, $row->wins);
    }

    public function test_webview_lost_excludes_washed_games(): void
    {
        $this->playSeasonThroughUpdateCache();

        $response = $this->get("/api/v1/ladder/{$this->ladder->abbreviation}/player/a1/webview");

        $response->assertStatus(200);
        $response->assertSee('Lost: 2');
    }

    public function test_washed_only_player_shows_zero_record(): void
    {
        (new LadderService())->updateCache($this->makeWashedGame());
        $service = new LadderService();

        $result = $service->getLadderPlayer($this->history, 'a1');
        $this->assertEquals(0, $result['game_count']);
        $this->assertEquals(0, $result['games_won']);
        $this->assertEquals(0, $result['games_lost']);

        $rows = $service->getPlayersFromCacheForLadderHistory($this->history);
        $row = collect($rows->items())->firstWhere('player_id', $this->players['a1']->id);
        $this->assertNotNull($row);
        $this->assertEquals(0, $row->games);
        $this->assertEquals(0, $row->wins);
    }

    public function test_monthly_chart_ignores_washed_games(): void
    {
        $this->makeWonGame();
        $this->makeGame($this->rows(self::LOSS, self::WIN));
        $this->makeWashedGame();

        $chart = (new ChartService())->getPlayerGamesPlayedByMonth($this->players['a1'], $this->history);

        $index = array_search(now()->toDateString(), $chart['labels']);
        if ($index === false)
            $index = (int) now()->format('j') - 1;
        $this->assertEquals(1, $chart['data_games_won'][$index]);
        $this->assertEquals(1, $chart['data_games_lost'][$index]);
    }

    public function test_faction_stats_ignore_washed_games(): void
    {
        $this->ladder->game = 'ra2';
        $this->ladder->save();
        $stats = ['sid' => 7, 'cty' => 3];
        $this->makeWonGame(['stats' => $stats]);
        $this->makeGame($this->rows(self::LOSS, self::WIN, ['stats' => $stats]));
        $this->makeWashedGame(['stats' => $stats]);

        $result = (new StatsService())->getFactionsPlayedByPlayer($this->players['a1'], $this->history);

        $this->assertEquals(1, $result[7]['won']);
        $this->assertEquals(1, $result[7]['lost']);
        $this->assertEquals(2, $result[7]['total']);
    }

    public function test_yr_faction_stats_ignore_washed_games(): void
    {
        $this->ladder->game = 'yr';
        $this->ladder->save();
        $stats = ['sid' => 7, 'cty' => 3];
        $this->makeWonGame(['stats' => $stats]);
        $this->makeGame($this->rows(self::LOSS, self::WIN, ['stats' => $stats]));
        $this->makeWashedGame(['stats' => $stats]);

        $result = (new StatsService())->getFactionsPlayedByPlayer($this->players['a1'], $this->history);

        $this->assertEquals(1, $result[3]['won']);
        $this->assertEquals(1, $result[3]['lost']);
        $this->assertEquals(2, $result[3]['total']);
    }

    public function test_map_stats_ignore_washed_games(): void
    {
        $this->makeWonGame([], ['scen' => 11]);
        $this->makeGame($this->rows(self::LOSS, self::WIN), true, null, null, ['scen' => 11]);
        $this->makeWashedGame([], true, ['scen' => 11]);
        $this->makeWashedGame([], true, ['scen' => 22]);

        $result = (new StatsService())->getMapWinLossByPlayer($this->players['a1'], $this->history);

        $this->assertEquals(1, $result[11]['won']);
        $this->assertEquals(1, $result[11]['lost']);
        $this->assertEquals(2, $result[11]['total']);
        $this->assertArrayNotHasKey(22, $result);
    }

    private function mapStats(): array
    {
        return (new StatsService())->getMapWinLossByPlayer($this->players['a1'], $this->history);
    }

    private function insertMap(string $name, string $hash, int $ladderId): int
    {
        return DB::table('maps')->insertGetId(['name' => $name, 'hash' => $hash, 'ladder_id' => $ladderId, 'image_hash' => '']);
    }

    public function test_map_stats_without_scen_are_split_by_the_assigned_map(): void
    {
        [$first, $second] = QmMap::where('ladder_id', $this->ladder->id)->orderBy('id')->get()->all();
        $first->update(['description' => 'Dry Heat']);
        $second->update(['description' => 'Bridgehead']);

        $this->makeWonGame([], ['scen' => null, 'qm_map_id' => $first->id]);
        $this->makeWonGame([], ['scen' => null, 'qm_map_id' => $first->id]);
        $this->makeGame($this->rows(self::LOSS, self::WIN), true, null, null, ['scen' => null, 'qm_map_id' => $second->id]);

        $result = $this->mapStats();

        $this->assertSame(['Bridgehead', 'Dry Heat'], array_keys($result));
        $this->assertSame([2, 0, 2], [$result['Dry Heat']['won'], $result['Dry Heat']['lost'], $result['Dry Heat']['total']]);
        $this->assertSame([0, 1, 1], [$result['Bridgehead']['won'], $result['Bridgehead']['lost'], $result['Bridgehead']['total']]);
        $this->assertSame($first->map_id, $result['Dry Heat']['map']->id);
    }

    public function test_map_stats_count_a_game_once_when_maps_share_its_hash(): void
    {
        $this->insertMap('Other ladder copy', 'abc123', $this->ladder->id + 1);
        $own = $this->insertMap('Heck Freezes Over', 'abc123', $this->ladder->id);
        $this->insertMap('Later copy', 'abc123', $this->ladder->id);
        $this->makeWonGame([], ['scen' => null, 'hash' => 'abc123']);

        $result = $this->mapStats();

        $this->assertSame(['Heck Freezes Over'], array_keys($result));
        $this->assertSame(1, $result['Heck Freezes Over']['won']);
        $this->assertSame(1, $result['Heck Freezes Over']['total']);
        $this->assertSame($own, $result['Heck Freezes Over']['map']->id);
    }

    public function test_map_stats_prefer_the_reported_name_over_the_map_file_name(): void
    {
        $this->insertMap('xmp22s8.map', 'abc123', $this->ladder->id);
        $this->makeWonGame([], ['scen' => '"Arctic Circle "', 'hash' => 'abc123']);

        $this->assertSame(['Arctic Circle'], array_keys($this->mapStats()));
    }

    public function test_map_stats_group_games_on_unknown_maps(): void
    {
        $this->makeWonGame([], ['scen' => null, 'hash' => 'missing']);

        $result = $this->mapStats();

        $this->assertSame(['Unknown map'], array_keys($result));
        $this->assertNull($result['Unknown map']['map']);
    }

    public function test_map_stats_view_shows_the_map_preview(): void
    {
        $this->insertMap('Heck Freezes Over', 'abc123', $this->ladder->id);
        $this->makeWonGame([], ['scen' => null, 'hash' => 'abc123']);

        $this->view('ladders.player._player-map-stats', ['history' => $this->history, 'playerWinLossByMaps' => $this->mapStats()])
            ->assertSee('Heck Freezes Over')
            ->assertSee('/abc123.png');
    }

    public function test_matchups_ignore_washed_games(): void
    {
        $this->makeWonGame();
        $this->makeWashedGame();

        $stats = new StatsService();
        $player = $this->players['a1'];

        $matchups = $stats->getPlayerMatchups($player, $this->history);
        $team = $stats->getTeamMatchups($player, $this->history);

        $this->assertEquals(['won' => 1, 'lost' => 0, 'total' => 1], $team['a2']);
        $this->assertEquals(['won' => 1, 'lost' => 0, 'total' => 1], $matchups['b1']);
        $this->assertEquals(['won' => 1, 'lost' => 0, 'total' => 1], $matchups['b2']);
    }

    private function seedSecondHistory(): LadderHistory
    {
        return LadderHistory::factory()->create([
            'ladder_id' => $this->ladder->id,
            'starts' => now()->subMonth()->startOfMonth(),
            'ends' => now()->subMonth()->endOfMonth(),
        ]);
    }

    /**
     * Gives player $name 3 wins, 2 losses and 1 washed game in $history.
     */
    private function playSeasonRaw(string $name, $history): void
    {
        for ($i = 0; $i < 3; $i++)
            $this->makeGame([[$name, self::WIN]], true, null, $history);
        for ($i = 0; $i < 2; $i++)
            $this->makeGame([[$name, self::LOSS]], true, null, $history);
        $this->makeGame([[$name, self::DRAW]], true, null, $history);
    }

    private function setupBackfillScenario(): array
    {
        $h2 = $this->seedSecondHistory();
        $this->playSeasonRaw('a1', $this->history);
        $this->playSeasonRaw('a2', $h2);

        $c1 = $this->seedCache($this->players['a1'], 6, 3, 77, $this->history, 40);
        $c2 = $this->seedCache($this->players['a2'], 6, 3, 77, $h2, 40);
        $clean = $this->seedCache($this->players['b2'], 4, 2, 10);
        return [$c1, $c2, $clean, $h2];
    }

    public function test_recompute_draws_fixes_inflated_caches_in_all_histories(): void
    {
        [$c1, $c2, $clean] = $this->setupBackfillScenario();
        $this->seedCache($this->players['b1'], 6, 3, 5);

        $this->artisan('player_cache:recompute_draws')->assertSuccessful();

        foreach ([$c1, $c2] as $c)
        {
            $fresh = $c->fresh();
            $this->assertEquals(5, $fresh->games);
            $this->assertEquals(3, $fresh->wins);
            $this->assertEquals(77, $fresh->points);
            $this->assertEquals(40, $fresh->fps);
        }
        $this->assertEquals(4, $clean->fresh()->games);
        $this->assertEquals(2, $clean->fresh()->wins);
    }

    public function test_recompute_draws_limited_to_given_history(): void
    {
        [$c1, $c2, , $h2] = $this->setupBackfillScenario();

        $this->artisan('player_cache:recompute_draws', ['--history' => [$this->history->id]])->assertSuccessful();

        $this->assertEquals(5, $c1->fresh()->games);
        $this->assertEquals(6, $c2->fresh()->games);
    }

    public function test_recompute_draws_dry_run_writes_nothing(): void
    {
        [$c1] = $this->setupBackfillScenario();

        $this->artisan('player_cache:recompute_draws', ['--dry-run' => true, '--history' => [$this->history->id]])
            ->expectsOutputToContain('would change 1')
            ->assertSuccessful();

        $this->assertEquals(6, $c1->fresh()->games);
    }

    public function test_recompute_draws_is_idempotent(): void
    {
        [$c1] = $this->setupBackfillScenario();

        $this->artisan('player_cache:recompute_draws', ['--history' => [$this->history->id]])
            ->expectsOutputToContain('changed 1')->assertSuccessful();

        $updatedAt = $c1->fresh()->updated_at;
        $this->travel(5)->minutes();

        $this->artisan('player_cache:recompute_draws', ['--history' => [$this->history->id]])
            ->expectsOutputToContain('changed 0')->assertSuccessful();

        $this->assertEquals($updatedAt, $c1->fresh()->updated_at);
    }

    public function test_recompute_draws_skips_spectator_and_non_best_draw_rows(): void
    {
        $observer = $this->makePlayerForLadder('watcher', $this->ladder, $this->makeUser('watcher'));
        $this->players['watcher'] = $observer;
        $this->makeGame([['watcher', ['spectator' => 1] + self::DRAW]]);
        $this->makeGame([['b1', self::DRAW]], false);

        $obsCache = $this->seedCache($observer, 9, 4);
        $b1Cache = $this->seedCache($this->players['b1'], 9, 4);

        $this->artisan('player_cache:recompute_draws')
            ->expectsOutputToContain('Checked 0')
            ->assertSuccessful();

        $this->assertEquals(9, $obsCache->fresh()->games);
        $this->assertEquals(9, $b1Cache->fresh()->games);
    }
}
