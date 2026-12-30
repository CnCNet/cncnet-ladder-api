<?php

namespace Tests\Feature\Api\Qm;

use App\Http\Services\PlayerService;
use App\Models\Clan;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\QmLadderRules;
use App\Models\QmQueueSession;
use App\Models\User;
use App\Models\UserSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

/**
 * Real QM requests against one test ladder. Jobs run synchronously, so a request also runs matchmaking.
 */
trait QueueSessionTestHelpers
{
    use QmPlayerHelper;
    use JwtAuthHelper;

    private Ladder $ladder;
    private LadderHistory $history;
    private Carbon $date;

    private function setUpQueueLadder(int $playerCount = 2, ?string $type = null, bool $clan = false, array $rules = []): void
    {
        $this->date = Carbon::create(2024, 4, 20, 12, 0, 0);
        Carbon::setTestNow($this->date);

        $this->ladder = $this->makeLadder($playerCount, $playerCount > 2 && !$clan, $clan);
        if ($type !== null)
        {
            $this->ladder->ladder_type = $type;
            $this->ladder->save();
        }
        QmLadderRules::where('ladder_id', $this->ladder->id)->update($rules + ['tier2_rating' => 0]);
        $this->history = $this->makeLadderHistory($this->ladder);

        if ($clan)
        {
            $this->createClanRoles();
        }
    }

    private function join(string $name, array $settings = [], ?User $user = null): Player
    {
        $user ??= $this->makeUser($name);
        if ($settings !== [])
        {
            UserSettings::where('user_id', $user->id)->update($settings);
        }
        $player = $this->makePlayerForLadder($name, $this->ladder, $user);
        $this->makePlayerHistory($player, $this->history);

        return $player;
    }

    /** Four players in two clans. */
    private function joinClans(): array
    {
        $players = [];
        foreach (['ca' => ['c1', 'c2'], 'cb' => ['c3', 'c4']] as $clanName => $names)
        {
            $clan = $this->makeClan($clanName, $this->ladder);
            $members = array_map(fn ($name) => $this->join($name), $names);
            $this->addPlayersInClan($clan, $members);
            $players = array_merge($players, $members);
        }

        return $players;
    }

    private function qm(Player $player, string $type = 'match me up', array $body = [])
    {
        return $this->jwtAuth(User::find($player->user_id))->post(
            '/api/v1/qm/' . $this->ladder->abbreviation . '/' . $player->username,
            array_merge([
                'version' => '1.83',
                'type' => $type,
                'map_bitfield' => 234325324,
                'side' => 1,
                'map_sides' => [1, 1, 1, 1],
            ], $body)
        );
    }

    private function after(int $seconds): void
    {
        Carbon::setTestNow($this->date->copy()->addSeconds($seconds));
    }

    /** Stubs the decision only: an AI match is offered to any player who is already queued. */
    private function giveAiMatchToQueuedPlayers(): void
    {
        $this->partialMock(PlayerService::class, function ($mock)
        {
            $mock->shouldReceive('checkPlayerShouldMatchAI')
                ->andReturnUsing(fn ($request, $player, $ladder, $qmPlayer) => $qmPlayer->qEntry !== null);
        });
    }

    private function sessionOf(Player $player): QmQueueSession
    {
        return QmQueueSession::where('player_id', $player->id)->orderByDesc('id')->firstOrFail();
    }

    private function entryPoints(Player $player, int $points): void
    {
        DB::table('qm_queue_entries')
            ->whereIn('qm_match_player_id', DB::table('qm_match_players')->where('player_id', $player->id)->pluck('id'))
            ->update(['points' => $points]);
    }
}
