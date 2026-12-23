<?php

namespace Tests\Feature\Services;

use App\Http\Services\TeamMapTierUnlockService;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class TeamMapTierUnlockServiceTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private Ladder $ladder;
    private LadderHistory $history;
    private LadderHistory $oldHistory;
    private TeamMapTierUnlockService $service;
    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ladder = $this->makeLadder(4, true);
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 25]);
        $this->ladder->refresh();
        $this->history = $this->makeLadderHistory($this->ladder);
        $this->oldHistory = LadderHistory::factory()->create([
            'ladder_id' => $this->ladder->id,
            'starts' => now()->subMonth()->startOfMonth(),
            'ends' => now()->subMonth()->endOfMonth(),
        ]);
        $this->service = new TeamMapTierUnlockService();
    }

    private function recordGames(Player $p, LadderHistory $h, int $n, array $report = [], array $pgr = []): void
    {
        for ($i = 0; $i < $n; $i++)
        {
            $gameId = DB::table('games')->insertGetId(['ladder_history_id' => $h->id]);
            $reportId = DB::table('game_reports')->insertGetId(array_merge([
                'game_id' => $gameId, 'player_id' => $p->id, 'valid' => 1, 'best_report' => 1,
            ], $report));
            DB::table('player_game_reports')->insert(array_merge([
                'game_id' => $gameId, 'game_report_id' => $reportId, 'player_id' => $p->id, 'spectator' => 0,
            ], $pgr));
        }
    }

    private function player(string $name, int $games = 0, array $settings = [], ?User $user = null, ?Ladder $ladder = null): Player
    {
        $user ??= $this->makeUser($name . '_' . (++$this->counter));
        if ($settings)
        {
            $user->load('userSettings');
            $user->userSettings->forceFill($settings)->save();
        }
        $p = $this->makePlayerForLadder($name, $ladder ?? $this->ladder, $user);
        if ($games > 0)
        {
            $this->recordGames($p, $this->history, $games);
        }

        return $p;
    }

    private function entry(Player $p): QmQueueEntry
    {
        $p = Player::with('user.userSettings')->find($p->id);
        $qmPlayer = new QmMatchPlayer();
        $qmPlayer->setRelation('player', $p);
        $entry = new QmQueueEntry();
        $entry->setRelation('qmPlayer', $qmPlayer);

        return $entry;
    }

    private function entries(Player ...$players): Collection
    {
        return collect($players)->map(fn ($p) => $this->entry($p));
    }

    private function qmMap(int $tier): QmMap
    {
        $m = new QmMap();
        $m->id = ++$this->counter;
        $m->map_tier = $tier;
        $m->description = "map{$this->counter}";

        return $m;
    }

    private function maps(array $tiers): Collection
    {
        return collect($tiers)->map(fn ($t) => $this->qmMap($t));
    }

    private function four(array $games = [40, 40, 40, 40], array $settings = [[], [], [], []]): array
    {
        $out = [];
        foreach ($games as $i => $g)
        {
            $out[] = $this->player("p{$i}x" . (++$this->counter), $g, $settings[$i] ?? []);
        }

        return $out;
    }

    private function tiersOf(Collection $maps): array
    {
        return $maps->map(fn ($m) => (int) $m->map_tier)->sort()->values()->all();
    }

    public function test_threshold_zero_returns_common_maps_unchanged_without_queries(): void
    {
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 0]);
        $this->ladder->refresh();
        $players = $this->four([0, 0, 0, 0], array_fill(0, 4, ['team_max_map_tier' => 1]));
        $entries = $this->entries(...$players);
        $maps = $this->maps([0, 1, 2, 3]);

        DB::enableQueryLog();
        $result = $this->service->filterAllowedMaps($this->ladder, $entries, $maps);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(4, $result);
        $this->assertSame([], $log);
    }

    public function test_lifetime_count_spans_months_and_skips_invalid_non_best_and_spectator_games(): void
    {
        $p = $this->player('counter');
        $this->recordGames($p, $this->oldHistory, 10);
        $this->recordGames($p, $this->history, 5);
        $this->recordGames($p, $this->history, 3, ['valid' => 0]);
        $this->recordGames($p, $this->history, 2, ['best_report' => 0]);
        $this->recordGames($p, $this->history, 4, [], ['spectator' => 1]);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$p->user]));

        $this->assertSame(15, $counts[$p->user_id]);
    }

    public function test_games_on_other_ladders_do_not_count(): void
    {
        $other = $this->makeLadder(4, true);
        $otherHistory = LadderHistory::factory()->create(['ladder_id' => $other->id, 'starts' => now()->startOfMonth(), 'ends' => now()->endOfMonth()]);
        $user = $this->makeUser('multi');
        $p = $this->player('multi_here', 0, [], $user);
        $o = $this->makePlayerForLadder('multi_there', $other, $user);
        $this->recordGames($o, $otherHistory, 30);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$user]));

        $this->assertSame(0, $counts[$user->id]);
    }

    public function test_losses_and_draws_count(): void
    {
        $p = $this->player('mixed');
        $this->recordGames($p, $this->history, 10);
        $this->recordGames($p, $this->history, 8, [], ['won' => 0]);
        $this->recordGames($p, $this->history, 2, [], ['draw' => 1]);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$p->user]));

        $this->assertSame(20, $counts[$p->user_id]);
    }

    public function test_games_of_the_whole_account_group_are_counted(): void
    {
        $main = $this->player('main', 20);
        $dupUser = $this->makeUser('alt');
        $dupUser->primary_user_id = $main->user_id;
        $dupUser->save();
        $alt = $this->player('alt', 6, [], $dupUser);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$dupUser->fresh(), $main->user->fresh()]));

        $this->assertSame(26, $counts[$dupUser->id]);
        $this->assertSame(26, $counts[$main->user_id]);
    }

    public function test_player_with_games_only_on_a_duplicate_account_is_unlocked(): void
    {
        $main = $this->player('main');
        // Primary accounts can also point at themselves.
        User::where('id', $main->user_id)->update(['primary_user_id' => $main->user_id]);
        $dupUser = $this->makeUser('alt');
        $dupUser->primary_user_id = $main->user_id;
        $dupUser->save();
        $alt = $this->player('alt', 25, [], $dupUser);
        $stranger = $this->player('stranger', 3);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$stranger->user]));
        $this->assertSame(3, $counts[$stranger->user_id]);

        $others = [$this->player('o1', 40), $this->player('o2', 40), $this->player('o3', 40)];
        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries($alt, ...$others), $this->maps([1, 2, 3]));

        $this->assertSame([1, 2, 3], $this->tiersOf($result));
    }

    public function test_all_nicknames_of_the_user_on_the_ladder_count(): void
    {
        $user = $this->makeUser('nick');
        $a = $this->player('nickA', 12, [], $user);
        $this->player('nickB', 14, [], $user);

        $counts = $this->service->countLifetimeGames($this->ladder, collect([$user]));

        $this->assertSame(26, $counts[$user->id]);
    }

    public function test_one_locked_player_restricts_match_to_tier_one(): void
    {
        $players = $this->four([40, 40, 40, 3]);

        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 2, 3]));

        $this->assertSame([1], $this->tiersOf($result));
    }

    public function test_lowest_preference_among_unlocked_players_wins(): void
    {
        $two = $this->four([40, 40, 40, 40], [['team_max_map_tier' => 2], [], [], []]);
        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$two), $this->maps([1, 2, 3]));
        $this->assertSame([1, 2], $this->tiersOf($result));

        $one = [
            $this->player('q0', 40, ['team_max_map_tier' => 1]),
            $this->player('q1', 40), $this->player('q2', 40), $this->player('q3', 40),
        ];
        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$one), $this->maps([1, 2, 3]));
        $this->assertSame([1], $this->tiersOf($result));
    }

    public function test_observer_is_not_part_of_the_tier_calculation(): void
    {
        $players = $this->four();
        $this->player('observer', 0, ['observer_mode' => 'observe_only']);

        // The handler passes match players only, so the observer is never in the collection.
        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 2, 3]));

        $this->assertSame([1, 2, 3], $this->tiersOf($result));
    }

    public function test_restriction_drops_tier_zero_maps_and_maps_above_max(): void
    {
        $locked = $this->four([0, 40, 40, 40]);
        $maps = $this->maps([0, 1, 1, 2, 3]);
        $this->assertSame([1, 1], $this->tiersOf($this->service->filterAllowedMaps($this->ladder, $this->entries(...$locked), $maps)));

        $two = $this->four([40, 40, 40, 40], array_fill(0, 4, ['team_max_map_tier' => 2]));
        $this->assertSame([1, 1, 2], $this->tiersOf($this->service->filterAllowedMaps($this->ladder, $this->entries(...$two), $maps)));

        $free = [
            $this->player('f0', 40), $this->player('f1', 40), $this->player('f2', 40), $this->player('f3', 40),
        ];
        $this->assertCount(5, $this->service->filterAllowedMaps($this->ladder, $this->entries(...$free), $maps));
    }

    public function test_single_tier_pool_is_fully_allowed_at_tier_one(): void
    {
        $players = $this->four([0, 0, 0, 0]);

        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 1, 1]));

        $this->assertCount(3, $result);
    }

    public function test_all_unlocked_with_match_any_map_skips_restriction(): void
    {
        $players = $this->four([30, 30, 30, 30], array_fill(0, 4, ['match_any_map' => 1]));
        $players[0]->user->userSettings->forceFill(['team_max_map_tier' => 1])->save();

        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 2, 3]));

        $this->assertCount(3, $result);
    }

    public function test_match_any_map_does_not_bypass_lock_for_new_player(): void
    {
        $players = $this->four([30, 30, 30, 10], array_fill(0, 4, ['match_any_map' => 1]));

        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 2, 3]));

        $this->assertSame([1], $this->tiersOf($result));
    }

    public function test_match_any_map_needs_every_player(): void
    {
        $players = $this->four([30, 30, 30, 30], [
            ['match_any_map' => 1], ['match_any_map' => 1], ['match_any_map' => 1],
            ['match_any_map' => 0, 'team_max_map_tier' => 2],
        ]);

        $result = $this->service->filterAllowedMaps($this->ladder, $this->entries(...$players), $this->maps([1, 2, 3]));

        $this->assertSame([1, 2], $this->tiersOf($result));
    }

    public function test_allowed_maps_use_at_most_one_query(): void
    {
        $players = $this->four([40, 40, 40, 3]);
        $entries = $this->entries(...$players);
        $maps = $this->maps([0, 1, 1, 2, 3]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->service->filterAllowedMaps($this->ladder, $entries, $maps);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(1, $count);
    }

    public function test_logs_player_games_and_match_max_tier(): void
    {
        $newbie = $this->player('newbie', 3);
        $others = [$this->player('o1', 40), $this->player('o2', 40), $this->player('o3', 40)];
        Log::spy();

        $this->service->filterAllowedMaps($this->ladder, $this->entries($newbie, ...$others), $this->maps([1, 2]));

        Log::shouldHaveReceived('debug')->withArgs(fn ($m) => str_contains($m, 'newbie') && str_contains($m, '3 games') && str_contains($m, 'max tier 1'))->once();
        Log::shouldHaveReceived('debug')->withArgs(fn ($m) => str_contains($m, 'match max tier 1'))->once();
    }
}
