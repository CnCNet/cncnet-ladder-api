<?php

namespace App\Http\Controllers\Api\V2\Qm;

use App\DataTransferObjects\PlayerActivationResult;
use App\Helpers\AIHelper;
use App\Helpers\GameHelper;
use App\Helpers\LeagueHelper;
use App\Http\Services\PlayerService;
use App\Http\Services\QmCanceledMatchService;
use App\Http\Services\QmQueueSessionService;
use App\Http\Services\QuickMatchService;
use App\Http\Services\QuickMatchSpawnService;
use App\Http\Services\TeamMapTierUnlockService;
use App\Jobs\Qm\FindOpponentJob;
use App\Models\Game;
use App\Models\IpAddress;
use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmCanceledMatch;
use App\Models\QmConnectionStats;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmMatchState;
use App\Models\QmUserId;
use App\Models\StateType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MatchUpController
{
    private $playerService;
    private $quickMatchService;
    private QmCanceledMatchService $qmCanceledMatchService;

    public function __construct(
        PlayerService $playerService,
        QuickMatchService $quickMatchService,
        QmCanceledMatchService $qmCanceledMatchService
    )
    {
        $this->qmCanceledMatchService = $qmCanceledMatchService;
        $this->playerService = $playerService;
        $this->quickMatchService = $quickMatchService;
    }

    public function __invoke(Request $request, Ladder $ladder, string $playerName)
    {
        // check that the player is registered in the ladder
        $player = $this->playerService->findPlayerByUsername($playerName, $ladder);
        if (!isset($player))
        {
            return $this->quickMatchService->onFatalError(
                $playerName . ' is not registered in ' . $ladder->abbreviation
            );
        }

        // check that the player is related to the authenticated user
        $user = $request->user();
        if ($user->id !== $player->user->id)
        {
            return $this->quickMatchService->onFatalError(
                'Failed'
            );
        }

        // failsafe, is user allowed to match on 2v2 ladder
        if ($ladder->isRanked2v2LockedFor($user))
        {
            if ($request->type === 'match me up')
            {
                app(QmQueueSessionService::class)->recordRefused($player, $ladder);
            }

            return $this->quickMatchService->onFatalError(
                "Ranked 2v2 isn't unlocked for " . $playerName . " yet. We recommend practicing in unranked 2v2 first. Once you've improved, ask an admin to review your access on Discord."
            );
        }

        if ($request->hwid)
        {
            QmUserId::createNew($user->id, $request->hwid);
        }

        // @TODO: Add into admin settings for latest hash to check for
        // $exeHash = $request->exe_hash;
        // if ($exeHash != null && strlen($exeHash) > 1)
        // {
        //     $exeHashToCheck = "e3787d6780ef512758fb8da2d825626945b3243d";
        //     Log::info("Exe hash of $user->name : $exeHash");

        //     if ($ladder->game == "yr" && $exeHash != $exeHashToCheck)
        //     {
        //         Log::info("Exe hash mismatch detected, notification sent to $user->name : $exeHash : Should be: $exeHashToCheck");
        //         return $this->quickMatchService->onFatalError(
        //             'Please update to the latest version of CnCNet. If already updated, launch the Ranked Match client from the main CnCNet client.'
        //         );
        //     }
        // }

        # Check player has an active nick to play with, activate it if the user is below the active nickname limit
        $activation = $this->playerService->setActiveUsername($player, $ladder);
        if ($activation->status === PlayerActivationResult::LIMIT_REACHED)
        {
            return $this->quickMatchService->onFatalError(
                $playerName . ' is not an active nickname this month. Active nickname(s) on '
                    . $ladder->abbreviation . ': ' . implode(', ', $activation->activeUsernames)
                    . '. The maximum number of active nicknames is ' . $activation->limit . '.'
            );
        }

        $this->playerService->createPlayerRatingIfNull($player);

        $qmPlayer = QmMatchPlayer::where("player_id", $player->id)
            ->where("waiting", true)
            ->first();

        switch ($request->type)
        {
            case "quit":
                return $this->onQuit($qmPlayer);

            case "update":
                return $this->onUpdate($player, $request);

            case "match me up":
                return $this->onMatchMeUp($request, $ladder, $player, $qmPlayer);

            default:
                return response()->json([
                    "type" => "error",
                    "description" => "unknown type: " . $request->type
                ]);
        }
    }

    /**
     * The player is leaving the queue.
     * Clear up the database and remove the player from the queue.
     * @param QmMatchPlayer $qmPlayer
     * @return JsonResponse
     */
    private function onQuit(?QmMatchPlayer $qmPlayer)
    {
        if (isset($qmPlayer))
        {

            if (isset($qmPlayer->qm_match_id))
            {
                $qmPlayer->qmMatch->save();
            }

            app(QmQueueSessionService::class)->endByQuit($qmPlayer);

            if (isset($qmPlayer->qEntry))
            {
                $qmPlayer->qEntry->delete();
            }

            $qmPlayer->delete();
        }

        return response()->json([
            "type" => "quit"
        ]);
    }


    /**
     * Update the status of the match related to the given player
     * @param Player $player
     * @param $request
     * @return JsonResponse
     */
    private function onUpdate(Player $player, $request)
    {
        $status = $request->status;
        $seed = $request->seed;
        $peers = $request->peers;

        if ($seed)
        {
            $qmMatch = QmMatch::where('seed', '=', $seed)
                ->join('qm_match_players', 'qm_match_id', '=', 'qm_matches.id')
                ->where('qm_match_players.player_id', '=', $player->id)
                ->select('qm_matches.*')
                ->first();

            if (isset($qmMatch))
            {
                if ($status === 'touch')
                {
                    $qmMatch->touch();
                }
                else
                {

                    $qmState = new QmMatchState();
                    $qmState->player_id = $player->id;
                    $qmState->qm_match_id = $qmMatch->id;
                    $qmState->state_type_id = StateType::findByName($status)->id;
                    $qmState->save();

                    //match not ready
                    if ($qmState->state_type_id === 7)
                    {
                        $this->qmCanceledMatchService->recordPlayerCancel($qmMatch, $player);
                    }

                    if (isset($peers))
                    {
                        foreach ($peers as $peer)
                        {
                            $con = new QmConnectionStats();
                            $con->qm_match_id = $qmMatch->id;
                            $con->player_id = $player->id;
                            $con->peer_id = $peer['id'];
                            $con->ip_address_id = IpAddress::getID($peer['address']);
                            $con->port = $peer['port'];
                            $con->rtt = $peer['rtt'];
                            $con->save();
                        }
                    }
                }

                $qmMatch->save();

                return response()->json(
                    [
                        "message"  => "update qm match: " . $status
                    ]
                );
            }
        }

        return response()->json([
            "type" => "update"
        ]);
    }

    /**
     * Match the player with the AI, if they are due for it.
     *
     * @return JsonResponse|null null when they are not due or accept no map: they keep looking for a human opponent
     */
    private function tryAiMatch(Request $request, Ladder $ladder, Player $player, QmMatchPlayer $qmPlayer): ?JsonResponse
    {
        if (!$this->playerService->checkPlayerShouldMatchAI($request, $player, $ladder, $qmPlayer))
        {
            return null;
        }

        $qmMap = $this->quickMatchService->mapPicker->pickMap($ladder->currentHistory(), collect([$qmPlayer]), againstAi: true);
        if ($qmMap === null)
        {
            return null;
        }

        // Delete player from queue if they were in one.
        $entryId = $qmPlayer->qEntry?->id;
        if (isset($qmPlayer->qEntry))
        {
            $qmPlayer->qEntry->delete();
        }

        $qmMatch = $this->quickMatchService->createQmAIMatch($qmPlayer, LeagueHelper::CONTENDERS_LEAGUE, $qmMap, Game::GAME_TYPE_1VS1_AI);

        if ($entryId !== null)
        {
            app(QmQueueSessionService::class)->markAiMatch($entryId, $qmMatch);
        }

        $spawnStruct = QuickMatchSpawnService::createSpawnStruct($qmMatch, $qmPlayer, $ladder, $ladder->qmLadderRules);
        $spawnStruct = QuickMatchSpawnService::addQuickMatchAISpawnIni($spawnStruct, $ladder, AIHelper::BRUTAL_AI);

        return response()->json($spawnStruct);
    }

    /**
     * This matchup system is restful, a player will have to check in to see if there is a matchup waitin.
     * If there is already a matchup then all these top level ifs will fall through and the game info will be sent.
     * Else we'll try to set up a match.
     *
     * @param Request $request
     * @param Ladder $ladder
     * @param Player $player
     * @param ?QmMatchPlayer $qmPlayer
     */
    private function onMatchMeUp(Request $request, Ladder $ladder, Player $player, ?QmMatchPlayer $qmPlayer)
    {
        $startTime = microtime(true);

        // Log::debug('Username : ' . $player->username . ' on ladder ' . $ladder->name);
        // Log::debug('Match Me Up Request Body : ' . json_encode($request->all()));

        // If we're new to the queue, create required QmMatchPlayer model
        if (!isset($qmPlayer))
        {
            try
            {
                $qmPlayer = $this->quickMatchService->createQMPlayer($request, $player, $ladder->current_history);
            }
            catch (\RuntimeException $ex)
            {
                $duration = round(microtime(true) - $startTime, 1);
                Log::error('Failed to create QM Player: ' . $ex->getMessage() . " | onMatchMeUp exit: exception | duration: {$duration} seconds", [
                    'player_id' => $player->id,
                    'username' => $player->username,
                    'ladder' => $ladder->abbreviation
                ]);
                return $this->quickMatchService->onFatalError($ex->getMessage());
            }

            $validSides = $this->quickMatchService->checkPlayerSidesAreValid($qmPlayer, $request->side, $ladder->qmLadderRules);
            $qmPlayer->save();

            if (!$validSides)
            {
                $duration = round(microtime(true) - $startTime, 1);
                Log::info("onMatchMeUp exit: invalid side | duration: {$duration} seconds", [
                    'player_id' => $player->id,
                    'username' => $player->username,
                    'ladder' => $ladder->abbreviation,
                    'side' => $request->side
                ]);
                return $this->quickMatchService->onFatalError(
                    'Side (' . $request->side . ') is not allowed'
                );
            }

            // New queue session: tell team ladder players about the map tier lock (picked up by checkForAlerts below)
            app(TeamMapTierUnlockService::class)->notifyOnQueueStart($ladder, $player, (bool) $qmPlayer->is_observer);
        }

        // Important check, sent from qm client
        if ($request->ai_dat)
        {
            $qmPlayer->ai_dat = $request->ai_dat;
            $qmPlayer->save();
            $duration = round(microtime(true) - $startTime, 1);
            Log::info("onMatchMeUp exit: ai_dat error | duration: {$duration} seconds", [
                'player_id' => $player->id,
                'username' => $player->username,
                'ladder' => $ladder->abbreviation,
                'ai_dat' => $request->ai_dat
            ]);
            return $this->quickMatchService->onFatalError(
                'Error, please contact us on the CnCNet Discord'
            );
        }

        $alert = $this->quickMatchService->checkForAlerts($ladder, $player);

        $aiMatch = $this->tryAiMatch($request, $ladder, $player, $qmPlayer);
        if ($aiMatch !== null)
        {
            $duration = round(microtime(true) - $startTime, 1);
            Log::info("onMatchMeUp exit: ai match | duration: {$duration} seconds", [
                'player_id' => $player->id,
                'username' => $player->username,
                'ladder' => $ladder->abbreviation
            ]);
            return $aiMatch;
        }


        if (isset($qmPlayer->qEntry))
        {
            $gameType = $qmPlayer->qEntry->game_type;
        }
        else
        {
            $gameType = Game::GAME_TYPE_1VS1;
            if ($ladder->clans_allowed || $ladder->qmLadderRules->player_count == 4)
            {
                $gameType = Game::GAME_TYPE_2VS2;
            }
        }

        // If no match has been found already, then queue up to match an opponent
        if (!isset($qmPlayer->qm_match_id))
        {
            // No queue entry yet means the player is joining the queue now, not polling.
            if (!isset($qmPlayer->qEntry))
            {
                $restrictedAlert = $this->quickMatchService->restrictedRangeAlert($ladder, $player, $qmPlayer);
                if ($restrictedAlert !== null)
                {
                    $alert = ($alert ?? '') . $restrictedAlert;
                }
            }

            $qmQueueEntry = $this->quickMatchService->createOrUpdateQueueEntry($player, $qmPlayer, $ladder->current_history, $gameType);

            // Push a job to find an opponent
            Log::debug("Queued FindOpponent job for {$qmQueueEntry->id}, name={$player?->username}, ladder={$ladder->abbreviation}");

            dispatch(new FindOpponentJob($qmQueueEntry?->id, $gameType));

            $qmPlayer->touch();

            $duration = round(microtime(true) - $startTime, 1);
            Log::info("onMatchMeUp exit: queued opponent | duration: {$duration} seconds", [
                'player_id' => $player->id,
                'username' => $player->username,
                'ladder' => $ladder->abbreviation,
                'client_version' => $qmPlayer->client_version
            ]);
            return $this->quickMatchService->onCheckback($alert);
        }

        // If we're past this point, a match has been found
        $qmMatch = QmMatch::find($qmPlayer->qm_match_id);

        // Creates the initial spawn.ini to send to client
        $spawnStruct = QuickMatchSpawnService::createSpawnStruct($qmMatch, $qmPlayer, $ladder, $ladder->qmLadderRules);

        // BUGFIX: Separate ready-check from spawn config to properly handle observers
        //
        // Step 1: Check if enough ACTUAL players (non-observers) are ready
        // Observers should NOT count toward the required player count
        $otherActualPlayers = $qmMatch->players()
            ->where('id', '<>', $qmPlayer->id)
            ->where(function($query) {
                $query->where('is_observer', '!=', 1)
                      ->orWhereNull('is_observer');
            })
            ->orderBy('color', 'ASC')
            ->get();

        Log::debug('MatchUpController ** count otherActualPlayers : ' . $otherActualPlayers->count());
        Log::debug('MatchUpController ** required player_count : ' . $ladder->qmLadderRules->player_count);

        // Validate we have enough ACTUAL players ready (excluding observers)
        if ($otherActualPlayers->count() < $ladder->qmLadderRules->player_count - 1)
        {
            $qmPlayer->waiting = false;
            $qmPlayer->save();
            Log::info("MatchUpController ** Player Check: Not enough actual players ready", [
                'actual_players_count' => $otherActualPlayers->count() + 1, // +1 for current player
                'required_count' => $ladder->qmLadderRules->player_count,
                'qm_player_id' => $qmPlayer->id,
                'qm_match_id' => $qmMatch->id
            ]);
            $duration = round(microtime(true) - $startTime, 1);
            Log::info("onMatchMeUp exit: not enough players | duration: {$duration} seconds", [
                'player_id' => $player->id,
                'username' => $player->username,
                'ladder' => $ladder->abbreviation
            ]);
            return $this->quickMatchService->onCheckback($alert);
        }

        // Step 2: Get ALL players (including observers) for spawn configuration
        // If observers are ready and polling, they should be included in the game
        $otherQmMatchPlayers = $qmMatch->players()
            ->where('id', '<>', $qmPlayer->id)
            ->orderBy('color', 'ASC')
            ->get();

        Log::debug('MatchUpController ** count otherQmMatchPlayers (including observers): ' . $otherQmMatchPlayers->count());

        if ($gameType == Game::GAME_TYPE_2VS2_AI)
        {
            // Prepend quick-coop AI ini file
            $spawnStruct = QuickMatchSpawnService::addQuickMatchCoopAISpawnIni($spawnStruct, AIHelper::BRUTAL_AI);
        }

        // if its a 2v2 match but not clan
        if (!$ladder->clans_allowed && $ladder->qmLadderRules->player_count > 2)
        {
            $spawnStruct = QuickMatchSpawnService::appendOthersToSpawnIni($spawnStruct, $qmPlayer, $otherQmMatchPlayers);

            if ($ladder->game == GameHelper::$GAME_RA)
            {
                Log::info("RA1 alliances");
                $spawnStruct = QuickMatchSpawnService::appendRA1AlliancesToSpawnIni($spawnStruct, $qmPlayer, $otherQmMatchPlayers);
            }
            else
            {
                $spawnStruct = QuickMatchSpawnService::appendAlliancesToSpawnIni($spawnStruct, $qmPlayer, $otherQmMatchPlayers);
            }
        }
        else
        {
            // Write the spawn.ini "Others" sections
            $spawnStruct = QuickMatchSpawnService::appendOthersAndTeamAlliancesToSpawnIni($spawnStruct, $qmPlayer, $otherQmMatchPlayers);
        }

        // Write the observers
        $spawnStruct = QuickMatchSpawnService::appendObservers($spawnStruct, $qmPlayer, $otherQmMatchPlayers);

        $qmPlayer->waiting = false;
        $qmPlayer->save();

        $duration = round(microtime(true) - $startTime, 1);
        Log::info("onMatchMeUp exit: match found | duration: {$duration} seconds", [
            'player_id' => $player->id,
            'username' => $player->username,
            'ladder' => $ladder->abbreviation
        ]);
        return response()->json($spawnStruct);
    }
}
