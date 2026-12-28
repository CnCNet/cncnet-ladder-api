<?php

namespace Tests\Unit\Services;

use App\Http\Services\QmMapPickerService;
use App\Models\Game;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Map;
use App\Models\MapPool;
use App\Models\MapSideString;
use App\Models\Player;
use App\Models\PlayerGameReport;
use App\Models\QmLadderRules;
use App\Models\QmMap;
use App\Models\QmMatchPlayer;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

/**
 * QmMapPickerService::pickMap() with in-memory models (no database).
 * Random picks are repeated many times and checked for properties, not exact values.
 */
class QmMapPickerServiceTest extends TestCase
{
    private const RUNS = 300;

    /** Accepts the maps at bit_idx 0 to 5. */
    private const ACCEPTS_ALL = '0,0,0,0,0,0';

    private function map(int $bitIdx, ?int $tier = null, int $weight = 1, ?string $description = null, string $allowedSides = '0,1'): QmMap
    {
        $file = new Map();
        $file->hash = "hash{$bitIdx}";

        $map = new QmMap();
        $map->id = 100 + $bitIdx;
        $map->bit_idx = $bitIdx;
        $map->map_tier = $tier;
        $map->weight = $weight;
        $map->allowed_sides = $allowedSides;
        $map->description = $description ?? "Map {$bitIdx}";
        $map->setRelation('map', $file);
        return $map;
    }

    /**
     * @param string $mapSides comma separated side per map bit_idx, -2 = vetoed
     * @param int[] $recent bit_idx of the maps of the player's last games, newest first
     */
    private function player(
        string $mapSides = self::ACCEPTS_ALL,
        int $rank = 1,
        int $points = 1000,
        int $elo = 1500,
        bool $anyMap = false,
        array $recent = []
    ): QmMatchPlayer
    {
        $settings = new UserSettings();
        $settings->match_any_map = $anyMap;

        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('getEffectiveUserRatingForLadder')->andReturn((object) ['rating' => $elo]);
        $user->setRelation('userSettings', $settings);

        $player = Mockery::mock(Player::class)->makePartial();
        $player->shouldReceive('rank')->andReturn($rank);
        $player->shouldReceive('points')->andReturn($points);
        $player->shouldReceive('playerGames')->andReturnUsing(fn() => $this->gamesQuery($recent));
        $player->setRelation('user', $user);

        $sides = new MapSideString();
        $sides->value = $mapSides;

        $qmPlayer = new QmMatchPlayer();
        $qmPlayer->setRelation('mapSides', $sides);
        $qmPlayer->setRelation('player', $player);
        return $qmPlayer;
    }

    /** Stand-in for the playerGames() query, honouring limit(). */
    private function gamesQuery(array $recent)
    {
        $limit = null;
        $query = Mockery::mock();
        $query->shouldReceive('where', 'orderBy')->andReturnSelf();
        $query->shouldReceive('limit')->andReturnUsing(function (int $n) use (&$limit, $query)
        {
            $limit = $n;
            return $query;
        });
        $query->shouldReceive('get')->andReturnUsing(function () use (&$limit, $recent)
        {
            return collect($recent)->take($limit)->map(function (int $bitIdx)
            {
                $file = new Map();
                $file->hash = "hash{$bitIdx}";
                $game = new Game();
                $game->setRelation('map', $file);
                $report = new PlayerGameReport();
                $report->setRelation('game', $game);
                return $report;
            });
        });
        return $query;
    }

    /** @param QmMap[] $maps */
    private function history(array $maps, bool $ranked = false, bool $elo = false, int $repeats = 0): LadderHistory
    {
        $rules = new QmLadderRules();
        $rules->use_ranked_map_picker = $ranked;
        $rules->use_elo_map_picker = $elo;
        $rules->reduce_map_repeats = $repeats;

        $pool = new MapPool();
        $pool->setRelation('maps', collect($maps));

        $ladder = new Ladder();
        $ladder->id = 1;
        $ladder->abbreviation = 'ra2';
        $ladder->setRelation('mapPool', $pool);
        $ladder->setRelation('qmLadderRules', $rules);

        $history = new LadderHistory();
        $history->id = 1;
        $history->setRelation('ladder', $ladder);
        return $history;
    }

    /** Asserts which maps (by bit_idx) are ever picked over many runs. */
    private function assertPicks(array $expected, LadderHistory $history, QmMatchPlayer ...$players): void
    {
        $picker = new QmMapPickerService();
        $picked = [];
        for ($i = 0; $i < self::RUNS; $i++)
        {
            $picked[$picker->pickMap($history, collect($players))->bit_idx] = true;
        }
        $this->assertEqualsCanonicalizing($expected, array_keys($picked));
    }

    public function test_only_picks_maps_every_player_accepts(): void
    {
        $history = $this->history([
            $this->map(0),
            $this->map(1),
            $this->map(2, allowedSides: '0'),
            $this->map(3),
        ]);

        // Map 1 vetoed by the second player, map 2 does not allow side 1, map 3 missing for the first player
        $this->assertPicks([0], $history, $this->player('0,0,1'), $this->player('1,-2,0,0'));
    }

    public function test_never_picks_placeholders(): void
    {
        $history = $this->history([
            $this->map(0, description: 'Map Info: read this'),
            $this->map(1, description: 'Ladder Info'),
            $this->map(2, description: 'Glacier Ladder Rules'),
            $this->map(3, description: 'Dune Patrol'),
        ]);

        $this->assertPicks([3], $history, $this->player());
    }

    public function test_returns_null_when_players_share_no_map(): void
    {
        $history = $this->history([$this->map(0), $this->map(1)]);
        $players = collect([$this->player('0,-2'), $this->player('-2,0')]);

        $this->assertNull((new QmMapPickerService())->pickMap($history, $players));
    }

    public function test_skips_maps_any_player_played_recently(): void
    {
        $history = $this->history([$this->map(0), $this->map(1), $this->map(2), $this->map(3)], repeats: 1);

        // Only the last game counts: map 3 is older
        $this->assertPicks([2, 3], $history, $this->player(recent: [0, 3]), $this->player(recent: [1]));
    }

    public function test_ignores_recent_maps_when_rule_is_off_or_covers_the_pool(): void
    {
        $maps = [$this->map(0), $this->map(1)];

        $this->assertPicks([0, 1], $this->history($maps, repeats: 0), $this->player(recent: [0]));
        $this->assertPicks([0, 1], $this->history($maps, repeats: 2), $this->player(recent: [0]));
    }

    public function test_allows_recent_maps_when_nothing_else_is_left(): void
    {
        $history = $this->history([$this->map(0), $this->map(1), $this->map(2)], repeats: 2);

        $this->assertPicks([0, 1], $history, $this->player('0,0,-2', recent: [0, 1]));
    }

    public function test_weighted_pick_skips_zero_weight_and_handles_all_zero(): void
    {
        $this->assertPicks([1, 2], $this->history([$this->map(0, weight: 0), $this->map(1, weight: 3), $this->map(2)]), $this->player());
        $this->assertPicks([0, 1], $this->history([$this->map(0, weight: 0), $this->map(1, weight: 0)]), $this->player());
    }

    public function test_ranked_pick_uses_the_worst_rank_and_lowest_points(): void
    {
        $history = $this->history([$this->map(0, 1), $this->map(1, 1), $this->map(2, 2), $this->map(3, 4)], ranked: true);
        $strong = $this->player(rank: 1, points: 1000);

        $this->assertPicks([0, 1], $history, $strong, $this->player(rank: 120, points: 1000));
        $this->assertPicks([0, 1], $history, $this->player(rank: 1, points: 100), $strong);
        $this->assertPicks([0, 1, 2, 3], $history, $strong, $strong);
    }

    public function test_ranked_pick_mid_rank_always_returns_a_map(): void
    {
        // Rank 20-49 used to index one past the end of the list
        $history = $this->history([$this->map(0, 1), $this->map(1, 2), $this->map(2, 3), $this->map(3, 4)], ranked: true);

        $this->assertPicks([0, 1, 2, 3], $history, $this->player(rank: 30));
    }

    public function test_ranked_pick_falls_back_when_wanted_tier_is_empty(): void
    {
        $history = $this->history([$this->map(0, 3), $this->map(1, 4)], ranked: true);

        $this->assertPicks([0, 1], $history, $this->player(rank: 120, points: 0));
    }

    public function test_ranked_pick_ignores_untiered_maps_unless_none_has_a_tier(): void
    {
        $this->assertPicks([2], $this->history([$this->map(0), $this->map(1, 0), $this->map(2, 2)], ranked: true), $this->player());
        $this->assertPicks([0, 1], $this->history([$this->map(0), $this->map(1, 0)], ranked: true), $this->player());
    }

    public function test_elo_pick_uses_tier_one_when_any_player_is_below_the_threshold(): void
    {
        $history = $this->history([$this->map(0, 1), $this->map(1, 2), $this->map(2, 3)], elo: true);

        $this->assertPicks([0], $history, $this->player(elo: 900), $this->player(elo: 1500));
        $this->assertPicks([0], $history, $this->player(elo: 1500), $this->player(elo: 900));
        $this->assertPicks([0, 1, 2], $history, $this->player(elo: 1500), $this->player(elo: 1500));
    }

    public function test_elo_pick_treats_the_default_rating_as_a_beginner(): void
    {
        $history = $this->history([$this->map(0, 1), $this->map(1, 2), $this->map(2, 3)], elo: true);

        $this->assertPicks([0], $history, $this->player(elo: 1200));
        $this->assertPicks([0, 1, 2], $history, $this->player(elo: 1201));
        $this->assertPicks([0, 1, 2], $history, $this->player(elo: 1200, anyMap: true));
    }

    public function test_any_map_setting_only_counts_when_every_player_has_it(): void
    {
        $maps = [$this->map(0, 1), $this->map(1, 2), $this->map(2, 3)];

        foreach ([$this->history($maps, ranked: true), $this->history($maps, elo: true)] as $history)
        {
            $weak = $this->player(rank: 120, elo: 900, anyMap: true);
            $this->assertPicks([0, 1, 2], $history, $weak, $this->player(anyMap: true));
            $this->assertPicks([0], $history, $weak, $this->player(anyMap: false));
        }
    }
}
