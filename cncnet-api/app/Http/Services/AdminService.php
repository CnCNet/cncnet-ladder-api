<?php

namespace App\Http\Services;

use App\Models\LadderHistory;
use App\Services\MatchReports\MatchReportService;
use Illuminate\Support\Facades\DB;
use App\Models\QmLadderRules;

class AdminService
{
    // Name doesn't seem quite right, but for now 'twill do
    private $ladderService;

    /**
     * QM rule columns the ladder setup forms may write directly.
     * use_elo_map_picker, team_map_unlock_games and allowed_sides are handled separately;
     * use_ranked_map_picker is deprecated and never written.
     */
    private const QM_RULE_FIELDS = [
        'player_count', 'map_vetoes', 'max_difference', 'rating_per_second',
        'max_points_difference', 'points_per_second', 'show_map_preview', 'replays',
        'wol_k', 'upset_k', 'upset_k_loser_multiplier', 'fixed_points', 'no_negative_points',
        'bail_time', 'bail_fps', 'tier2_rating', 'all_sides', 'reduce_map_repeats',
        'point_filter_rank_threshold', 'ladder_rules_message', 'ladder_discord',
        'match_ai_after_seconds', 'max_active_players', 'restricted_elo_range', 'restricted_assumed_elo',
    ];

    public function __construct()
    {
        $this->ladderService = new LadderService();
    }

    public function saveQMLadderRulesRequest($request, $ladderId)
    {
        if ($request->id == "new")
        {
            // A double submit or a stale tab must not create a second set of rules.
            if (QmLadderRules::where('ladder_id', '=', $ladderId)->exists())
            {
                $request->session()->flash('error', 'Quick Match rules already exist for this ladder');
                return redirect()->back();
            }

            $ladderRule = QmLadderRules::newDefault($ladderId);
            $ladderRule->save();
            $request->session()->flash('success', 'Default Quick Match rules added');
            return redirect()->back();
        }

        // Only the rules of the ladder in the URL; another ladder's id is treated as not found.
        $ladderRule = QmLadderRules::where('id', '=', $request->id)
            ->where('ladder_id', '=', $ladderId)
            ->first();

        if ($ladderRule == null)
        {
            $request->session()->flash('error', 'Error no ladder rules found');
            return redirect()->back();
        }

        if ($request->has('submit') && $request->submit == "delete")
        {
            $ladderRule->delete();
            $request->session()->flash('success', 'Quick Match Rules have been deleted');
            return redirect()->back();
        }

        // Checked before any field is written, so a bad value saves nothing.
        $request->validate([
            'restricted_elo_range' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
            'restricted_assumed_elo' => ['sometimes', 'required', 'integer', 'min:0', 'max:10000'],
        ]);

        // Partial update: only fields present in the request are written, so each
        // ladder setup tab can save its own subset without wiping the others.
        foreach (self::QM_RULE_FIELDS as $field)
        {
            if ($request->has($field))
            {
                $ladderRule->{$field} = $request->input($field);
            }
        }

        // Forms that include this checkbox send a hidden "0" before it.
        if ($request->has('use_elo_map_picker'))
        {
            $ladderRule->use_elo_map_picker = $request->boolean('use_elo_map_picker');
        }

        // Stored separately: an empty field would become NULL, which the NOT NULL column rejects.
        if ($request->has('team_map_unlock_games'))
        {
            $ladderRule->team_map_unlock_games = max(0, (int) $request->input('team_map_unlock_games'));
        }

        // Unchecked checkboxes are not submitted, so the marker says the list was on the form.
        if ($request->has('allowed_sides_present'))
        {
            $ladderRule->allowed_sides = implode(',', (array) $request->input('allowed_sides', []));
        }

        // use_ranked_map_picker is deprecated and intentionally not touched here.

        $ladderRule->save();

        $request->session()->flash('success', 'Changes Saved');
        return redirect()->back();
    }

    public function doWashGame($gameId, $userName)
    {
        $game = \App\Models\Game::find($gameId);
        if ($game === null) return "Game not found";

        $gameReport = $game->report()->first();
        if ($gameReport === null) return "Game Report not found";

        $gameReport->best_report = false;

        $wash = new \App\Models\GameReport();
        $wash->game_id = $gameReport->game_id;
        $wash->player_id = $gameReport->player_id;
        $wash->best_report = true;
        $wash->manual_report = true;
        $wash->duration = $gameReport->duration;
        $wash->valid = true;
        $wash->finished = false;
        $wash->fps = $gameReport->fps;
        $wash->oos = false;
        $wash->save();

        $game->game_report_id = $wash->id;
        $game->save();
        $gameReport->save();
        $this->ladderService->undoCache($gameReport);

        //log the user who washed the game
        $gameAudit = new \App\Models\GameAudit;
        $gameAudit->game_id = $game->id;
        $gameAudit->username = $userName;
        $gameAudit->ladder_history_id = $game->ladderHistory->id;
        $gameAudit->save();

        // A failure here must not stop the wash.
        try
        {
            if ($gameReport->playerGameReports()->exists())
            {
                app(MatchReportService::class)->recordWash($game);
            }
        }
        catch (\Throwable $e)
        {
            \Log::error('Could not queue the wash note for a match report', ['game_id' => $game->id, 'exception' => get_class($e)]);
        }
    }

    /**
     * Reprocess points for a specific game
     * Creates a new manual game report to preserve original data and maintain audit trail
     *
     * @param int $gameId - The game ID to reprocess
     * @param string $userName - Admin username performing the action
     * @param string|null $winningTeam - Optional team override (e.g., "A", "B"). If provided, manually sets won flags for that team.
     * @param \App\Models\User|null $authUser - The authenticated user performing the action (for activity log)
     */
    public function reprocessGamePoints($gameId, $userName, $winningTeam = null, $authUser = null)
    {
        \Log::info("=== REPROCESS GAME POINTS START ===", [
            'game_id' => $gameId,
            'admin' => $userName,
            'winning_team_override' => $winningTeam
        ]);

        return DB::transaction(function () use ($gameId, $userName, $winningTeam, $authUser) {
            $game = \App\Models\Game::find($gameId);
            if ($game === null) return "Game not found";

            $currentGameReport = $game->report()->first();
            if ($currentGameReport === null) return "Game Report not found";

            $history = $game->ladderHistory;
            if ($history === null) return "Ladder History not found";

            // Clone all player game reports from current report
            $currentPlayerGameReports = $currentGameReport->playerGameReports()->get();
            if ($currentPlayerGameReports->isEmpty()) {
                return "No player reports found";
            }

            // Capture before state for audit trail
            $beforeState = [];
            foreach ($currentPlayerGameReports as $pgr) {
                $beforeState[] = [
                    'player_id' => $pgr->player_id,
                    'player_username' => $pgr->player->username ?? 'Unknown',
                    'team' => $pgr->team,
                    'won' => $pgr->won,
                    'defeated' => $pgr->defeated,
                    'draw' => $pgr->draw,
                    'disconnected' => $pgr->disconnected,
                    'points' => $pgr->points,
                ];
            }

            // Undo existing points from cache using current report
            $this->ladderService->undoCache($currentGameReport);

            // Mark ALL reports for this game as no longer the best (handles data integrity issues)
            \App\Models\GameReport::where('game_id', $game->id)
                ->update(['best_report' => false]);

            // Create new manual game report (preserves original data)
            $newGameReport = new \App\Models\GameReport();
            $newGameReport->game_id = $currentGameReport->game_id;
            $newGameReport->player_id = $currentGameReport->player_id;
            $newGameReport->best_report = true;
            $newGameReport->manual_report = true; // Mark as admin-generated
            $newGameReport->duration = $currentGameReport->duration;
            $newGameReport->valid = $currentGameReport->valid;
            $newGameReport->finished = $currentGameReport->finished;
            $newGameReport->fps = $currentGameReport->fps;
            $newGameReport->oos = $currentGameReport->oos;
            $newGameReport->pings_sent = $currentGameReport->pings_sent;
            $newGameReport->pings_received = $currentGameReport->pings_received;
            $newGameReport->clan_id = $currentGameReport->clan_id;
            $newGameReport->save();

            // Detect if this is a 1v1 player override (format: "player_123") or team override (format: "A", "B", etc)
            $is1v1PlayerOverride = false;
            $winningPlayerId = null;
            if ($winningTeam !== null && $winningTeam !== '' && str_starts_with($winningTeam, 'player_'))
            {
                $is1v1PlayerOverride = true;
                $winningPlayerId = (int) str_replace('player_', '', $winningTeam);
            }

            foreach ($currentPlayerGameReports as $oldPgr)
            {
                $newPgr = new \App\Models\PlayerGameReport();
                $newPgr->game_report_id = $newGameReport->id;
                $newPgr->game_id = $oldPgr->game_id;
                $newPgr->player_id = $oldPgr->player_id;
                $newPgr->local_id = $oldPgr->local_id;
                $newPgr->local_team_id = $oldPgr->local_team_id;
                $newPgr->points = 0; // Will be recalculated
                $newPgr->stats_id = $oldPgr->stats_id;
                $newPgr->team = $oldPgr->team;
                $newPgr->spawn = $oldPgr->spawn;
                $newPgr->clan_id = $oldPgr->clan_id;
                $newPgr->spectator = $oldPgr->spectator;

                // If admin selected winner, apply override
                $hasWinnerOverride = ($is1v1PlayerOverride || ($winningTeam !== null && $winningTeam !== ''));
                if ($hasWinnerOverride && !$oldPgr->spectator)
                {
                    $isWinner = false;

                    // For 1v1: match by player_id
                    if ($is1v1PlayerOverride)
                    {
                        $isWinner = ($oldPgr->player_id == $winningPlayerId);
                    }
                    // For 2v2/clan: match by team
                    else
                    {
                        $isWinner = ($oldPgr->team === $winningTeam);
                    }

                    if ($isWinner)
                    {
                        $newPgr->won = true;
                        $newPgr->defeated = false;
                        $newPgr->draw = false;
                        $newPgr->disconnected = false;
                        $newPgr->no_completion = false;
                        $newPgr->quit = false;
                    }
                    else
                    {
                        $newPgr->won = false;
                        $newPgr->defeated = true;
                        $newPgr->draw = false;
                        $newPgr->disconnected = false;
                        $newPgr->no_completion = false;
                        $newPgr->quit = false;
                    }
                }
                else
                {
                    // Keep original outcome
                    $newPgr->won = $oldPgr->won;
                    $newPgr->defeated = $oldPgr->defeated;
                    $newPgr->draw = $oldPgr->draw;
                    $newPgr->disconnected = $oldPgr->disconnected;
                    $newPgr->no_completion = $oldPgr->no_completion;
                    $newPgr->quit = $oldPgr->quit;
                }

                $newPgr->save();
            }

            // Update game to point to new report
            $game->game_report_id = $newGameReport->id;
            $game->save();

            // Determine ladder type and call appropriate award method
            $apiLadderController = new \App\Http\Controllers\ApiLadderController();

            if ($history->ladder->ladder_type == \App\Models\Ladder::CLAN_MATCH)
            {
                $status = $apiLadderController->awardClanPoints($newGameReport, $history);
            }
            else if ($history->ladder->ladder_type == \App\Models\Ladder::TWO_VS_TWO)
            {
                $status = $apiLadderController->awardTeamPoints($newGameReport, $history);
            }
            else // 1vs1
            {
                $status = $apiLadderController->awardPlayerPoints($newGameReport, $history);
            }

            // Update cache with new points
            $this->ladderService->updateCache($newGameReport);

            // Capture after state for audit trail
            $newPlayerGameReports = $newGameReport->playerGameReports()->get();
            $afterState = [];
            foreach ($newPlayerGameReports as $pgr) {
                $afterState[] = [
                    'player_id' => $pgr->player_id,
                    'player_username' => $pgr->player->username ?? 'Unknown',
                    'team' => $pgr->team,
                    'won' => $pgr->won,
                    'defeated' => $pgr->defeated,
                    'draw' => $pgr->draw,
                    'disconnected' => $pgr->disconnected,
                    'points' => $pgr->points,
                ];
            }

            // Build changes summary for quick reference
            $changes = [];
            foreach ($beforeState as $index => $before) {
                $after = $afterState[$index] ?? null;
                if ($after && ($before['won'] != $after['won'] || $before['points'] != $after['points'])) {
                    $changes[] = $before['player_username'] . ': '
                        . ($before['won'] ? 'W' : ($before['defeated'] ? 'L' : 'D'))
                        . ' (' . $before['points'] . 'pts) → '
                        . ($after['won'] ? 'W' : ($after['defeated'] ? 'L' : 'D'))
                        . ' (' . $after['points'] . 'pts)';
                }
            }

            // Log the reprocess action
            $logMessage = 'Game points reprocessed';
            if ($is1v1PlayerOverride)
            {
                $winningPlayer = \App\Models\Player::find($winningPlayerId);
                $logMessage .= " with winner override: " . ($winningPlayer ? $winningPlayer->username : "Player #$winningPlayerId");
            }
            else if ($winningTeam)
            {
                $logMessage .= " with team override: Team $winningTeam";
            }

            // Use passed auth user or fall back to auth() helper
            $authUser = $authUser ?? auth()->user();
            if ($authUser) {
                activity()
                    ->performedOn($game)
                    ->causedBy($authUser)
                    ->withProperties([
                        'status' => $status,
                        'admin' => $userName,
                        'winning_team_override' => $winningTeam,
                        'winning_player_id' => $winningPlayerId,
                        'old_report_id' => $currentGameReport->id,
                        'new_report_id' => $newGameReport->id,
                        'before_state' => $beforeState,
                        'after_state' => $afterState,
                        'changes_summary' => $changes
                    ])
                    ->log($logMessage);
            } else {
                \Log::warning("Activity log skipped - no authenticated user available");
            }

            \Log::info("=== REPROCESS GAME POINTS END ===", [
                'status' => $status,
                'old_report_id' => $currentGameReport->id,
                'new_report_id' => $newGameReport->id
            ]);

            return $status;
        });
    }

    /**
     * Identify games where only one player submitted a game_report.
     * Return the player who did not submit a gamereport, also return the game_id and map
     * TODO return who the opponent was too
     */
    public function fetchBailedGames(LadderHistory $ladderHistory)
    {
        // get games where one of the players did not submit a game report

        // TODO identify games where one player force closed the QM client prior to game launching, might be covered but need to confirm

        return DB::table('qm_match_players')
            ->where('qm_match_players.ladder_id', $ladderHistory->ladder->id)
            ->where('games.created_at', '>', $ladderHistory->starts)
            ->where('games.created_at', '<', $ladderHistory->ends)
            ->join('players', 'players.id', '=', 'qm_match_players.player_id')
            ->join('games', 'games.qm_match_id', '=', 'qm_match_players.qm_match_id')
            ->leftJoin('game_reports', function ($join)
            {
                $join->on('games.id', '=', 'game_reports.game_id')
                    ->on('game_reports.player_id', '=', 'qm_match_players.player_id');
            })
            ->whereNull('game_reports.id')
            ->whereNotNull('games.hash')
            ->select('players.id as player_id', 'players.username', 'game.scen', 'qm_match_players.id as qm_match_player_id', 'games.id as game_id', 'game_reports.id as game_report_id')
            ->orderBy('game_id');
    }
}
