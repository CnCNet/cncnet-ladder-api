<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Player;
use App\Models\QmMatch;
use App\Models\QmQueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class TeamMapTierUnlockMatchRequestTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $ladder;
    private $history;
    private $date;
    private array $players = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->date = Carbon::create(2024, 4, 20, 10, 10, 0);
        Carbon::setTestNow($this->date);

        $this->ladder = $this->makeLadder(4, true);
        $this->history = $this->makeLadderHistory($this->ladder);
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 25]);

        $tiers = [1, 1, 3, 3];
        foreach ($this->ladder->mapPool->maps()->orderBy('bit_idx')->get() as $i => $qmMap)
        {
            DB::table("qm_maps")->where("id", $qmMap->id)->update(["map_tier" => $tiers[$i]]);
        }

        for ($i = 1; $i <= 4; $i++)
        {
            $p = $this->makePlayerForLadder("test{$i}", $this->ladder, $this->makeUser("test{$i}"));
            $this->makePlayerHistory($p, $this->history);
            $this->players[] = $p;
        }
        // players 2..4 are experienced: 25 valid games each
        foreach (array_slice($this->players, 1) as $p)
        {
            $this->recordGames($p, 25);
        }
    }

    private function recordGames(Player $p, int $n): void
    {
        for ($i = 0; $i < $n; $i++)
        {
            $gameId = DB::table('games')->insertGetId(['ladder_history_id' => $this->history->id]);
            $reportId = DB::table('game_reports')->insertGetId(['game_id' => $gameId, 'player_id' => $p->id, 'valid' => 1, 'best_report' => 1]);
            DB::table('player_game_reports')->insert(['game_id' => $gameId, 'game_report_id' => $reportId, 'player_id' => $p->id, 'spectator' => 0]);
        }
    }

    private function request(Player $player, array $mapSides)
    {
        return $this->jwtAuth($player->user)->post(
            '/api/v1/qm/' . $this->ladder->abbreviation . '/' . $player->username,
            [
                'version' => '1.83',
                'type' => 'match me up',
                'map_bitfield' => 0xffffffff,
                'side' => 1,
                'map_sides' => $mapSides,
            ]
        );
    }

    private function runRounds(array $mapSides): array
    {
        foreach ($this->players as $p)
        {
            $this->request($p, $mapSides);
        }
        Carbon::setTestNow($this->date->clone()->addSeconds(8));

        return array_map(fn ($p) => $this->request($p, $mapSides)->json(), $this->players);
    }

    public function test_new_player_in_lobby_gets_tier_one_map(): void
    {
        $responses = $this->runRounds([1, 1, 1, 1]);

        foreach ($responses as $r)
        {
            $this->assertEquals('spawn', $r['type']);
        }
        $this->assertSame(1, (int) QmMatch::first()->map->map_tier);
    }

    public function test_no_match_when_all_tier_one_maps_are_vetoed_under_restriction(): void
    {
        Log::spy();

        $responses = $this->runRounds([-2, -2, 1, 1]);

        foreach ($responses as $r)
        {
            $this->assertNotEquals('spawn', $r['type'] ?? null);
        }
        $this->assertSame(0, QmMatch::count());
        $this->assertSame(4, QmQueueEntry::count());
        Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'No common maps left within the allowed map tiers'))->atLeast()->once();
    }

    public function test_new_player_is_told_about_tier_one_on_first_request_only(): void
    {
        $first = $this->request($this->players[0], [1, 1, 1, 1])->json();
        Carbon::setTestNow($this->date->clone()->addSeconds(8));
        $checkback = $this->request($this->players[0], [1, 1, 1, 1])->json();

        $this->assertStringContainsString('@test1 New to', $first['warning'] ?? '');
        $this->assertStringContainsString('(0/25 so far)', $first['warning']);
        $this->assertArrayNotHasKey('warning', $checkback);
        $this->assertSame(1, \App\Models\PlayerAlert::count());
    }

    public function test_experienced_player_gets_no_tier_alert(): void
    {
        $response = $this->request($this->players[1], [1, 1, 1, 1])->json();

        $this->assertArrayNotHasKey('warning', $response);
        $this->assertSame(0, \App\Models\PlayerAlert::count());
    }

    public function test_threshold_zero_matches_on_any_common_map(): void
    {
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 0]);

        $responses = $this->runRounds([-2, -2, 1, 1]);

        foreach ($responses as $r)
        {
            $this->assertEquals('spawn', $r['type']);
        }
        $this->assertSame(3, (int) QmMatch::first()->map->map_tier);
    }
}
