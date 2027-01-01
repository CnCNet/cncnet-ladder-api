<?php

namespace App\Http\Services;

use App\Models\Clan;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Map;
use App\Models\Player;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\StatsCache;
use App\Models\Games;
use App\Models\GameReport;
use App\Models\PlayerGameReport;
use Carbon\Carbon;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class StatsService
{
    private $ladderService;

    public function __construct()
    {
        $this->ladderService = new LadderService();
    }

    public function getQmStats(LadderHistory $history, $tierId = 1)
    {
        $ladder = $history->ladder;
        $ladderAbbrev = $ladder->abbreviation;

        return Cache::remember("getQmStats/$ladderAbbrev/$tierId", 1 * 60, function () use (&$history, &$ladder)
        {
            $carbonDateSub24Hours = Carbon::now()->subHours(24);

            $ladderId = $ladder->id;
            $startOfMonth = Carbon::now()->startOfMonth();
            $endOfMonth = Carbon::now()->endOfMonth();

            $queuedPlayers = QmQueueEntry::join('qm_match_players', 'qm_match_players.id', '=', 'qm_queue_entries.qm_match_player_id')
                ->where('ladder_history_id', $history->id)
                ->where('is_observer', false)
                ->whereNull('qm_match_id')
                ->count();

            $past24hMatches = QmMatch::where('qm_matches.created_at', '>', $carbonDateSub24Hours)
                ->where('qm_matches.ladder_id', '=', $ladderId)
                ->count();

            $matchesByMonth = QmMatch::where("updated_at", ">", $startOfMonth)
                ->where("updated_at", "<", $endOfMonth)
                ->where("ladder_id", "=", $ladderId)
                ->count();

            return [
                "recentMatchedPlayers" => 0, # deprecated
                "queuedPlayers" => $queuedPlayers,
                "past24hMatches" => $past24hMatches,
                "recentMatches" => 0, #deprecated
                "matchesByMonth" => $matchesByMonth,
                "activeMatches" => 0, # deprecated
                "clans" => 0, # $clans
                "time" => Carbon::now()
            ];
        });
    }

    public function getFactionsPlayedByPlayer($player, $history)
    {
        return Cache::remember("getFactionsPlayedByPlayer/$history->short/$player->id", 10 * 60, function () use ($player, $history)
        {
            $now = $history->starts;
            $from = $now->copy()->startOfMonth()->toDateTimeString();
            $to = $now->copy()->endOfMonth()->toDateTimeString();

            $factionResults = [];

            if ($history->ladder->game == "yr")
            {
                $factionResults = $this->getFactionResultsForYR($player, $history, $from, $to);
            }
            else
            {
                $factionResults = $this->getFactionResults($player, $history, $from, $to);
            }

            return $factionResults;
        });
    }

    private function getFactionResults($player, $history, $from, $to)
    {
        // Use single query with aggregation instead of N+1 loop
        // Use points > 0 instead of won = 1 because the 'won' column is set from client stats dump
        // before server processes team logic. For 2v2, when server can't determine clear winner
        // (e.g., ambiguous outcomes, mutual disconnects), it sets points=0 but doesn't update won flag.
        // Using points > 0 ensures consistency with player stats and reflects server's final decision.
        $results = $player->playerGames()
            ->where("ladder_history_id", $history->id)
            ->where('player_game_reports.draw', false)
            ->whereBetween("player_game_reports.created_at", [$from, $to])
            ->selectRaw('
                sid,
                SUM(CASE WHEN points > 0 THEN 1 ELSE 0 END) as won,
                SUM(CASE WHEN points <= 0 THEN 1 ELSE 0 END) as lost,
                COUNT(*) as total
            ')
            ->groupBy("sid")
            ->get();

        $factionResults = [];
        foreach ($results as $result)
        {
            $factionResults[$result->sid] = [
                "won" => $result->won,
                "lost" => $result->lost,
                "total" => $result->total
            ];
        }
        return $factionResults;
    }

    private function getFactionResultsForYR($player, $history, $from, $to)
    {
        // Use single query with aggregation instead of N+1 loop
        // Use points > 0 instead of won = 1 because the 'won' column is set from client stats dump
        // before server processes team logic. For 2v2, when server can't determine clear winner
        // (e.g., ambiguous outcomes, mutual disconnects), it sets points=0 but doesn't update won flag.
        // Using points > 0 ensures consistency with player stats and reflects server's final decision.
        $results = $player->playerGames()
            ->where("ladder_history_id", $history->id)
            ->where('player_game_reports.draw', false)
            ->whereBetween("player_game_reports.created_at", [$from, $to])
            ->selectRaw('
                cty,
                SUM(CASE WHEN points > 0 THEN 1 ELSE 0 END) as won,
                SUM(CASE WHEN points <= 0 THEN 1 ELSE 0 END) as lost,
                COUNT(*) as total
            ')
            ->groupBy("cty")
            ->get();

        $factionResults = [];
        foreach ($results as $result)
        {
            $factionResults[$result->cty] = [
                "won" => $result->won,
                "lost" => $result->lost,
                "total" => $result->total
            ];
        }
        return $factionResults;
    }


    public function getMapWinLossByPlayer($player, $history)
    {
        // 10 mins cache, this is pretty heavy?
        return Cache::remember("getMapWinLossByPlayer/$history->short/$player->id", 10 * 60, function () use ($player, $history)
        {
            $now = $history->starts;
            $from = $now->copy()->startOfMonth()->toDateTimeString();
            $to = $now->copy()->endOfMonth()->toDateTimeString();

            // maps is not joined here: several maps can share a hash, which would count a game once per copy.
            $rows = \DB::table('player_game_reports')
                ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
                ->join('games', 'games.id', '=', 'game_reports.game_id')
                ->join('stats2', 'player_game_reports.stats_id', '=', 'stats2.id')
                ->leftJoin('qm_maps', 'qm_maps.id', '=', 'games.qm_map_id')
                ->where('player_game_reports.player_id', $player->id)
                ->where('game_reports.valid', true)
                ->where('game_reports.best_report', true)
                ->where('games.ladder_history_id', $history->id)
                ->where('player_game_reports.draw', false)
                ->whereBetween('player_game_reports.created_at', [$from, $to])
                ->selectRaw('
                    qm_maps.map_id,
                    qm_maps.description,
                    games.hash,
                    games.scen,
                    SUM(CASE WHEN player_game_reports.won = 1 THEN 1 ELSE 0 END) as won,
                    SUM(CASE WHEN player_game_reports.won = 0 THEN 1 ELSE 0 END) as lost,
                    COUNT(*) as total
                ')
                ->groupBy('qm_maps.map_id', 'qm_maps.description', 'games.hash', 'games.scen')
                ->get();

            $columns = ['id', 'ladder_id', 'name', 'hash', 'image_hash'];
            $mapsById = Map::whereIn('id', $rows->pluck('map_id')->filter()->unique())->get($columns)->keyBy('id');

            // Games from before qm_map_id was recorded only have the hash. Of the maps sharing it, prefer this ladder's.
            $mapsByHash = Map::whereIn('hash', $rows->whereNull('map_id')->pluck('hash')->filter()->unique())
                ->orderBy('id')
                ->get($columns)
                ->sortBy(fn ($map) => $map->ladder_id == $history->ladder_id ? 0 : 1)
                ->unique('hash')
                ->keyBy('hash');

            $mapResults = [];
            foreach ($rows as $row)
            {
                $map = $mapsById->get($row->map_id) ?? $mapsByHash->get($row->hash);

                // scen is the name the game reported. It is missing since late 2025, but for older games it reads
                // better than maps.name, which is often a file name.
                $name = collect([$row->description, trim((string) $row->scen, " \""), $map?->name])
                    ->map(fn ($name) => trim((string) $name))
                    ->first(fn ($name) => $name !== '' && $name !== '0') ?? 'Unknown map';

                $mapResults[$name] ??= ["map" => $map, "won" => 0, "lost" => 0, "total" => 0];
                $mapResults[$name]["map"] ??= $map;
                $mapResults[$name]["won"] += (int) $row->won;
                $mapResults[$name]["lost"] += (int) $row->lost;
                $mapResults[$name]["total"] += (int) $row->total;
            }

            ksort($mapResults, SORT_NATURAL | SORT_FLAG_CASE);

            return $mapResults;
        });
    }

    public function getWinnerOfTheDay(LadderHistory $history)
    {
        if ($history->ladder->clans_allowed)
        {
            $statsXOfTheDay = $this->getClanOfTheDay($history);
        }
        else
        {
            $statsXOfTheDay = $this->getPlayerOfTheDay($history);
        }

        return $statsXOfTheDay;
    }

    public function getPlayerOfTheDay($history)
    {
        // Players won't change too often, cache them for 30 minutes under each ladder
        $playerIds = StatsCache::getPlayersTodayFromCache($history);

        if (empty($playerIds))
        {
            return null;
        }

        // These stats will update instantly
        $now = Carbon::now();
        $from = $now->copy()->startOfDay()->toDateTimeString();
        $to = $now->copy()->endOfDay()->toDateTimeString();

        // Single query with aggregation instead of N+1
        $stats = PlayerGameReport::join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->join('games', 'games.id', '=', 'game_reports.game_id')
            ->join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->whereIn('player_game_reports.player_id', $playerIds)
            ->where('games.ladder_history_id', $history->id)
            ->where('game_reports.valid', true)
            ->where('game_reports.best_report', true)
            ->whereBetween('player_game_reports.created_at', [$from, $to])
            ->where('player_game_reports.won', true)
            ->selectRaw('players.id, players.username as name, COUNT(*) as wins')
            ->groupBy('players.id', 'players.username')
            ->orderByDesc('wins')
            ->first();

        if ($stats)
        {
            return json_decode(json_encode($stats));
        }

        return null;
    }


    public function getClanOfTheDay($history)
    {
        // Clans won't change too often, cache them for 30 minutes under each ladder
        $clanIds = StatsCache::getClansTodayFromCache($history);

        if (empty($clanIds))
        {
            return null;
        }

        // These stats will update instantly
        $now = Carbon::now();
        $from = $now->copy()->startOfDay()->toDateTimeString();
        $to = $now->copy()->endOfDay()->toDateTimeString();

        // Single query with aggregation instead of N+1
        $stats = PlayerGameReport::join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->join('games', 'games.id', '=', 'game_reports.game_id')
            ->join('clans', 'clans.id', '=', 'player_game_reports.clan_id')
            ->whereIn('player_game_reports.clan_id', $clanIds)
            ->where('games.ladder_history_id', $history->id)
            ->where('game_reports.valid', true)
            ->where('game_reports.best_report', true)
            ->whereBetween('player_game_reports.created_at', [$from, $to])
            ->where('player_game_reports.won', true)
            ->selectRaw('clans.id, clans.short as name, COUNT(DISTINCT games.id) as wins')
            ->groupBy('clans.id', 'clans.short')
            ->orderByDesc('wins')
            ->first();

        if ($stats)
        {
            return json_decode(json_encode($stats));
        }

        return null;
    }


    public function checkPlayerIsPlayerOfTheDay($history, $player)
    {
        $playerOfTheDay = $this->getPlayerOfTheDay($history);
        if ($playerOfTheDay != null)
        {
            if ($player->username === $playerOfTheDay->name)
            {
                return $playerOfTheDay;
            }
        }
        return null;
    }

    /**
     * Get player stats for a given time range (daily, monthly, or custom).
     *
     * @param Player $player
     * @param LadderHistory $history
     * @param DateTime $startTime
     * @param DateTime $endTime
     * @return array
     */
    public function getPlayerTimeRangeStats(Player $player, LadderHistory $history, DateTime $startTime, DateTime $endTime): array
    {
        $row = $this->aggregatePlayerStats($history, $startTime, $endTime, $player->id)->first();

        return [
            'wins' => (int) ($row->wins ?? 0),
            'losses' => (int) ($row->losses ?? 0),
            'points' => (int) ($row->points ?? 0),
        ];
    }

    public const TOP_PLAYERS_LIMIT = 5;

    /**
     * Top players by net point gain ("best") and net point loss ("worst") for a time range.
     *
     * @return array{best: list<array>, worst: list<array>}
     */
    public function getTopPlayers(LadderHistory $history, DateTimeInterface $from, DateTimeInterface $to): array
    {
        $rows = $this->aggregatePlayerStats($history, $from, $to)->map(fn ($row) => [
            'player' => $row->username,
            'wins' => (int) $row->wins,
            'losses' => (int) $row->losses,
            'points_won' => (int) $row->points_won,
            'points_lost' => (int) $row->points_lost,
            'points' => (int) $row->points,
            'games' => (int) $row->games,
        ]);

        $best = $rows
            ->filter(fn ($r) => $r['points'] > 0)
            ->sort(fn ($a, $b) => [$b['points'], $b['wins'], $a['losses'], $a['player']]
                <=> [$a['points'], $a['wins'], $b['losses'], $b['player']])
            ->take(self::TOP_PLAYERS_LIMIT)
            ->values()
            ->all();

        $worst = $rows
            ->filter(fn ($r) => $r['points'] < 0)
            ->sort(fn ($a, $b) => [$a['points'], $b['losses'], $a['wins'], $a['player']]
                <=> [$b['points'], $a['losses'], $b['wins'], $b['player']])
            ->take(self::TOP_PLAYERS_LIMIT)
            ->values()
            ->all();

        return ['best' => $best, 'worst' => $worst];
    }

    /**
     * Single source of truth for per-player wins / losses / points over a time range.
     * Win = points > 0 (handles 2v2 where a player dies but the team wins).
     * Loss = points <= 0 and not a draw. Draws count as neither, but count towards games.
     */
    private function aggregatePlayerStats(
        LadderHistory $history,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?int $playerId = null
    ): Collection
    {
        return PlayerGameReport::query()
            ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->join('games', 'games.id', '=', 'game_reports.game_id')
            ->join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->where('games.ladder_history_id', $history->id)
            ->where('game_reports.valid', true)
            ->where('game_reports.best_report', true)
            ->where('player_game_reports.spectator', false)
            ->whereBetween('player_game_reports.created_at', [$start, $end])
            ->when($playerId, fn ($q) => $q->where('player_game_reports.player_id', $playerId))
            ->groupBy('player_game_reports.player_id', 'players.username')
            ->selectRaw('
                player_game_reports.player_id,
                players.username,
                SUM(CASE WHEN player_game_reports.points > 0 THEN 1 ELSE 0 END) AS wins,
                SUM(CASE WHEN player_game_reports.points <= 0 AND player_game_reports.draw = 0 THEN 1 ELSE 0 END) AS losses,
                SUM(CASE WHEN player_game_reports.points > 0 THEN player_game_reports.points ELSE 0 END) AS points_won,
                SUM(CASE WHEN player_game_reports.points < 0 THEN -player_game_reports.points ELSE 0 END) AS points_lost,
                SUM(player_game_reports.points) AS points,
                COUNT(*) AS games
            ')
            ->toBase()
            ->get();
    }

    public function getPlayerMatchups($player, $history)
    {
        $ladderType = $history->ladder->ladder_type;
        return Cache::remember("getPlayerMatchups/$history->short/$player->id", 5 * 60, function () use ($player, $history, $ladderType)
        {
            $now = $history->starts;
            $from = $now->copy()->startOfMonth()->toDateTimeString();
            $to = $now->copy()->endOfMonth()->toDateTimeString();

            // Eager load gameReport and its playerGameReports to avoid N+1
            $playerGameReports = $player->playerGames()
                ->whereBetween("player_game_reports.created_at", [$from, $to])
                ->where('draw', false)
                ->where('no_completion', false)
                ->where('player_game_reports.spectator', false)
                ->with(['gameReport.playerGameReports' => function($q) {
                    $q->where('spectator', false);
                }, 'gameReport.playerGameReports.player'])
                ->get();

            $matchupResults = [];
            foreach ($playerGameReports as $pgr)
            {

                // Use eager-loaded relationship instead of query
                $allZeroPoints = !$pgr->gameReport->playerGameReports
                    ->where('points', '!=', 0)
                    ->count();
                if ($allZeroPoints)
                {
                    continue;
                }

                $team = $pgr->team;

                if ($team == null && $ladderType == Ladder::TWO_VS_TWO)
                {
                    continue;
                }

                // Use eager-loaded playerGameReports instead of fresh query
                $opponentReports = $pgr->gameReport->playerGameReports
                    ->where('player_id', '!=', $player->id)
                    ->map(function($report) {
                        // Map to match the original select structure
                        return (object)[
                            'username' => $report->player->username,
                            'team' => $report->team,
                            'player_id' => $report->player_id,
                            'game_id' => $report->game_id,
                            'game_report_id' => $report->game_report_id
                        ];
                    });

                foreach ($opponentReports as $opponentReport)
                {
                    $opponentTeam = $opponentReport->team;

                    if (($opponentTeam == null || $opponentTeam == $team) && $ladderType == Ladder::TWO_VS_TWO)
                    {
                        continue;
                    }

                    $opponentName = $opponentReport->username;

                    if (!array_key_exists($opponentName, $matchupResults))
                    {
                        $matchupResults[$opponentName] = [];
                        $matchupResults[$opponentName]["won"] = 0;
                        $matchupResults[$opponentName]["lost"] = 0;
                        $matchupResults[$opponentName]["total"] = 0;
                    }

                    // Use points > 0 instead of won flag to handle DCs and 2v2 cases correctly
                    if ($pgr->points > 0)
                    {
                        $matchupResults[$opponentName]["won"] = $matchupResults[$opponentName]["won"] + 1;
                    }
                    else
                    {
                        $matchupResults[$opponentName]["lost"] = $matchupResults[$opponentName]["lost"] + 1;
                    }
                    $matchupResults[$opponentName]["total"] = $matchupResults[$opponentName]["total"] + 1;
                }
            }

            uksort($matchupResults, function ($a, $b)
            {
                return strcasecmp($a, $b); // Case-insensitive alphabetical sort
            });

            return $matchupResults;
        });
    }

    public function getTeamMatchups($player, $history)
    {
        $cacheKey = "getTeamMatchups/" . Str::slug($history->short) . "/$player->id";

        return Cache::remember($cacheKey, 5 * 60, function () use ($player, $history)
        {

            // Eager load playerGameReports and their players to avoid N+1
            $gameReports = GameReport
                ::whereHas('game', function ($query) use ($history)
                {
                    $query->where('ladder_history_id', $history->id);
                })
                ->whereHas('playerGameReports', function ($query) use ($player)
                {
                    $query->where('player_id', $player->id)
                        ->where('spectator', false);
                })
                ->where('valid', true)
                ->where('manual_report', false)
                ->where('best_report', true)
                ->with(['playerGameReports' => function($q) {
                    $q->where('spectator', false);
                }, 'playerGameReports.player', 'game'])
                ->get();

            $matchupResults = [];

            foreach ($gameReports as $gameReport)
            {
                // Use eager-loaded collection instead of query
                $allZeroPoints = !$gameReport->playerGameReports
                    ->where('points', '!=', 0)
                    ->count();
                if ($allZeroPoints)
                {
                    continue;
                }

                // Use eager-loaded collection instead of query
                $myPlayerGameReport = $gameReport->playerGameReports
                    ->where('draw', false)
                    ->where('player_id', $player->id) // get my player report
                    ->first();

                if (!$myPlayerGameReport)
                {
                    continue;
                }

                $team = $myPlayerGameReport->team;
                if ($team == null)
                {
                    $playerGameReportId = $myPlayerGameReport->id;
                    $gameId = $myPlayerGameReport->game->id;
                    continue;
                }

                // Use eager-loaded collection instead of fresh query
                $teamMatePlayerGameReports = $gameReport->playerGameReports
                    ->where('team', $team) // my teammate(s)
                    ->where('id', '!=', $myPlayerGameReport->id); // ignore my report

                if ($teamMatePlayerGameReports->isEmpty())
                {
                    continue;
                }

                foreach ($teamMatePlayerGameReports as $teamMatePlayerGameReport)
                {
                    if ($teamMatePlayerGameReport->team == null)
                    {
                        $gameId = $teamMatePlayerGameReport->game->id;
                        continue;
                    }

                    $teammateName = $teamMatePlayerGameReport->player->username;

                    // Initialize matchup stats if not already set
                    $matchupResults[$teammateName] ??= ["won" => 0, "lost" => 0, "total" => 0];

                    // Update win/loss count - use points > 0 to handle DCs and cases where both players die but team wins
                    if ($myPlayerGameReport->points > 0 || $teamMatePlayerGameReport->points > 0)
                    {
                        $matchupResults[$teammateName]["won"]++;
                    }
                    else
                    {
                        $matchupResults[$teammateName]["lost"]++;
                    }
                    $matchupResults[$teammateName]["total"]++;
                }
            }

            uksort($matchupResults, fn($a, $b) => strcasecmp($a, $b)); // Case-insensitive alphabetical sort

            return $matchupResults;
        });
    }


    public function getClanPlayerWinLosses($clan, $history)
    {
        // Get clan games reports
        // Group by players and get their wins/losses breakdown
        return Cache::remember("getClanPlayerWinLosses/$history->short/$clan->id", 5 * 60, function () use ($clan, $history)
        {
            $clanGames = $clan->clanGames()->where('ladder_history_id', $history->id)->get();
            $results = [];
            foreach ($clanGames as $cgr)
            {
                $report = $cgr->gameReport->getPointReportByClan($cgr->clan_id);

                $playerReports = $cgr->gameReport->playerGameReports->where("clan_id", $cgr->clan_id);
                foreach ($playerReports as $pr)
                {
                    if ($report->won)
                    {
                        $results[$pr->player_id]["wins"][] = $report;
                    }
                    else
                    {
                        $results[$pr->player_id]["losses"][] = $report;
                    }
                }
            }

            $formattedResults = [];
            foreach ($results as $playerId => $report)
            {
                if (isset($report["wins"]))
                {
                    $report["wins"] = count($report["wins"]);
                }
                else
                {
                    $report["wins"] = 0;
                }
                if (isset($report["losses"]))
                {
                    $report["losses"] = count($report["losses"]);
                }
                else
                {
                    $report["losses"] = 0;
                }

                $report["total"] = $report["wins"] + $report["losses"];
                $formattedResults[$playerId] = $report;
            }
            return $formattedResults;
        });
    }
}
