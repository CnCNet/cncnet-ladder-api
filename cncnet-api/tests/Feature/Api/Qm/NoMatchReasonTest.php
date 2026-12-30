<?php

namespace Tests\Feature\Api\Qm;

use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMatch;
use App\Models\User;
use App\Models\UserSettings;
use App\Models\UserTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NoMatchReasonTest extends TestCase
{
    use RefreshDatabase;
    use QueueSessionTestHelpers;

    private const FIRST_MAPS = [1, 1, -2, -2];
    private const LAST_MAPS = [-2, -2, 1, 1];

    private function reason(Player $player): ?string
    {
        return $this->sessionOf($player)->last_no_match_reason;
    }

    private function rate(Player $player, int $rating): void
    {
        DB::table('user_ratings')->insert([
            'user_id' => $player->user_id,
            'ladder_id' => $this->ladder->id,
            'rating' => $rating,
            'deviation' => 350,
            'elo_rank' => 0,
            'alltime_rank' => 0,
            'rated_games' => 100,
            'active' => true,
        ]);
    }

    private function joinAll(array $names): array
    {
        return array_map(fn ($name) => $this->join($name), $names);
    }

    private function queueAll(array $players, array $mapSides = [1, 1, 1, 1]): void
    {
        foreach ($players as $player)
        {
            $this->qm($player, body: ['map_sides' => $mapSides]);
        }
    }

    public function test_1v1_reason_when_alone_in_the_queue(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('alone');

        $this->qm($player);

        $this->assertSame('too_few_players', $this->reason($player));
    }

    public function test_1v1_reason_when_opponent_is_in_another_league_tier(): void
    {
        $this->setUpQueueLadder(rules: ['tier2_rating' => 1300]);
        [$a, $b] = $this->joinAll(['a', 'b']);
        UserTier::createNew($a->user_id, $this->ladder->id, 1);
        UserTier::createNew($b->user_id, $this->ladder->id, 2);

        $this->queueAll([$a, $b]);

        $this->assertSame('league_tier', $this->reason($b));
    }

    public function test_1v1_reason_when_points_are_too_far_apart(): void
    {
        $this->setUpQueueLadder(rules: ['max_points_difference' => 400, 'points_per_second' => 0]);
        [$a, $b] = $this->joinAll(['a', 'b']);
        $this->qm($a);
        $this->entryPoints($a, 1000);

        $this->qm($b);

        $this->assertSame('points_gap', $this->reason($b));
    }

    public function test_1v1_reason_when_no_map_suits_both_players(): void
    {
        $this->setUpQueueLadder();
        [$a, $b] = $this->joinAll(['a', 'b']);

        $this->queueAll([$a], self::FIRST_MAPS);
        $this->queueAll([$b], self::LAST_MAPS);

        $this->assertSame('no_common_map', $this->reason($b));
    }

    public function test_clan_reason_when_only_one_clan_is_ready(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        [$a, $b] = $this->joinClans();

        $this->queueAll([$a, $b]);

        $this->assertSame('not_enough_clans', $this->reason($b));
    }

    public function test_clan_reason_when_no_map_suits_both_clans(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        [$a, $b, $c, $d] = $this->joinClans();

        $this->queueAll([$a, $b], self::FIRST_MAPS);
        $this->queueAll([$c, $d], self::LAST_MAPS);

        $this->assertSame('no_common_map', $this->reason($d));
    }

    public function test_observer_gets_no_reason(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        $admin = $this->makeUser('caster');
        $admin->group = User::Admin;
        $admin->save();
        $observer = $this->join('caster', ['observer_mode' => UserSettings::OBSERVER_MODE_OBSERVE_ONLY], $admin);
        $this->addPlayersInClan($this->makeClan('cc', $this->ladder), [$observer]);

        $this->queueAll([$observer]);

        $this->assertNull($this->reason($observer));
    }

    public function test_reason_changes_when_the_situation_changes(): void
    {
        $this->setUpQueueLadder(rules: ['max_points_difference' => 400, 'points_per_second' => 0]);
        [$a, $b] = $this->joinAll(['a', 'b']);
        $this->qm($a);
        $this->assertSame('too_few_players', $this->reason($a));
        $this->entryPoints($a, 1000);
        $this->qm($b);

        $this->after(10);
        $this->qm($a);

        $this->assertSame('points_gap', $this->reason($a));
    }

    public function test_unchanged_reason_runs_one_session_query_and_changes_no_row(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('alone');
        $this->qm($player);

        $this->after(10);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->qm($player)->assertJson(['type' => 'please wait']);
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'qm_queue_sessions'))->values();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertSame(0, DB::affectingStatement($queries[0]['query'], $queries[0]['bindings']));
    }

    public function test_2v2_reason_when_too_few_players(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO);
        $player = $this->join('alone');

        $this->qm($player);

        $this->assertSame('too_few_players', $this->reason($player));
    }

    public function test_2v2_reason_when_points_are_too_far_apart(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['max_points_difference' => 400, 'points_per_second' => 0]);
        $players = $this->joinAll(['a', 'b', 'c', 'd']);
        $this->queueAll(array_slice($players, 0, 3));
        foreach (array_slice($players, 0, 3) as $player)
        {
            $this->entryPoints($player, 5000);
        }

        $this->qm($players[3]);

        $this->assertSame('points_gap', $this->reason($players[3]));
    }

    public function test_2v2_reason_when_restricted_player_is_out_of_range(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['restricted_elo_range' => 200]);
        $restricted = $this->join('rookie', ['unrestricted_2v2' => false]);
        $others = $this->joinAll(['b', 'c', 'd']);
        $this->rate($restricted, 800);
        foreach ($others as $player)
        {
            $this->rate($player, 1400);
        }
        $this->queueAll([$restricted, ...$others]);

        $this->after(10);
        $this->queueAll([$restricted, $others[0]]);

        $this->assertSame('restricted_range', $this->reason($restricted));
        $this->assertSame('restricted_range', $this->reason($others[0]));
        $this->assertSame(0, QmMatch::count());
    }

    public function test_2v2_reason_when_every_group_fails_the_restricted_range(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['restricted_elo_range' => 200]);
        $restricted = $this->join('rookie', ['unrestricted_2v2' => false]);
        [$close, $far, $current] = $this->joinAll(['close', 'far', 'current']);
        $this->rate($restricted, 1000);
        $this->rate($close, 1150);
        // within reach of the unrestricted players, but not of the restricted one
        $this->rate($far, 1300);
        $this->rate($current, 1150);

        $this->queueAll([$restricted, $close, $far, $current]);

        $this->assertSame('restricted_range', $this->reason($current));
        $this->assertSame(0, QmMatch::count());
    }

    public function test_2v2_reason_when_no_common_map(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO);
        [$a, $b, $c, $d] = $this->joinAll(['a', 'b', 'c', 'd']);

        $this->queueAll([$a, $b], self::FIRST_MAPS);
        $this->queueAll([$c, $d], self::LAST_MAPS);

        $this->assertSame('no_common_map', $this->reason($d));
    }

    public function test_2v2_reason_when_only_locked_map_tiers_are_left(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['team_map_unlock_games' => 25]);
        foreach ($this->ladder->mapPool->maps()->orderBy('bit_idx')->get() as $i => $qmMap)
        {
            DB::table('qm_maps')->where('id', $qmMap->id)->update(['map_tier' => [1, 1, 3, 3][$i]]);
        }
        $players = $this->joinAll(['a', 'b', 'c', 'd']);

        $this->queueAll($players, self::LAST_MAPS);

        $this->assertSame('map_tier_limit', $this->reason($players[3]));
    }
}
