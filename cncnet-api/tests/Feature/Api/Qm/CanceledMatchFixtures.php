<?php

namespace Tests\Feature\Api\Qm;

use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmCanceledMatch;
use App\Models\QmMap;
use App\Models\QmMatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

trait CanceledMatchFixtures
{
    use QmPlayerHelper;

    protected ?Ladder $cancelLadder = null;
    protected int $fixtureCounter = 0;

    protected const STATE_IDS = [
        'GameFinished' => 1,
        'Ready' => 2,
        'NotReached' => 3,
        'Reached' => 4,
        'GameSpawned' => 5,
        'GameCrashed' => 6,
        'NotReady' => 7,
    ];

    protected function seedStateTypes(): void
    {
        foreach (self::STATE_IDS as $name => $id)
        {
            DB::table('state_types')->insert(['id' => $id, 'name' => $name]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $playerAttrs qm_match_players overrides by 1-based index
     * @return array{0: QmMatch, 1: array<int, Player>}
     */
    protected function makeNoReportMatch(int $playerCount, Carbon $createdAt, array $playerAttrs = []): array
    {
        if ($this->cancelLadder === null)
        {
            $this->cancelLadder = $this->makeLadder($playerCount, $playerCount > 2 && $playerCount % 2 === 0);
            $this->makeLadderHistory($this->cancelLadder);
        }
        $ladder = $this->cancelLadder;

        $qmMatch = $this->makeQmMatch($ladder, QmMap::where('ladder_id', $ladder->id)->first());
        DB::table('qm_matches')->where('id', $qmMatch->id)->update(['created_at' => $createdAt]);
        DB::table('games')->where('id', $qmMatch->game_id)->update(['created_at' => $createdAt]);

        $players = [];
        for ($i = 1; $i <= $playerCount; $i++)
        {
            $n = ++$this->fixtureCounter;
            $user = $this->makeUser('fixtureuser' . $n);
            $player = $this->makePlayerForLadder('Player' . $n, $ladder, $user);
            $players[$i] = $player;

            DB::table('qm_match_players')->insert(array_merge([
                'waiting' => false,
                'player_id' => $player->id,
                'ladder_id' => $ladder->id,
                'map_bitfield' => 0, 'chosen_side' => 0, 'actual_side' => 0, 'tier' => 1,
                'qm_match_id' => $qmMatch->id,
                'color' => $i,
                'team' => $playerCount > 2 ? ($i <= $playerCount / 2 ? 'A' : 'B') : null,
                'created_at' => now(), 'updated_at' => now(),
            ], $playerAttrs[$i] ?? []));
        }

        return [$qmMatch->fresh(), $players];
    }

    protected function addState(Player|int $player, QmMatch $qmMatch, string $name, Carbon $at): void
    {
        DB::table('qm_match_states')->insert([
            'player_id' => $player instanceof Player ? $player->id : $player,
            'qm_match_id' => $qmMatch->id,
            'state_type_id' => self::STATE_IDS[$name],
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /** Simulates the player quitting: the qm_match_players row is deleted. */
    protected function dropMatchPlayer(Player $player, QmMatch $qmMatch): void
    {
        DB::table('qm_match_players')
            ->where('qm_match_id', $qmMatch->id)
            ->where('player_id', $player->id)
            ->delete();
    }

    protected function cancelRow(QmMatch $qmMatch, array $attrs = []): QmCanceledMatch
    {
        $row = new QmCanceledMatch();
        $row->forceFill(array_merge([
            'qm_match_id' => $qmMatch->id,
            'ladder_id' => $qmMatch->ladder_id,
            'map_name' => 'Test map',
            'player_data' => [],
            'reason' => 'failed_launch',
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));
        $row->save();

        return $row;
    }

    /**
     * Writes a roster from the given players (and observers) of a fixture match.
     *
     * @param array<int, Player> $players
     * @param array<int, Player> $observers
     */
    protected function setRoster(QmMatch $qmMatch, array $players, array $observers = []): void
    {
        $roster = [];
        $color = 0;
        foreach ($players as $player)
        {
            $roster[] = ['player_id' => $player->id, 'username' => $player->username, 'color' => ++$color, 'team' => null, 'is_observer' => false];
        }
        foreach ($observers as $player)
        {
            $roster[] = ['player_id' => $player->id, 'username' => $player->username, 'color' => 5, 'team' => 'observer', 'is_observer' => true];
        }

        $qmMatch->roster = $roster;
        $qmMatch->save();
    }
}
