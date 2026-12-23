<?php

namespace Tests\Feature\Api\Qm;

use App\Http\Services\QuickMatchService;
use App\Models\Player;
use App\Models\QmMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class QmMatchRosterTest extends TestCase
{
    use RefreshDatabase;
    use CanceledMatchFixtures;
    use JwtAuthHelper;

    private Carbon $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = Carbon::create(2024, 4, 20, 10, 10, 0);
        Carbon::setTestNow($this->date);
    }

    protected function tearDown(): void
    {
        QmMatch::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function matchMeUp(Player $player, $ladder)
    {
        return $this->jwtAuth($player->user)->post('/api/v1/qm/' . $ladder->abbreviation . '/' . $player->username, [
            'version' => '1.83',
            'type' => 'match me up',
            'map_bitfield' => 0xffffffff,
            'side' => 1,
            'map_sides' => [1, 1, 1, 1],
        ]);
    }

    /** @return array{0: \App\Models\Ladder, 1: array<int, Player>} */
    private function queuePlayers(int $count, bool $team, bool $clan = false): array
    {
        $ladder = $this->makeLadder($count, $team, $clan);
        $history = $this->makeLadderHistory($ladder);
        if ($clan)
        {
            $this->createClanRoles();
        }
        $players = [];
        for ($i = 1; $i <= $count; $i++)
        {
            $players[$i] = $this->makePlayerForLadder('rost' . $i, $ladder, $this->makeUser('rost' . $i));
            $this->makePlayerHistory($players[$i], $history);
        }
        if ($clan)
        {
            $this->addPlayersInClan($this->makeClan('ra', $ladder), array_slice($players, 0, $count / 2));
            $this->addPlayersInClan($this->makeClan('rb', $ladder), array_slice($players, $count / 2));
        }

        return [$ladder, $players];
    }

    /** Queues everyone, advances time and returns the spawn responses. */
    private function runMatchUp($ladder, array $players): array
    {
        foreach ($players as $p)
        {
            $this->matchMeUp($p, $ladder);
        }
        Carbon::setTestNow($this->date->clone()->addSeconds(8));
        $responses = [];
        foreach ($players as $p)
        {
            $responses[] = $this->matchMeUp($p, $ladder)->json();
        }

        return $responses;
    }

    public function test_roster_column_round_trips_array(): void
    {
        $ladder = $this->makeLadder(2);
        $this->makeLadderHistory($ladder);
        $map = \App\Models\QmMap::where('ladder_id', $ladder->id)->first();
        $match = $this->makeQmMatch($ladder, $map);
        $this->assertNull($match->fresh()->roster);

        $roster = [['player_id' => 1, 'username' => 'A', 'color' => 2, 'team' => 'A', 'is_observer' => false]];
        $match->roster = $roster;
        $match->save();

        $this->assertSame($roster, $match->fresh()->roster);
    }

    public function test_roster_is_hidden_from_serialisation(): void
    {
        $match = new QmMatch();
        $match->roster = [['player_id' => 1]];

        $this->assertArrayNotHasKey('roster', $match->toArray());
    }

    public function test_roster_written_when_1v1_match_is_created(): void
    {
        [$ladder, $players] = $this->queuePlayers(2, false);
        $responses = $this->runMatchUp($ladder, $players);

        $this->assertSame('spawn', $responses[0]['type']);
        $match = QmMatch::firstOrFail();
        $this->assertCount(2, $match->roster);
        foreach ($match->roster as $element)
        {
            $this->assertEqualsCanonicalizing(['player_id', 'username', 'color', 'team', 'is_observer'], array_keys($element));
        }
        $this->assertEqualsCanonicalizing(
            $match->players()->pluck('player_id')->all(),
            array_column($match->roster, 'player_id')
        );
    }

    public function test_roster_written_when_team_match_is_created(): void
    {
        [$ladder, $players] = $this->queuePlayers(4, true);
        $this->runMatchUp($ladder, $players);

        $match = QmMatch::firstOrFail();
        $this->assertCount(4, $match->roster);
        foreach ($match->roster as $element)
        {
            $this->assertContains($element['team'], ['A', 'B']);
            $this->assertFalse($element['is_observer']);
        }
    }

    public function test_roster_written_when_clan_match_is_created(): void
    {
        [$ladder, $players] = $this->queuePlayers(4, false, true);
        $this->runMatchUp($ladder, $players);

        $match = QmMatch::firstOrFail();
        $this->assertCount($match->players()->count(), $match->roster);
        $this->assertGreaterThan(0, count($match->roster));
    }

    public function test_roster_marks_observers(): void
    {
        [$match] = $this->makeNoReportMatch(3, now()->subMinutes(30), [3 => ['is_observer' => true, 'team' => 'observer']]);

        $service = app(QuickMatchService::class);
        $method = new \ReflectionMethod($service, 'snapshotRoster');
        $method->setAccessible(true);
        $method->invoke($service, $match);

        $roster = $match->fresh()->roster;
        $this->assertCount(3, $roster);
        $this->assertTrue($roster[2]['is_observer']);
        $this->assertSame('observer', $roster[2]['team']);
        $this->assertFalse($roster[0]['is_observer']);
    }

    public function test_match_creation_survives_roster_write_failure(): void
    {
        QmMatch::saving(function (QmMatch $m) {
            if ($m->isDirty('roster'))
            {
                throw new \RuntimeException('roster write failed');
            }
        });

        [$ladder, $players] = $this->queuePlayers(2, false);
        $responses = $this->runMatchUp($ladder, $players);

        $this->assertSame('spawn', $responses[0]['type']);
        $this->assertSame('spawn', $responses[1]['type']);
        $this->assertNull(QmMatch::firstOrFail()->roster);
    }
}
