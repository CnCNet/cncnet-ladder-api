<?php

namespace Tests\Feature\Services;

use App\Http\Services\LadderService;
use App\Models\Game;
use App\Models\GameReport;
use App\Models\PlayerCache;
use App\Models\PlayerCacheUpdate;
use App\Models\QmMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

/**
 * Observed games must not count towards a player's games (and therefore losses, which are games - wins).
 */
class ObserverPlayerCacheTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private $ladder;
    private $history;
    private array $players = [];
    private $observer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ladder = $this->makeLadder(4, true);
        $this->history = $this->makeLadderHistory($this->ladder);

        foreach (['a1', 'a2', 'b1', 'b2'] as $name)
        {
            $this->players[$name] = $this->makePlayerForLadder($name, $this->ladder, $this->makeUser($name));
        }
        $this->observer = $this->makePlayerForLadder('watcher', $this->ladder, $this->makeUser('watcher'));
    }

    /**
     * Creates a 2v2 game won by team A, with one observer report.
     */
    private function makeObservedGame(bool $observerHasStats = false): GameReport
    {
        $qmMap = QmMap::where('ladder_id', $this->ladder->id)->first();
        $game = Game::find($this->makeQmMatch($this->ladder, $qmMap)->game_id);

        $reportId = DB::table('game_reports')->insertGetId([
            'game_id' => $game->id,
            'player_id' => $this->players['a1']->id,
            'best_report' => 1,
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
        $game->game_report_id = $reportId;
        $game->save();

        $rows = [
            ['a1', true, 10], ['a2', true, 10], ['b1', false, -10], ['b2', false, -10],
        ];
        foreach ($rows as [$name, $won, $points])
        {
            $this->insertPgr($game->id, $reportId, $this->players[$name]->id, ['won' => $won, 'points' => $points], true);
        }

        // Mirrors GameService's observer workaround: spectator report, 0 points, normally no stats
        $this->insertPgr($game->id, $reportId, $this->observer->id, ['spectator' => 1, 'points' => 0], $observerHasStats);

        return GameReport::find($reportId);
    }

    private function insertPgr(int $gameId, int $reportId, int $playerId, array $attrs, bool $withStats): void
    {
        $pgrId = DB::table('player_game_reports')->insertGetId(array_merge([
            'game_id' => $gameId,
            'game_report_id' => $reportId,
            'player_id' => $playerId,
            'local_id' => 0,
            'local_team_id' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        if ($withStats)
        {
            $statsId = DB::table('stats2')->insertGetId(['player_game_report_id' => $pgrId]);
            DB::table('player_game_reports')->where('id', $pgrId)->update(['stats_id' => $statsId]);
        }
    }

    private function cacheFor($player): ?PlayerCache
    {
        return PlayerCache::where('ladder_history_id', $this->history->id)->where('player_id', $player->id)->first();
    }

    public function test_update_cache_does_not_count_observed_game(): void
    {
        $report = $this->makeObservedGame();

        (new LadderService())->updateCache($report);

        $this->assertNull($this->cacheFor($this->observer), 'observer should not get a cache entry from observing');

        $winner = $this->cacheFor($this->players['a1']);
        $this->assertEquals(1, $winner->games);
        $this->assertEquals(1, $winner->wins);

        $loser = $this->cacheFor($this->players['b1']);
        $this->assertEquals(1, $loser->games);
        $this->assertEquals(0, $loser->wins);
    }

    public function test_undo_cache_leaves_observer_cache_untouched(): void
    {
        $report = $this->makeObservedGame();
        $service = new LadderService();
        $service->updateCache($report);

        // Observer has a cache from games they actually played
        PlayerCache::forceCreate([
            'ladder_history_id' => $this->history->id,
            'player_id' => $this->observer->id,
            'player_name' => $this->observer->username,
            'points' => 50, 'wins' => 3, 'games' => 5, 'percentile' => 0, 'fps' => 0,
        ]);

        $service->undoCache($report);

        $observerCache = $this->cacheFor($this->observer);
        $this->assertEquals(5, $observerCache->games);
        $this->assertEquals(3, $observerCache->wins);
        $this->assertEquals(0, $this->cacheFor($this->players['b1'])->games);
    }

    public function test_player_stats_exclude_spectator_reports_even_with_stats_row(): void
    {
        $this->makeObservedGame(observerHasStats: true);

        $this->assertEquals(0, $this->observer->totalGames($this->history));
        $this->assertEquals(0, $this->observer->totalGames());
        $this->assertEquals(0, $this->observer->wins($this->history));
        $this->assertSame([], $this->observer->lastFiveGames($this->history));

        $this->assertEquals(1, $this->players['b1']->totalGames($this->history));
    }

    public function test_mark_observers_command_marks_only_observer_caches(): void
    {
        $this->makeObservedGame();

        $observerCache = PlayerCache::forceCreate([
            'ladder_history_id' => $this->history->id,
            'player_id' => $this->observer->id,
            'player_name' => $this->observer->username,
            'points' => 0, 'wins' => 0, 'games' => 1, 'percentile' => 0, 'fps' => 0,
        ]);
        $playerCache = PlayerCache::forceCreate([
            'ladder_history_id' => $this->history->id,
            'player_id' => $this->players['a1']->id,
            'player_name' => 'a1',
            'points' => 10, 'wins' => 1, 'games' => 1, 'percentile' => 0, 'fps' => 0,
        ]);

        $this->artisan('player_cache:mark_observers', ['--history' => [$this->history->id]])->assertSuccessful();

        $this->assertTrue(PlayerCacheUpdate::where('player_cache_id', $observerCache->id)->exists());
        $this->assertFalse(PlayerCacheUpdate::where('player_cache_id', $playerCache->id)->exists());
    }
}
