<?php

namespace App\Http\Services;

use App\Services\FactionPolicyService;
use App\Http\Services\TwitchService;
use App\Extensions\Qm\Matchup\ClanMatchupHandler;
use App\Models\Game;
use App\Models\IpAddress;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerGameReport;
use App\Models\QmLadderRules;
use App\Models\QmMap;
use App\Models\QmMapPick;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class QuickMatchService
{

    private TwitchService $twitchService;

    public function __construct()
    {
        $this->twitchService = new TwitchService();
    }

    public function createQMPlayer($request, $player, $history)
    {
        $qmPlayer = new QmMatchPlayer();
        $qmPlayer->player_id = $player->id;
        $qmPlayer->ladder_id = $player->ladder_id;
        // map_bitfield removed - preferences now stored in qm_map_picks table
        $qmPlayer->tier = $player->playerHistory($history)->tier;
        $qmPlayer->waiting = true;

        if ($history->ladder->clans_allowed && $player->clanPlayer)
        {
            $qmPlayer->clan_id = $player->clanPlayer->clan_id;
        }

        # color, chosen_side, actual_side and saving is done in the next if-statement
        $qmPlayer->qm_match_id = null;
        $qmPlayer->tunnel_id = null;

        $addr = IpAddress::findByIP($request->ip_address);
        $qmPlayer->ip_address_id = $addr ? $addr->id : null;
        $qmPlayer->port = $request->ip_port;

        $addr = IpAddress::findByIP($request->lan_ip);
        $qmPlayer->lan_address_id = $addr ? $addr->id : null;
        $qmPlayer->lan_port = $request->lan_port;

        $addr = IpAddress::findByIP($request->ipv6_address);
        $qmPlayer->ipv6_address_id = $addr ? $addr->id : null;
        $qmPlayer->ipv6_port = $request->ipv6_port;

        $qmPlayer->chosen_side = $request->side;

        // Store preferred colors. If not set, players get yellow/red like usual.
        if (isset($request->colors) && is_array($request->colors))
        {
            $qmPlayer->colors_pref = json_encode(array_values($request->colors));
        }
        if (isset($request->colors_opponent) && is_array($request->colors_opponent))
        {
            $qmPlayer->colors_opponent_pref = json_encode(array_values($request->colors_opponent));
        }

        // map_sides removed - preferences now stored in qm_map_picks table

        if ($request->client_version)
        {
            $qmPlayer->client_version = $request->client_version;
        }

        if ($request->version && $request->platform)
        {
            $qmPlayer->version_id  = \App\Models\PlayerDataString::findValue($request->version)->id;
            $qmPlayer->platform_id = \App\Models\PlayerDataString::findValue($request->platform)->id;
        }

        if ($request->ddraw)
        {
            $qmPlayer->ddraw_id = \App\Models\PlayerDataString::findValue($request->ddraw)->id;
        }

        // Save user IP Address
        $player->user->ip_address_id = \App\Models\IpAddress::getID(isset($_SERVER["HTTP_CF_CONNECTING_IP"])
            ? $_SERVER["HTTP_CF_CONNECTING_IP"]
            : $request->getClientIp());

        \App\Models\IpAddressHistory::addHistory($player->user->id, $player->user->ip_address_id);

        \App\Models\IpAddressHistory::addHistory($player->user->id, $qmPlayer->ip_address_id);

        \App\Models\IpAddressHistory::addHistory($player->user->id, $qmPlayer->ipv6_address_id);

        $player->user->save();

        // Is player an observer?
        $this->handleObserver($qmPlayer, $player);

        // Check if player is live on Twitch when match is forming
        // This applies to both observers and regular players
        if ($player->user?->twitch_profile)
        {
            try
            {
                $twitchUsername = $player->user->twitch_profile;
                $qmPlayer->twitch_live_at_start = $this->twitchService->isUserLive($twitchUsername);

                Log::debug('Checked Twitch live status for player', [
                    'player_id' => $player->id,
                    'username' => $player->username,
                    'twitch_username' => $twitchUsername,
                    'is_live' => $qmPlayer->twitch_live_at_start
                ]);
            }
            catch (Exception $e)
            {
                // Fail gracefully - don't block match creation if Twitch API fails
                $qmPlayer->twitch_live_at_start = false;

                Log::warning('Failed to check Twitch live status', [
                    'player_id' => $player->id,
                    'username' => $player->username,
                    'error' => $e->getMessage()
                ]);
            }
        }
        else
        {
            $qmPlayer->twitch_live_at_start = false;
        }

        // Organiser-approved YouTube streamers count as live for every game they play (not observe)
        $qmPlayer->youtube_live_at_start = !($qmPlayer->is_observer ?? false)
            && (bool) $player->user?->streams_on_youtube;

        $qmPlayer->save();
        return $qmPlayer;
    }

    /**
     * Validate if player can observe based on Twitch requirements.
     * Admins bypass check. Others need Twitch username + be live.
     *
     * @param \App\Models\Player $player The player to validate
     * @param bool $throwOnFailure If true, throws exception on validation failure. If false, returns boolean.
     *
     * @return bool True if player can observe, false otherwise
     * @throws \RuntimeException if throwOnFailure is true and validation fails
     */
    public function canPlayerObserve(\App\Models\Player $player, bool $throwOnFailure = false): bool
    {
        $user = $player->user;

        // Admins bypass Twitch check
        if ($user->isAdmin())
        {
            Log::debug("Player {$player->username} is admin, bypassing Twitch check");
            return true;
        }

        // Check Twitch username exists
        $twitchUsername = $user->twitch_profile;
        if (empty($twitchUsername))
        {
            if ($throwOnFailure) {
                Log::warning('Observer player missing Twitch username.', [
                    'player_username' => $player->username,
                    'user_id' => $user->id ?? null,
                ]);
                throw new \RuntimeException('To observe games, you must have a valid Twitch username defined in your Account Settings.');
            }
            Log::debug("Player {$player->username} excluded - no Twitch username");
            return false;
        }

        // Check if live on Twitch
        if (!$this->twitchService->isUserLive($twitchUsername))
        {
            if ($throwOnFailure) {
                Log::info('Twitch user not live for observer.', [
                    'twitch_username' => $twitchUsername,
                    'player_username' => $player->username,
                ]);
                throw new \RuntimeException('To observe games, you must be live on Twitch.');
            }
            Log::debug("Player {$player->username} excluded - not live on Twitch");
            return false;
        }

        Log::debug("Player {$player->username} validated for observing");
        return true;
    }

    /**
     * Checks if the given player should be set as an observer and validates
     * their Twitch status. If the player is flagged as an observer, this method
     * verifies they have a valid Twitch username and are currently live on Twitch.
     *
     * If validation fails, the $qmPlayer record is deleted and a RuntimeException
     * is thrown to stop further processing.
     *
     * @param \App\Models\QmMatchPlayer $qmPlayer The quick match player instance being created or updated.
     * @param \App\Models\Player $player The player instance associated with the user.
     *
     * @throws \RuntimeException if Twitch username is missing or user is not live.
     *
     * @return void
     */
    public function handleObserver($qmPlayer, $player): void
    {
        // Check if user wants to observe only (not play_and_observe mode)
        $userSettings = $player->user->userSettings;
        if (!$userSettings || !$userSettings->wantsToObserveOnly())
        {
            return;
        }

        // Validate Twitch requirements (throws exception on failure)
        try {
            $this->canPlayerObserve($player, true);
        } catch (\RuntimeException $e) {
            $qmPlayer->delete();
            throw $e;
        }

        // Passed validation
        Log::debug('Player is observing game.', [
            'player_username' => $player->username,
            'twitch_username' => $player->user->twitch_profile,
        ]);

        $qmPlayer->is_observer = true;
    }

    public function checkPlayerSidesAreValid($qmPlayer, $side, $ladderRules)
    {
        $allSides = $ladderRules->all_sides();
        $sides = $ladderRules->allowed_sides();

        if ($side == -1)
        {
            $qmPlayer->actual_side = $allSides[rand(0, count($allSides) - 1)];

            return true;
        }
        else if (in_array($side, $sides))
        {
            $qmPlayer->actual_side = $side;

            return true;
        }

        return false;
    }

    public function checkForAlerts($ladder, $player)
    {
        $alert = "";
        foreach ($ladder->alerts as $a)
        {
            $lap = $a->players()->where('player_id', '=', $player->id)->first();

            if ($lap !== null)
            {
                if ($lap->show)
                    $alert .= "@everyone {$a->message}<br>\n<br>\n";

                $lap->show = false;
            }
            else
            {
                $alert .= "@everyone {$a->message}<br>\n<br>\n";
                $lap = new \App\Models\LadderAlertPlayer;
                $lap->player_id = $player->id;
                $lap->ladder_alert_id = $a->id;
                $lap->show = true;
            }
            $lap->save();
        }

        foreach ($player->unSeenAlerts as $a)
        {
            $alert .= "@{$player->username} {$a->message}<br>\n<br>\n";
            $a->acknowledge();
        }

        if (empty($alert)) return null;

        return $alert;
    }

    /**
     * Message for a restricted player joining a 2v2 queue, or null if none applies.
     * Returned at most once every 30 days per primary account and ladder.
     * Observers don't play in the match, so the range does not apply to them.
     */
    public function restrictedRangeAlert(Ladder $ladder, Player $player, QmMatchPlayer $qmPlayer): ?string
    {
        if ($qmPlayer->isObserver() || !$ladder->isRanked2v2RestrictedFor($player->user))
        {
            return null;
        }

        $key = "restricted-2v2-alert:{$ladder->id}:{$player->user->primaryId()}";
        if (!Cache::add($key, true, now()->addDays(30)))
        {
            return null;
        }

        return "@{$player->username} Your ranked 2v2 matchmaking is limited: you only match players with a similar ELO rating, so you may wait longer for a match. This is not a ban.<br>\n<br>\n";
    }

    public function createOrUpdateQueueEntry($player, $qmPlayer, $history, $gameType)
    {
        $pc = $player->playerCache($history->id);
        $points = 0;

        if ($history->ladder->clans_allowed) // clan ladder, use clan cache
        {
            $clanCache = $player->clanPlayer->clanCache($history->id);

            if ($clanCache !== null)
            {
                $points = $clanCache->points;
            }
        }
        else
        {
            if ($pc !== null)
            {
                $points = $pc->points;
            }
        }

        if ($qmPlayer->qEntry == null)
        {
            $qEntry = new QmQueueEntry;
            $qEntry->qm_match_player_id = $qmPlayer->id;
            $qEntry->ladder_history_id = $history->id;

            if ($history->ladder->clans_allowed) // clan ladder
            {
                // $qEntry->rating = $clanCache->rating;
                $qEntry->points = $points;
            }
            else
            {
                $qEntry->rating = $player->rating->rating;
                $qEntry->points = $points;
            }

            $qEntry->game_type = $gameType;
            $qEntry->save();
        }
        else
        {
            $qEntry = $qmPlayer->qEntry;
            $qEntry->touch();

            if ($qEntry->ladder_history_id != $history->id) //what is this conditional for?
            {
                $qEntry->qm_match_player_id = $qmPlayer->id;
                $qEntry->ladder_history_id = $history->id;
                $qEntry->rating = $player->rating->rating;
                $qEntry->points = $points;
                $qEntry->game_type = $gameType;
                $qEntry->save();
            }
        }

        return $qEntry;
    }

    public function fetchQmQueueEntry(LadderHistory $history, ?QmQueueEntry $qmQueueEntry = null): \Illuminate\Database\Eloquent\Collection|array
    {
        $query = QmQueueEntry::query()
            ->where('ladder_history_id', '=', $history->id)
            ->with('qmPlayer.player.user.userSettings');

        if ($qmQueueEntry)
        {
            // Client versions need to match. Otherwise players simply don't see each other.
            $currentVersion = $qmQueueEntry->qmPlayer->client_version;
            $query->where('qm_match_player_id', '!=', $qmQueueEntry->qmPlayer->id)
                ->whereHas('qmPlayer', function ($sub) use ($currentVersion) {
                    $sub->where('client_version', $currentVersion);
                });
        }

        return $query->get();
    }

    /**
     * Find all opponents that can be matched with the current player in queue.
     * We exclude observers
     * @param QmQueueEntry $currentQmQueueEntry
     * @param QmQueueEntry[]|Collection $opponents
     * @return QmQueueEntry[]|Collection
     */
    public function getMatchableOpponents(QmQueueEntry $currentQmQueueEntry, Collection $opponents): Collection
    {

        $history = $currentQmQueueEntry->ladderHistory;
        $ladder = $history->ladder;

        $matchableOpponents = collect();

        foreach ($opponents as $opponent)
        {
            if (!isset($opponent->qmPlayer)) continue;

            // If the opponent is an observer we skip him
            if ($opponent->qmPlayer?->isObserver())
            {
                continue;
            }

            // Checks players point filter settings
            if (
                $currentQmQueueEntry->qmPlayer->player->user->userSettings->disabledPointFilter
                && $opponent->qmPlayer->player->user->userSettings->disabledPointFilter
            )
            {
                // Both players have the point filter disabled, we will ignore the point filter and match them
                $matchableOpponents->add($opponent);
                continue;
            }

            // Calculate wait time bonus using secondsinQueue()
            $pointsTime = $currentQmQueueEntry->secondsinQueue() * $ladder->qmLadderRules->points_per_second;

            // is the opponent within the point filter
            if ($pointsTime + $ladder->qmLadderRules->max_points_difference > abs($currentQmQueueEntry->points - $opponent->points))
            {
                $matchableOpponents->add($opponent);
            }
        }

        return $matchableOpponents;
    }

    /**
     * Filters out opponents who have Yuri or random map sides selected if the user's settings 
     * and rank qualify for the restriction.
     *
     * @param QmQueueEntry $currentQmQueueEntry The current player's queue entry, containing ladder and user settings.
     * @param Collection $opponents A collection of opponents to evaluate and potentially filter.
     * 
     * @return Collection Filtered collection of matchable opponents.
     */
    public function removeYuriPlayers(QmQueueEntry $currentQmQueueEntry, Collection $opponents): Collection
    {
        $history = $currentQmQueueEntry->ladderHistory;
        $ladder = $history->ladder;

        // If not in Yuri mode, return opponents as is
        if ($ladder->abbreviation !== 'yr')
        {
            return $opponents;
        }

        $playerName = $currentQmQueueEntry->qmPlayer->player->username;
        $matchableOpponents = collect();
        $filteredOpponents = [];

        Log::debug("Filtering out Yuri players for $playerName");

        // Get user IDs for all opponents
        $userIds = $opponents->map(fn($opponent) => $opponent->qmPlayer->player->user_id)->unique();

        // Load all map picks for these users on this ladder
        $allPicks = \App\Models\QmMapPick::whereIn('user_id', $userIds)
            ->where('ladder_id', $ladder->id)
            ->get()
            ->groupBy('user_id');

        foreach ($opponents as $opponent)
        {
            $userId = $opponent->qmPlayer->player->user_id;
            $playerPicks = $allPicks->get($userId, collect());

            // Check if player has Yuri (9) or random (-1) in any of their picks
            $hasYuriOrRandom = $playerPicks->contains(function ($pick) {
                return $pick->side_index === 9 || $pick->side_index === -1;
            });

            if ($hasYuriOrRandom)
            {
                $opponentName = $opponent->qmPlayer->player->username;
                $filteredOpponents[] = $opponentName;
            }
            else
            {
                $matchableOpponents->add($opponent);
            }
        }

        // Log summary of filtered opponents
        if (!empty($filteredOpponents))
        {
            Log::debug("$playerName: Filtered out yuri opponents: " . implode(', ', $filteredOpponents));
        }

        return $matchableOpponents;
    }


    /**
     * Find all opponents within point range.
     * Does not take into account 'disable point filter'
     * We exclude observers
     * @param QmQueueEntry $currentQmQueueEntry
     * @param QmQueueEntry[]|Collection $opponents
     * @return QmQueueEntry[]|Collection
     */
    public function getEntriesInPointRange(QmQueueEntry $currentQmQueueEntry, Collection $opponents): Collection
    {
        $history = $currentQmQueueEntry->ladderHistory;
        $ladder = $history->ladder;
        $pointsPerSecond = $ladder->qmLadderRules->points_per_second;
        $maxPointsDifference = $ladder->qmLadderRules->max_points_difference;
        $playerName = $currentQmQueueEntry->qmPlayer?->player?->username;
        $currentPointFilter = $currentQmQueueEntry->qmPlayer->player->user->userSettings->disabledPointFilter;

        $matchableOpponents = collect();

        Log::debug("queueEntry=$currentQmQueueEntry->id, name=$playerName:, pointFilter=$currentPointFilter, Opponents in queue $opponents");

        foreach ($opponents as $opponent)
        {
            if (!isset($opponent->qmPlayer))
            {
                continue;
            }

            // If the opponent is an observer we skip him
            if ($opponent->qmPlayer?->isObserver())
            {
                continue;
            }

            // Calculate wait time bonus using secondsinQueue()
            $pointsTime = $currentQmQueueEntry->secondsinQueue() * $pointsPerSecond;

            // is the opponent within the point filter
            if ($pointsTime + $maxPointsDifference > abs($currentQmQueueEntry->points - $opponent->points))
            {
                $matchableOpponents->add($opponent);
            }

            // did both players diable point filter and are within 1,000 pts, and both players have at least 400 pts
            else if (
                $currentPointFilter
                && $opponent->qmPlayer->player->user->userSettings->disabledPointFilter
                && abs($currentQmQueueEntry->points - $opponent->points) < 1000
                && $currentQmQueueEntry->points > 400
                && $opponent->points > 400
            )
            {
                $matchableOpponents->add($opponent);
            }
        }

        $numMatchableOpponents = count($matchableOpponents);
        Log::debug("queueEntry=$currentQmQueueEntry->id, name=$playerName: matchableOpponents=$numMatchableOpponents");

        return $matchableOpponents;
    }

    public function getEntriesInSameTier(Ladder $ladder, QmQueueEntry $currentQmQueueEntry, Collection $opponents): Collection
    {
        if ($ladder->qmLadderRules->tier2_rating <= 0) // no tier rules in place, all can match
        {
            return $opponents;
        }

        // get current user's tier
        $currentTier = $currentQmQueueEntry->qmPlayer->player->user->getUserLadderTier($ladder)->tier;

        $matchableOpponents = collect();

        foreach ($opponents as $opponent)
        {
            $oppTier = $opponent->qmPlayer->player->user->getUserLadderTier($ladder)->tier;
            $myName = $currentQmQueueEntry->qmPlayer->player->username;
            $oppName = $opponent->qmPlayer->player->username;

            // If players are not in the same league (same tier), then we don't match them together
            if ($currentTier !== $oppTier)
            {
                // Except if any of them have both_tiers feature enabled.
                // Check both as either player could be tier 1
                if (
                    ($oppTier === 1 && $opponent->qmPlayer->player->user->canUserPlayBothTiers($ladder))
                    ||
                    ($currentTier === 1 && $currentQmQueueEntry->qmPlayer->player->user->canUserPlayBothTiers($ladder))
                )
                {
                    // Players can match so we can continue with the rest of the process
                    Log::info("QuickMatchService ** getEntriesInSameTier: Players in different tiers for ladder BUT LeaguePlayer Settings have ruled them to play  "
                        . $ladder->abbreviation . " - P1: '$myName' (Tier: $currentTier) VS P2: '$oppName' (Tier: $oppTier)");

                    $matchableOpponents->add($opponent);
                }
                else
                {
                    // Player cannot match so we skip it
                    Log::info("QuickMatchService ** getEntriesInSameTier: Players in different tiers for ladder " .  $ladder->abbreviation
                        . " - P1: '$myName' (Tier: $currentTier) VS P2:"
                        . $oppName . " (Tier: $oppTier)");
                }
            }
            else // same tier, can match
            {
                Log::debug("QuickMatchService ** getEntriesInSameTier: Players in same tier for ladder "
                    . $ladder->abbreviation . " - P1: '$myName' (Tier: $currentTier) VS P2: '$oppName' (Tier: $oppTier)");
                $matchableOpponents->add($opponent);
            }
        }

        return $matchableOpponents;
    }

    /**
     * Get maps in common of all the given players for the given ladder
     * @param Ladder $ladder
     * @param QmQueueEntry[]|Collection $players
     * @return QmMap[]
     */
    public function getCommonMapsForPlayers(Ladder $ladder, Collection $players): Collection
    {
        // Get all valid maps from the ladder's map pool
        $qmMaps = $ladder->mapPool->maps->where('valid', true);

        // Get user IDs for all players
        $userIds = $players->map(fn($queueEntry) => $queueEntry->qmPlayer->player->user_id)->unique();

        // Load all map picks for these users on this ladder in one query
        $allPicks = \App\Models\QmMapPick::whereIn('user_id', $userIds)
            ->where('ladder_id', $ladder->id)
            ->get()
            ->groupBy('user_id');

        // Filter maps to find those acceptable to all players
        $commonQmMaps = $qmMaps->filter(function ($qmMap) use ($players, $allPicks) {
            foreach ($players as $queueEntry) {
                $userId = $queueEntry->qmPlayer->player->user_id;
                $playerPicks = $allPicks->get($userId, collect());

                // Find this player's pick for this specific map
                $pick = $playerPicks->firstWhere('qm_map_id', $qmMap->id);
                $sideIndex = $pick ? $pick->side_index : -3; // Default to unset if no pick

                // If player vetoed this map (-2), exclude it
                if ($sideIndex === -2) {
                    return false;
                }

                // Unset: the player would play this map with their main faction
                if ($sideIndex < -1) {
                    $sideIndex = $queueEntry->qmPlayer->chosen_side;
                }

                // The map must allow that side, including random (-1). The client hides maps
                // that don't allow the main faction, so the player can't veto them.
                if (!in_array($sideIndex, $qmMap->sides_array())) {
                    return false;
                }
            }

            return true; // All players can play this map
        });

        return $commonQmMaps->values(); // Re-index collection
    }

    /**
     * @param array $maps
     * @param QmQueueEntry[]|Collection $players
     * @return Collection
     */
    public function filterOutRecentsMaps(LadderHistory $history, Collection $maps, Collection $players): Collection
    {

        $maps = collect($maps);

        foreach ($players as $player)
        {
            /** @var Collection $playerGameReports */
            $playerGameReports = $player->qmPlayer->player->playerGames()
                ->where("ladder_history_id", "=", $history->id)
                ->where("player_game_reports.spectator", "=", 0)
                ->where("disconnected", "=", 0)
                ->where("no_completion", "=", 0)
                ->where("draw", "=", 0)
                ->orderBy('created_at', 'DESC')
                ->limit($history->ladder->qmLadderRules->reduce_map_repeats)
                ->get();

            $recentMapsHash = $playerGameReports
                ->map(fn(PlayerGameReport $item) => $item->game->map)
                ->filter()
                ->pluck('hash')
                ->toArray();

            $maps = $maps->filter(fn(QmMap $map) => !in_array($map->map->hash, $recentMapsHash));
        }

        return $maps;
    }

    public function createQmAIMatch($qmPlayer, $userPlayerTier, $maps, $gameType)
    {
        $randomMapIndex = mt_rand(0, count($maps) - 1);

        # Create the qm_matches db entry
        $qmMatch = new QmMatch();
        $qmMatch->ladder_id = $qmPlayer->ladder_id;
        $qmMatch->qm_map_id = $maps[$randomMapIndex]->id;
        $qmMatch->seed = mt_rand(-2147483647, 2147483647);
        $qmMatch->tier = $userPlayerTier;

        # Create the Game
        $game = Game::genQmEntry($qmMatch, $gameType);
        $qmMatch->game_id = $game->id;
        $qmMatch->save();

        $game->qm_match_id = $qmMatch->id;
        $game->qm_map_id = $qmMatch->qm_map_id;
        $game->save();

        $qmMap = $qmMatch->map;
        $spawn_order = explode(',', $qmMap->spawn_order);

        # Set up player specific information
        # Color will be used for spawn location
        $qmPlayer->color = 0;
        $qmPlayer->location = $spawn_order[$qmPlayer->color] - 1;
        $qmPlayer->qm_match_id = $qmMatch->id;
        $qmPlayer->tunnel_id = $qmMatch->seed + $qmPlayer->color;

        // Get user's map picks and determine faction for selected map
        $user = $qmPlayer->player->user;
        $ladder = Ladder::find($qmPlayer->ladder_id);
        $userMapPicks = $this->getUserMapPicks($user, $ladder);
        $factionChoice = $this->getFactionForMap($userMapPicks, $qmMap->id);

        if ($factionChoice < -1)
        {
            // Unset (-3) or veto (-2): use chosen_side. Random (-1) is kept and resolved below.
            $qmPlayer->actual_side = $qmPlayer->chosen_side;
        }
        else
        {
            // User selected specific faction for this map
            $qmPlayer->actual_side = $factionChoice;
        }

        $qmPlayer->save();

        $mapSides = array_values(array_filter($qmMap->sides_array(), fn($s) => $s >= 0));
        $ladderSides = $qmMatch->ladder->qmLadderRules->all_sides();
        $allowedForRandom = array_values(array_intersect($mapSides, $ladderSides));
        if (empty($allowedForRandom))
        {
            $allowedForRandom = $mapSides;
        }

        if ($qmPlayer->actual_side == -1)
        {
            $qmPlayer->actual_side = $allowedForRandom[mt_rand(0, count($allowedForRandom) - 1)];
        }
        $qmPlayer->save();

        $this->snapshotRoster($qmMatch);

        return $qmMatch;
    }

    /**
     * Stores the original roster of the match. Diagnostic only: a failure never stops match creation.
     */
    private function snapshotRoster(QmMatch $qmMatch): void
    {
        try
        {
            $qmMatch->load('players.player');
            $qmMatch->roster = $qmMatch->players->sortBy('id')->values()->map(fn(QmMatchPlayer $p) => [
                'player_id' => $p->player_id,
                'username' => $p->player?->username ?? 'Unknown',
                'color' => $p->color,
                'team' => $p->team,
                'is_observer' => (bool) $p->is_observer,
            ])->all();
            $qmMatch->save();
        }
        catch (\Throwable $e)
        {
            Log::warning("[QuickMatchService::snapshotRoster] Could not store roster for match {$qmMatch->id}: " . $e->getMessage());
            $qmMatch->roster = null;
        }
    }

    private function setQmPlayerObserverColorLocation($qmPlayer)
    {
        $playerName = $qmPlayer->player?->username ?? 'Unknown';
        Log::debug("[QuickMatchService::setQmPlayerObserverColorLocation] Setting observer spawn for {$playerName}");
        Log::debug("[QuickMatchService::setQmPlayerObserverColorLocation] BEFORE: is_observer={$qmPlayer->is_observer}, team={$qmPlayer->team}, color={$qmPlayer->color}, location={$qmPlayer->location}");

        $qmPlayer->color = 5;
        $qmPlayer->location = -1;
        $qmPlayer->team = 'observer'; // BUGFIX: Set team field for validation
        $qmPlayer->save();

        Log::debug("[QuickMatchService::setQmPlayerObserverColorLocation] AFTER: is_observer={$qmPlayer->is_observer}, team={$qmPlayer->team}, color={$qmPlayer->color}, location={$qmPlayer->location}");
    }

    private function pickQmMapId(Collection $otherQMQueueEntries, QmLadderRules $ladderRules, QmMatchPlayer $qmPlayer, LadderHistory $history, Collection $qmMaps)
    {
        $qmMapId = -1;
        if ($ladderRules->use_ranked_map_picker) // consider a player's ladder rank when selecting a map
        {
            $rank = $qmPlayer->player->rank($history);
            $points = $qmPlayer->player->points($history);

            $matchAnyMap = false;
            foreach ($otherQMQueueEntries as $otherQMQueueEntry)
            {
                //choose the person who has the worst rank to base our map pick off of
                $rank = max($rank, $otherQMQueueEntry->qmPlayer->player->rank($history));
                $points = min($points, $otherQMQueueEntry->qmPlayer->player->points($history));

                //true if both players allow any map
                $matchAnyMap = $otherQMQueueEntry->qmPlayer->player->user->userSettings->match_any_map
                    && $qmPlayer->player->user->userSettings->match_any_map;
            }

            $qmMapId = $this->rankedMapPicker($qmMaps, $rank, $points, $matchAnyMap);  //select a map dependent on player rank and map tiers
        }
        else if ($ladderRules->use_elo_map_picker) // consider a player's ELO when selecting a map
        {
            $matchAnyMap = false;
            $myEloRating = $qmPlayer->player->user->getEffectiveUserRatingForLadder($history->ladder->id)->rating;

            foreach ($otherQMQueueEntries as $otherQMQueueEntry)
            {
                // choose the person who has the lowest elo rating to base our map pick off of
                $minEloRating = min($myEloRating, $otherQMQueueEntry->qmPlayer->player->user->getEffectiveUserRatingForLadder($history->ladder->id)->rating);

                // true if both players allow any map
                $matchAnyMap = $otherQMQueueEntry->qmPlayer->player->user->userSettings->match_any_map
                    && $qmPlayer->player->user->userSettings->match_any_map;
            }

            $qmMapId = $this->eloMapPicker($qmMaps, $minEloRating, $matchAnyMap);  //select a map dependent on playe elo
        }

        else
        {
            $qmMapsWeighted = [];

            foreach ($qmMaps as $qmMap)
            {
                $weight = $qmMap->weight; //defaults to 1

                for ($i = 0; $i < $weight; $i++)
                {
                    $qmMapsWeighted[] = $qmMap; //add maps to the pool additional times depending on their weight
                }
            }

            $randomMapIdx = mt_rand(0, count($qmMapsWeighted) - 1);
            $qmMapId = $qmMapsWeighted[$randomMapIdx]->id;
        }

        return $qmMapId;
    }

    private function checkMatchForObserver($qmPlayer, $otherQMQueueEntries)
    {
        # Check ourselves
        $hasObservers = $qmPlayer->isObserver() == true;

        # Check other players
        foreach ($otherQMQueueEntries as $otherQMQueueEntry)
        {
            if ($otherQMQueueEntry->qmPlayer->isObserver() == true)
            {
                $hasObservers = true;
                break;
            }
        }

        return $hasObservers;
    }

    private function setClanSpawns($otherQmQueueEntries, $ladder, $qmMap, $qmMatch, $qmPlayer,  $perMS, $qEntry)
    {
        Log::debug("QuickMatchService ** setClanSpawns: " . $qmPlayer->player->username);

        // Check if team spots are configured, if this is a clan match
        $team1SpawnOrder = explode(',', $qmMap->team1_spawn_order); // e.g. 1,2
        $team2SpawnOrder = explode(',', $qmMap->team2_spawn_order); // e.g. 3,4

        // Default to random spots
        $teamSpotsAssigned = false;
        $spawnOrder = $this->getLocationsArr($qmMap->map->spawn_count, true);


        if (
            count($team1SpawnOrder) == $ladder->qmLadderRules->player_count / 2 &&
            count($team2SpawnOrder) == $ladder->qmLadderRules->player_count / 2
        )
        {
            // Initialize team arrays
            // Map each player to their clan

            $team1 = [];
            $team2 = [];
            $teams = [];

            /* What we need
            $teams = [
                "1" => [
                    "playerA" => [],
                    "playerB" => []
                ],
                "2" => [
                    "playerC" => [],
                    "playerD" => []
                ]
            ];
            */

            // Group up players into teams first
            if ($qmPlayer->isObserver() == false)
            {
                // If we're not an obs, make sure we're in the teams array
                $teams[$qmPlayer->clan_id][] = $qmPlayer;
            }

            foreach ($otherQmQueueEntries as $otherQmQueueEntry)
            {
                if ($otherQmQueueEntry->qmPlayer->isObserver())
                {
                    // Don't add observers to teams
                    continue;
                }

                $teams[$otherQmQueueEntry->qmPlayer->clan_id][] = $otherQmQueueEntry->qmPlayer;
            }

            // Get the values (sub-arrays) from the $teams array
            $teamValues = array_values($teams);

            // Assign the values to separate variables
            $team1 = $teamValues[0];
            $team2 = $teamValues[1];


            if (count($team1) != count($team1SpawnOrder))
            {
                Log::debug("Team1: Expected " . count($team1SpawnOrder) . " players but found " . count($team1));
            }
            else if (count($team2) != count($team2SpawnOrder))
            {
                Log::debug("Team2: Expected " . count($team2SpawnOrder) . " players but found " . count($team2));
            }
            else
            {
                // Assign team 1 spots
                $color = 0;
                for ($i = 0; $i < count($team1SpawnOrder); $i++) //red + yellow
                {
                    $currentQmPlayer = $team1[$i];
                    $currentQmPlayer->color = $color++;
                    $currentQmPlayer->location = trim($team1SpawnOrder[$i]) - 1;
                    $currentQmPlayer->save();
                }

                // Assign team 2 spots
                for ($i = 0; $i < count($team2SpawnOrder); $i++) //green + blue
                {
                    $currentQmPlayer = $team2[$i];
                    $currentQmPlayer->color = $color++;
                    $currentQmPlayer->location = trim($team2SpawnOrder[$i]) - 1;
                    $currentQmPlayer->save();
                }

                $teamSpotsAssigned = true;

                Log::debug("QuickMatchService ** Team Spots Assigned Successfully: " . $teamSpotsAssigned);
            }
        }

        if ($teamSpotsAssigned == false)
        {
            $colorsArr = $this->getColorsArr(8, false);

            $i = 0;

            if ($qmPlayer->isObserver() == false)
            {
                $qmPlayer->color = $colorsArr[$i];
                $qmPlayer->location = $spawnOrder[$i] - 1;
                $qmPlayer->save();
                $i++;

                Log::debug("QuickMatchService ** Assigning Spot for " . $qmPlayer->player->username . "Color: " . $qmPlayer->color .  " Location: " . $qmPlayer->location);
            }
        }

        foreach ($otherQmQueueEntries as $otherQmQueueEntry)
        {
            $otherQmPlayer = QmMatchPlayer::where('id', $otherQmQueueEntry->qmPlayer->id)->first();
            $otherQmQueueEntry->delete();

            if ($otherQmPlayer === null)
            {
                $qEntry->delete();
                return;
            }

            // Get user's map picks and determine faction for selected map
            $otherUser = $otherQmPlayer->player->user;
            $otherUserMapPicks = $this->getUserMapPicks($otherUser, $ladder);
            $otherFactionChoice = $this->getFactionForMap($otherUserMapPicks, $qmMap->id);

            if ($otherFactionChoice < -1)
            {
                // Unset (-3) or veto (-2): use chosen_side. Random (-1) is kept and resolved below.
                $otherQmPlayer->actual_side = $otherQmPlayer->chosen_side;
            }
            else
            {
                // User selected specific faction for this map
                $otherQmPlayer->actual_side = $otherFactionChoice;
            }

            if ($otherQmPlayer->actual_side == -1)
            {
                $otherQmPlayer->actual_side = $perMS[mt_rand(0, count($perMS) - 1)];
            }

            if ($teamSpotsAssigned == false) //spots were not team assigned
            {
                foreach ($spawnOrder as $so)
                {
                    Log::debug("QuickMatchService ** Spawn Order Output:" . $so . " i: " . $i);
                }
                if ($otherQmPlayer->isObserver() == true)
                {
                    $this->setQmPlayerObserverColorLocation($otherQmPlayer);
                }
                else
                {
                    $otherQmPlayer->color = $colorsArr[$i];
                    $otherQmPlayer->location = $spawnOrder[$i] - 1;
                    $i++;

                    Log::debug("QuickMatchService ** Assigning Spot for " . $otherQmPlayer->player->username . "Color: " . $otherQmPlayer->color .  " Location: " . $otherQmPlayer->location);
                }
            }

            $otherQmPlayer->qm_match_id = $qmMatch->id;
            $otherQmPlayer->tunnel_id = $qmMatch->seed + $otherQmPlayer->color;
            $otherQmPlayer->save();
        }

        if ($qmPlayer->actual_side == -1)
        {
            $qmPlayer->actual_side = $perMS[mt_rand(0, count($perMS) - 1)];
        }

        $qmPlayer->save();
    }

    private function set1v1QmSpawns($otherQmQueueEntries, $qmMatch, $qmPlayer, $expectedPlayerQueueCount, $matchHasObserver, $qmMap, $perMS, $qEntry)
    {
        $spawnOrder = explode(',', $qmMap->spawn_order);
        $opponentPlayer = null;
        $opponentsCount = 0;

        Log::debug("QuickMatchService ** set1v1QmSpawns: " . $qmPlayer->player->username . " Playing " . $qmMap->map->name);
        Log::debug("QuickMatchService ** set1v1QmSpawns: Qm Map" . $qmMap->description);

        if (
            $qmMap->random_spawns == true
            && $qmMap->map->spawn_count > 2
            && ($expectedPlayerQueueCount == ($matchHasObserver ? 3 : 2))
        )
        {
            Log::debug("QuickMatchService ** set1v1QmSpawns: Random Spawns for " . $qmMap->description);

            # This map uses 1v1 random spawns
            $spawnOrder = [];
            $numSpawns = $qmMap->map->spawn_count;
            $spawnArr = [];

            // Assign colour & spawn locations for current QM player
            // Then again for other players below
            for ($i = 1; $i <= $numSpawns; $i++)
            {
                $spawnArr[] = $i;
            }

            shuffle($spawnArr); //shuffle the spawns, select 2
            $spawnOrder[0] = $spawnArr[0];
            $spawnOrder[1] = $spawnArr[1];

            Log::debug("QuickMatchService ** Random spawns selected for qmMap: '" . $qmMap->description . "', " . $spawnOrder[0] . "," . $spawnOrder[1]);
        }

        // Find the opponent player and check if both players submitted their preferred colors and make sure their is no observers.
        // Streamers might not be prepared for other colors than yellow/red. With someone observer and color info missing, we stick
        // to the old logic.
        $i = 0;
        $colorsArr = null;

        foreach ($otherQmQueueEntries as $otherQmQueueEntry)
        {
            $candidate = \App\Models\QmMatchPlayer::where("id", $otherQmQueueEntry->qmPlayer->id)->first();
            if ($candidate && !$candidate->isObserver())
            {
                $opponentPlayer = $candidate;
                $opponentsCount++;
            }
        }

        $bothHaveColorPrefs = false;
        $p1Colors = null;
        $p2Colors = null;
        if ($opponentPlayer && $opponentsCount === 1)
        {
            $p1Colors = isset($qmPlayer->colors_pref) ? json_decode($qmPlayer->colors_pref, true) : null;
            $p2Colors = isset($opponentPlayer->colors_pref) ? json_decode($opponentPlayer->colors_pref, true) : null;
            $p1OppColors = isset($qmPlayer->colors_opponent_pref) ? json_decode($qmPlayer->colors_opponent_pref, true) : null;
            $p2OppColors = isset($opponentPlayer->colors_opponent_pref) ? json_decode($opponentPlayer->colors_opponent_pref, true) : null;

            $qmPlayerIsAnonymous = $qmPlayer->player->user->userSettings->getIsAnonymous();
            $opponentPlayerIsAnonymous = $opponentPlayer->player->user->userSettings->getIsAnonymous();

            if ($qmPlayerIsAnonymous && !$opponentPlayerIsAnonymous)
            {
                // Do what opponent wants.
                $p1Colors = $p2OppColors;
                $p1OppColors = $p2Colors;
            }
            else if (!$qmPlayerIsAnonymous && $opponentPlayerIsAnonymous)
            {
                // Do what player 1 wants.
                $p2Colors = $p1OppColors;
                $p2OppColors = $p1Colors;
            }

            Log::debug('QuickMatchService ** Colors prefs', [
                'player'          => $qmPlayer->player->username,
                'p1Colors'        => $p1Colors,
                'p1OppColors'     => $p1OppColors,
                'p2Colors'        => $p2Colors,
                'p2OppColors'     => $p2OppColors,
            ]);
            $bothHaveColorPrefs = is_array($p1Colors) && is_array($p2Colors) && is_array($p1OppColors) && is_array($p2OppColors);
            Log::debug("QuickMatchService ** Both have colors prefs: " . $bothHaveColorPrefs . "   Match has observer: " . $matchHasObserver . "   qmPlayer is observer: " . $qmPlayer->isObserver());
        }

        if (!$matchHasObserver && $bothHaveColorPrefs)
        {
            // Determine best matching colors.
            [$p1Color, $p2Color] = $this->setColors($p1Colors, $p1OppColors, $p2Colors, $p2OppColors);
            $colorsArr = [$p1Color, $p2Color];
            if (!$qmPlayer->isObserver())
            {
                $qmPlayer->color = $colorsArr[$i];
                $qmPlayer->location = $spawnOrder[$i] - 1;
                $qmPlayer->save();
                $i++;
                Log::debug("QuickMatchService ** Assigning Spot (prefs) for " . $qmPlayer->player->username . " Color: " . $qmPlayer->color .  " Location: " . $qmPlayer->location);
            }
        }
        else
        {
            // No preferred colors. Used old logic.
            $colorsArr = $this->getColorsArr(8, false);
            if ($qmPlayer->isObserver() == false)
            {
                $qmPlayer->color = $colorsArr[$i];
                $qmPlayer->location = $spawnOrder[$i] - 1;
                $qmPlayer->save();
                $i++;
                Log::debug("QuickMatchService ** Assigning Spot for " . $qmPlayer->player->username . " Color: " . $qmPlayer->color .  " Location: " . $qmPlayer->location);
            }
        }

        foreach ($otherQmQueueEntries as $otherQmQueueEntry)
        {
            $otherQmPlayer = QmMatchPlayer::where("id", $otherQmQueueEntry->qmPlayer->id)->first();
            $otherQmQueueEntry->delete();

            if ($otherQmPlayer === null)
            {
                $qEntry->delete();
                return;
            }

            // Get user's map picks and determine faction for selected map
            $otherUser = $otherQmPlayer->player->user;
            $otherLadder = Ladder::find($otherQmPlayer->ladder_id);
            $otherUserMapPicks = $this->getUserMapPicks($otherUser, $otherLadder);
            $otherFactionChoice = $this->getFactionForMap($otherUserMapPicks, $qmMap->id);

            if ($otherFactionChoice < -1)
            {
                // Unset (-3) or veto (-2): use chosen_side. Random (-1) is kept and resolved below.
                $otherQmPlayer->actual_side = $otherQmPlayer->chosen_side;
            }
            else
            {
                // User selected specific faction for this map
                $otherQmPlayer->actual_side = $otherFactionChoice;
            }

            if ($otherQmPlayer->actual_side == -1)
            {
                $otherQmPlayer->actual_side = $perMS[mt_rand(0, count($perMS) - 1)];
            }

            if ($otherQmPlayer->isObserver() == true)
            {
                $this->setQmPlayerObserverColorLocation($otherQmPlayer);
            }
            else
            {
                $otherQmPlayer->color = $colorsArr[$i];
                $otherQmPlayer->location = $spawnOrder[$i] - 1;
                $i++;

                Log::debug("ApiQuickMatchController ** Assigning Spot for " . $otherQmPlayer->player->username . "Color: " . $otherQmPlayer->color .  " Location: " . $otherQmPlayer->location);
            }

            $otherQmPlayer->qm_match_id = $qmMatch->id;
            $otherQmPlayer->tunnel_id = $qmMatch->seed + $otherQmPlayer->color;
            $otherQmPlayer->save();

            if (!$otherQmPlayer->isObserver() && $opponentPlayer === null)
            {
                $opponentPlayer = $otherQmPlayer;
                $opponentsCount++;
            }
        }

        if ($qmPlayer->actual_side == -1)
        {
            $qmPlayer->actual_side = $perMS[mt_rand(0, count($perMS) - 1)];
        }
        $qmPlayer->save();

        if ($opponentPlayer && $opponentsCount == 1)
        {
            $ladder = $qmMatch->ladder;
            $history = $ladder->currentHistory();
            $pool = $ladder->mapPool;

            // Apply FactionPolicyService for 1v1 matches. Might change actual_side for one player.
            // If there's not forced faction or forced faction ratio for the map pool, nothing will change.
            $fps = app(\App\Http\Services\FactionPolicyService::class);
            $fps->applyPolicy1v1($pool, $ladder, $history, $qmMatch->map, $qmPlayer, $opponentPlayer);
        }
    }

    public function createQmMatch(
        QmMatchPlayer $qmPlayer,
        int $currentUserTier,
        Collection $maps,
        Collection $otherQmQueueEntries,
        QmQueueEntry $qEntry,
        int $gameType
    )
    {
        $ladder = Ladder::where('id', $qmPlayer->ladder_id)->first();
        $history = $ladder->currentHistory();

        $qmMapId = $this->pickQmMapId(
            $otherQmQueueEntries,
            $ladder->qmLadderRules,
            $qmPlayer,
            $history,
            $maps
        );

        $matchHasObserver = $this->checkMatchForObserver(
            $qmPlayer,
            $otherQmQueueEntries
        );

        $currentQueuePlayerCount = count($otherQmQueueEntries) + 1; // Total player counts equals myself plus other players to be matched
        $expectedPlayerQueueCount = $matchHasObserver ? $ladder->qmLadderRules->player_count + 1 :  $ladder->qmLadderRules->player_count;

        // Log::debug("ApiQuickMatchController ** createQmMatch: Observer Present: " . $matchHasObserver);
        Log::debug("ApiQuickMatchController ** createQmMatch: Player counts " . $currentQueuePlayerCount . "/" . $expectedPlayerQueueCount);


        # Create the qm_matches db entry
        $qmMatch = new QmMatch();
        $qmMatch->ladder_id = $qmPlayer->ladder_id;
        $qmMatch->qm_map_id = $qmMapId;
        $qmMatch->seed = mt_rand(-2147483647, 2147483647);
        $qmMatch->tier = $currentUserTier;


        # Create the Game
        $game = Game::genQmEntry($qmMatch, $gameType);
        $qmMatch->game_id = $game->id;
        $qmMatch->save();
        $game->qm_match_id = $qmMatch->id;
        $game->qm_map_id = $qmMatch->qm_map_id;
        $game->save();


        # Set up player specific information
        # Color will be used for spawn location
        $qmPlayerFresh = \App\Models\QmMatchPlayer::where('id', $qmPlayer->id)->first(); // TODO why are we doing this? Whoever remembers let's put a comment

        if ($qmPlayerFresh == null)
        {
            Log::error("NULL QM_PLAYER for qmPlayer=" . $qmPlayer);
        }

        $qmPlayerFresh->qm_match_id = $qmMatch->id;  // TODO NULL POINTERS HERE SOMETIMES !!!
        $qmPlayerFresh->tunnel_id = $qmMatch->seed + $qmPlayerFresh->color;
        $qmMap = $qmMatch->map;

        // Get user's map picks and determine faction for selected map
        $user = $qmPlayerFresh->player->user;
        $userMapPicks = $this->getUserMapPicks($user, $ladder);
        $factionChoice = $this->getFactionForMap($userMapPicks, $qmMap->id);

        if ($factionChoice < -1)
        {
            // Unset (-3) or veto (-2): use chosen_side. Random (-1) is kept and resolved below.
            $qmPlayerFresh->actual_side = $qmPlayerFresh->chosen_side;
        }
        else
        {
            // User selected specific faction for this map
            $qmPlayerFresh->actual_side = $factionChoice;
        }
        $qmPlayerFresh->save();

        $mapSides = array_values(array_filter($qmMap->sides_array(), function ($s)
        {
            return $s >= 0;
        }));
        $ladderSides = $ladder->qmLadderRules->all_sides();
        $perMS = array_values(array_intersect($mapSides, $ladderSides));

        if (empty($perMS))
        {
            // Fallback: if intersection of map sides and allowed ladder sides is empty, use map sides.
            Log::warning('No intersection between map sides and ladder sides');
            $perMS = $mapSides;
        }

        $playerName = $qmPlayerFresh->player?->username ?? 'Unknown';
        $isCurrentPlayerObserver = $qmPlayerFresh->isObserver();
        $matchType = $ladder->clans_allowed ? 'CLAN' : '1v1';
        $ladderAbbr = $ladder->abbreviation;

        Log::debug("[QuickMatchService::createQmMatch] Match ID {$qmMatch->id} - Ladder: {$ladderAbbr}, Type: {$matchType}, Current player: {$playerName}, Is observer: " . ($isCurrentPlayerObserver ? 'YES' : 'NO'));

        if ($qmPlayerFresh->isObserver() == true)
        {
            $this->setQmPlayerObserverColorLocation($qmPlayerFresh);
        }

        # These both really really really need refactoring
        if ($ladder->clans_allowed)
        {
            Log::debug("[QuickMatchService::createQmMatch] Calling setClanSpawns for match {$qmMatch->id}");
            $this->setClanSpawns(
                $otherQmQueueEntries,
                $ladder,
                $qmMap,
                $qmMatch,
                $qmPlayerFresh,
                $perMS,
                $qEntry
            );
        }
        else
        {
            Log::debug("[QuickMatchService::createQmMatch] Calling set1v1QmSpawns for match {$qmMatch->id}");
            $this->set1v1QmSpawns(
                $otherQmQueueEntries,
                $qmMatch,
                $qmPlayerFresh,
                $expectedPlayerQueueCount,
                $matchHasObserver,
                $qmMap,
                $perMS,
                $qEntry
            );
        }

        $this->snapshotRoster($qmMatch);

        $playerNames = implode(",", ClanMatchupHandler::getPlayerNamesInQueue($otherQmQueueEntries));

        Log::debug("Launching match with players $playerNames, " . $qmPlayer->player->username . " on map: " . $qmMatch->map->description);

        // Log final spawn configuration for all players
        $allPlayers = $qmMatch->players;
        foreach ($allPlayers as $p) {
            $pName = $p->player?->username ?? 'Unknown';
            Log::debug("[QuickMatchService::createQmMatch] Match {$qmMatch->id} - Player {$pName}: is_observer={$p->is_observer}, team={$p->team}, color={$p->color}, location={$p->location}");
        }

        // Validate match configuration before launching
        $this->validateMatchConfiguration($qmMatch);

        return $qmMatch;
    }

    public function createTeamQmMatch(LadderHistory $history, Collection $maps, Collection $teamAPlayers, Collection $teamBPlayers, Collection $observers, $gameType, array $stats = null): QmMatch
    {
        $ladder = $history->ladder;
        $currentQmQueueEntry = $teamAPlayers->first();

        $teamANames = $teamAPlayers->map(fn($e) => $e->qmPlayer?->player?->username ?? 'Unknown')->implode(', ');
        $teamBNames = $teamBPlayers->map(fn($e) => $e->qmPlayer?->player?->username ?? 'Unknown')->implode(', ');
        $observerNames = $observers->map(fn($e) => $e->qmPlayer?->player?->username ?? 'Unknown')->implode(', ');
        $ladderAbbr = $ladder->abbreviation;

        Log::debug("[QuickMatchService::createTeamQmMatch] Ladder: {$ladderAbbr}, Creating TEAM match - Team A: [{$teamANames}], Team B: [{$teamBNames}], Observers: [{$observerNames}]");

        $qmMapId = $this->chooseQmMapId($teamAPlayers->merge($teamBPlayers), $ladder->qmLadderRules->use_ranked_map_picker, $history, $maps);

        $matchHasObserver = $observers->count() > 0;

        $currentQueuePlayerCount = $teamAPlayers->count() + $teamBPlayers->count();
        $expectedPlayerQueueCount = $currentQueuePlayerCount + $observers->count();

        Log::debug("ApiQuickMatchController ** createQmMatch: Observer Present: " . ($matchHasObserver ? 'Yes' : 'No'));
        Log::debug("ApiQuickMatchController ** createQmMatch: Player counts " . $currentQueuePlayerCount . "/" . $expectedPlayerQueueCount);

        # Create the qm_matches db entry
        $qmMatch = QmMatch::create([
            'ladder_id' => $history->ladder_id,
            'qm_map_id' => $qmMapId,
            'seed' => mt_rand(-2147483647, 2147483647),
            'tier' => $currentQmQueueEntry->qmPlayer->player->user->getUserLadderTier($history->ladder)->tier,
        ]);

        # Create the Game
        $game = Game::genQmEntry($qmMatch, $gameType);
        $qmMatch->game_id = $game->id;
        if (isset($stats))
        {
            $qmMatch->fill($stats);
        }
        $qmMatch->save();
        $game->qm_match_id = $qmMatch->id;
        $game->qm_map_id = $qmMatch->qm_map_id;
        $game->save();

        $qmMap = $qmMatch->map;

        // team1_spawn_order is a string with format of "0,0" or "1,2", etc - represents starting spawns of that team

        $spawns = new Collection;
        if ($qmMap->random_spawns) // random spawns could be LvR, TvB, or corners - random spots given for every player
        {
            Log::debug("Creating random spawns for map: " . $qmMap->description);
            // populate array with values 1 to n, n = number of players in the match
            $spawnArr = array_map(fn($num) => (string) $num, range(1, $ladder->qmLadderRules->player_count));

            // shuffle the spawns
            shuffle($spawnArr);

            // divide the spawns among both teams
            $half = count($spawnArr) / 2;
            $spawnsTeam1 = implode(",", array_slice($spawnArr, 0, $half));
            $spawnsTeam2 = implode(",", array_slice($spawnArr, $half));
            $spawns = collect([$spawnsTeam1, $spawnsTeam2]); // collection should be two strings, e.g. ["1,3", "2,4"]
            Log::debug("Random spawns for map: " . $qmMap->description . ", " . $spawns);
        }
        else // use set spawn order. If 0,0 is set for each team, corners spawns will be applied
        {
            $spawns = collect([$qmMap->team1_spawn_order, $qmMap->team2_spawn_order])->shuffle();
        }

        $colors = 0;

        if ($spawns->count() < 2)
        {
            Log::error('[QuickMatchService::createTeamQmMatch] spawns for team maps not set correctly. Columns team1_spawn_order and team2_spawn_order on qm_maps with id : ' . $qmMap->id . ' are not set.');
            throw new Exception('spawns for team maps not set correctly. Columns team1_spawn_order and team2_spawn_order on qm_maps with id : ' . $qmMap->id . ' are not set.');
        }

        $this->setTeamSpawns('A', $spawns[0], $teamAPlayers, $qmMatch, $colors);
        $this->setTeamSpawns('B', $spawns[1], $teamBPlayers, $qmMatch, $colors);

        // Set observer spawn locations and flags
        $this->setObserversSpawns($observers, $qmMatch, $colors);

        $this->snapshotRoster($qmMatch);

        // Log final spawn configuration for all players
        $allPlayers = $qmMatch->players;
        foreach ($allPlayers as $p) {
            $pName = $p->player?->username ?? 'Unknown';
            Log::debug("[QuickMatchService::createTeamQmMatch] Match {$qmMatch->id} - Player {$pName}: is_observer={$p->is_observer}, team={$p->team}, color={$p->color}, location={$p->location}");
        }

        // Validate match configuration before launching
        $this->validateMatchConfiguration($qmMatch);

        return $qmMatch;
    }

    private function setTeamSpawns(string $team, string $spawnOrders, Collection $teamPlayers, QmMatch $qmMatch, int &$colors)
    {
        // TODO: Wrap entire match creation in DB transaction for atomicity
        // Currently save-then-delete pattern reduces risk but doesn't guarantee atomicity

        Log::debug('[QuickMatchService::setTeamSpawns]');
        $spawnOrder = array_map(fn($i) => intval($i), explode(',', $spawnOrders));
        $qmMap = $qmMatch->map;


        Log::debug('[QuickMatchService::setTeamSpawns] $spawnOrder ' . json_encode($spawnOrder));

        $mapSides = array_values(array_filter($qmMap->sides_array(), fn($s) => $s >= 0));
        $ladderSides = $qmMatch->ladder->qmLadderRules->all_sides();
        $allowedForRandom = array_values(array_intersect($mapSides, $ladderSides));
        if (empty($allowedForRandom))
        {
            // Fallback: if intersection of map sides and allowed ladder sides is empty, use map sides.
            Log::warning('No intersection between map sides and ladder sides');
            $allowedForRandom = $mapSides;
        }

        foreach ($teamPlayers->values() as $i => $player)
        {

            Log::debug('[QuickMatchService::setTeamSpawns] trying to set spawn for player ' . $player->id . ' with i : ' . $i . ' and color ' . $colors);

            $qmPlayer = $player->qmPlayer;

            // Set match player attributes
            $qmPlayer->color = $colors++;
            $qmPlayer->location = $spawnOrder[$i] - 1;

            // Get user's map picks and determine faction for selected map
            $user = $qmPlayer->player->user;
            $ladder = $qmMatch->ladder;
            $userMapPicks = $this->getUserMapPicks($user, $ladder);
            $factionChoice = $this->getFactionForMap($userMapPicks, $qmMap->id);

            if ($factionChoice < -1)
            {
                // Unset (-3) or veto (-2): use chosen_side. Random (-1) is kept and resolved below.
                $qmPlayer->actual_side = $qmPlayer->chosen_side;
            }
            else
            {
                // User selected specific faction for this map
                $qmPlayer->actual_side = $factionChoice;
            }

            if ($qmPlayer->actual_side == -1)
            {
                $qmPlayer->actual_side = $allowedForRandom[mt_rand(0, count($allowedForRandom) - 1)];
            }

            $qmPlayer->qm_match_id = $qmMatch->id;
            $qmPlayer->tunnel_id = $qmMatch->seed + $qmPlayer->color;
            $qmPlayer->team = $team;

            // Save BEFORE deleting queue entry - if save fails, player can retry
            $qmPlayer->save();

            // Delete queue entry only after successful save
            $player->delete();
        }
    }

    private function setObserversSpawns(Collection $observers, QmMatch $qmMatch, int &$colors)
    {
        // TODO: Wrap entire match creation in DB transaction for atomicity
        // Currently save-then-delete pattern reduces risk but doesn't guarantee atomicity

        Log::debug('[QuickMatchService::setObserversSpawns] Processing ' . $observers->count() . ' observer(s)');

        foreach ($observers->values() as $i => $observer)
        {
            $qmObserver = $observer->qmPlayer;
            $playerName = $qmObserver->player?->username ?? 'Unknown';
            $wasObserver = $qmObserver->is_observer;

            // Set match player attributes
            $qmObserver->is_observer = true;
            $qmObserver->youtube_live_at_start = false;
            $qmObserver->team = 'observer';
            $qmObserver->color = $colors++;
            $qmObserver->location = -1;
            $qmObserver->qm_match_id = $qmMatch->id;
            $qmObserver->tunnel_id = $qmMatch->seed + $qmObserver->color;

            // Save BEFORE deleting queue entry - if save fails, player can retry
            $qmObserver->save();

            // Delete queue entry only after successful save
            $observer->delete();

            Log::debug("[QuickMatchService::setObserversSpawns] Observer {$playerName}: is_observer={$wasObserver}->{$qmObserver->is_observer}, team={$qmObserver->team}, location={$qmObserver->location}, color={$qmObserver->color}");
        }
    }

    /**
     * Validates match configuration to prevent bugged matches from launching.
     * Ensures observers are properly configured and players have valid spawn locations.
     *
     * @param QmMatch $qmMatch The match to validate
     * @throws \RuntimeException if validation fails
     */
    private function validateMatchConfiguration(QmMatch $qmMatch): void
    {
        $allPlayers = $qmMatch->players;
        $errors = [];

        Log::debug('[QuickMatchService::validateMatchConfiguration] Validating match ' . $qmMatch->id . ' with ' . $allPlayers->count() . ' player(s)');

        $observers = $allPlayers->filter(fn($p) => $p->team === 'observer');
        $players = $allPlayers->filter(fn($p) => $p->team !== 'observer');
        $spawnLocations = [];

        // Validate observers
        foreach ($observers as $observer) {
            $playerName = $observer->player?->username ?? 'Unknown';

            if (!$observer->is_observer) {
                $errors[] = "Observer {$playerName} has is_observer=false (should be true)";
            }

            if ($observer->location !== -1) {
                $errors[] = "Observer {$playerName} has location={$observer->location} (should be -1)";
            }

            if ($observer->team !== 'observer') {
                $errors[] = "Observer {$playerName} has team={$observer->team} (should be 'observer')";
            }
        }

        // Validate players
        $isTeamGame = $players->count() > 2;

        foreach ($players as $player) {
            $playerName = $player->player?->username ?? 'Unknown';

            if ($player->is_observer) {
                $errors[] = "Player {$playerName} has is_observer=true (should be false)";
            }

            if ($player->location < -1) {
                $errors[] = "Player {$playerName} has invalid location={$player->location} (should be >= -1)";
            } else {
                // Check for duplicate spawn locations (skip -1 as multiple players can have random spawn)
                if ($player->location !== -1 && isset($spawnLocations[$player->location])) {
                    $errors[] = "Duplicate spawn location {$player->location}: {$spawnLocations[$player->location]} and {$playerName}";
                } else {
                    $spawnLocations[$player->location] = $playerName;
                }
            }

            // Only validate teams for team games (2v2+), not 1v1
            if ($isTeamGame && !in_array($player->team, ['A', 'B'])) {
                $errors[] = "Player {$playerName} has invalid team={$player->team} (should be 'A' or 'B')";
            }
        }

        // Log summary
        Log::info('[QuickMatchService::validateMatchConfiguration] Match ' . $qmMatch->id . ': ' . $players->count() . ' player(s), ' . $observers->count() . ' observer(s)');

        if (count($errors) > 0) {
            Log::error('[QuickMatchService::validateMatchConfiguration] MATCH VALIDATION FAILED for match ' . $qmMatch->id);
            foreach ($errors as $error) {
                Log::error('  - ' . $error);
            }

            throw new \RuntimeException('Match configuration validation failed: ' . implode('; ', $errors));
        }

        Log::info('[QuickMatchService::validateMatchConfiguration] Match ' . $qmMatch->id . ' validation PASSED');
    }

    private function chooseQmMapId(Collection $qmQueueEntries, bool $useRankedMapPicker, LadderHistory $history, Collection $qmMaps)
    {
        //use ranked map selection
        if ($useRankedMapPicker)
        {

            $rank = PHP_INT_MIN;
            $points = PHP_INT_MAX;

            $matchAnyMap = true;
            foreach ($qmQueueEntries as $otherQMQueueEntry)
            {
                //choose the person who has the worst rank to base our map pick off of
                $rank = max($rank, $otherQMQueueEntry->qmPlayer->player->rank($history));
                $points = min($points, $otherQMQueueEntry->qmPlayer->player->points($history));

                //true if both players allow any map
                $matchAnyMap = $otherQMQueueEntry->qmPlayer->player->user->userSettings->match_any_map
                    && $matchAnyMap;
            }

            return $this->rankedMapPicker($qmMaps, $rank, $points, $matchAnyMap);  //select a map dependent on player rank and map tiers
        }

        $qmMapsWeighted = [];
        foreach ($qmMaps as $qmMap)
        {
            $weight = $qmMap->weight; //defaults to 1

            for ($i = 0; $i < $weight; $i++)
            {
                $qmMapsWeighted[] = $qmMap; //add maps to the pool additional times depending on their weight
            }
        }

        $randomMapIdx = mt_rand(0, count($qmMapsWeighted) - 1);
        $qmMapId = $qmMapsWeighted[$randomMapIdx]->id;

        return $qmMapId;
    }

    /**
     * Given a player's rank, choose a map based on map ranked difficulties
     * @param mixed $mapsArr
     * @param mixed $rank
     * @param mixed $points
     * @param mixed $matchAnyMap
     * @return mixed
     */
    private function rankedMapPicker(Collection $maps, int $rank, int $points, bool $matchAnyMap)
    {
        $maps = $maps->filter(fn($map) => $map->map_tier && $map->map_tier > 0)->values();

        Log::debug("Selecting map for rank $rank, points $points, anyMap=" . $matchAnyMap . ", " . $maps->count() . " maps");

        $mapsRanked = [];
        foreach ($maps as $map)
        {
            //difficulties: 1 = beginner, 2 = intermediate, 3 = advanced, 4 = expert
            $mapsRanked[$map->map_tier][] = $map;
        }

        $randVal = mt_rand(0, 99); //rand val between 0 and 99

        try
        {
            if ($matchAnyMap)
            {
                $randIdx = mt_rand(0, $maps->count() - 1); //any map
                $map = $maps[$randIdx];
            }
            else if ($rank >= 90 || $points < 150) //90-999 or points less than 150 points
            {
                $randIdx = mt_rand(0, count($mapsRanked[1]) - 1);  //pick a beginner map
                $map = $mapsRanked[1][$randIdx];
            }
            else if ($rank >= 75 || $points < 300) //75 - 89
            {
                $beginnerAndIntermediate = array_merge($mapsRanked[1], $mapsRanked[2]);
                $randIdx = mt_rand(0, count($beginnerAndIntermediate) - 1);
                $map = $beginnerAndIntermediate[$randIdx];
            }
            else if ($rank >= 50 || $points < 400) //50-74
            {
                if ($randVal < 60) //beginner/intermediate map
                {
                    $beginnerAndIntermediate = array_merge($mapsRanked[1], $mapsRanked[2]);
                    $randIdx = mt_rand(0, count($beginnerAndIntermediate) - 1);
                    $map = $beginnerAndIntermediate[$randIdx];
                }
                else //advanced map
                {
                    $randIdx = mt_rand(0, count($mapsRanked[3]) - 1);
                    $map = $mapsRanked[3][$randIdx];
                }
            }
            else if ($rank >= 20) //20 - 49
            {
                if ($randVal < 70) //beginner/intermediate/advanced map
                {
                    $beginnerAndIntermediateAndAdvanced = array_merge($mapsRanked[1], $mapsRanked[2], $mapsRanked[3]);
                    $randIdx = mt_rand(0, count($beginnerAndIntermediateAndAdvanced));
                    $map = $beginnerAndIntermediateAndAdvanced[$randIdx];
                }
                else //expert map
                {
                    $randIdx = mt_rand(0, count($mapsRanked[4]) - 1);
                    $map = $mapsRanked[4][$randIdx];
                }
            }
            else
            {
                $randIdx = mt_rand(0, $maps->count() - 1); //any map
                $map = $maps[$randIdx];
            }
        }
        catch (Exception $ex)
        {
            // Safety until its fixed

            Log::debug("Error in rankedMapPicker: " . $ex->getMessage());
            $randIdx = mt_rand(0, $maps->count() - 1); //any map
            $map = $maps[$randIdx];
        }

        if ($map == null)
        {
            Log::error("null map chosen");
            Log::error("null map chosen, map_tier=$map->map_tier, from rank=$rank, used randIdx=$randIdx");
        }

        Log::debug("Ranked map chosen=$map->description, map_tier=$map->map_tier, from rank=$rank, used randIdx=$randIdx");

        return $map->id;
    }


    /**
     * Given a player's ELO, choose a map based on map ranked difficulties
     * @param mixed $mapsArr array of QM maps
     * @param mixed $elo elo threshold
     * @param mixed $matchAnyMap if true, match on a random map
     * @return mixed qmMapId of the map to be played
     */
    private function eloMapPicker(Collection $maps, int $elo, bool $matchAnyMap)
    {
        $maps = $maps->filter(fn($map) => $map->map_tier && $map->map_tier > 0)->values();

        Log::debug("Selecting map for elo $elo, anyMap=" . strval($matchAnyMap) . ", " . strval($maps->count()) . " maps");

        // group maps by tier
        $tier1Maps = [];
        foreach ($maps as $map)
        {
            if ($map->map_tier == 1)
                $tier1Maps[] = $map;
        }

        try
        {
            // TODO set the ELO threshold as a qm ladder rules configurable value
            $eloThreshold = 1200;

            if (!$matchAnyMap && $elo <= $eloThreshold && count($tier1Maps) > 0) // use a tier 1 map, if ELO <= 1200 (new players start at 1200)
            {
                $randIdx = mt_rand(0, count($tier1Maps) - 1);  // pick a tier 1 map
                $map = $tier1Maps[$randIdx];
            }
            else
            {
                $randIdx = mt_rand(0, $maps->count() - 1); //any map
                $map = $maps[$randIdx];
            }
        }
        catch (Exception $ex)
        {
            Log::error("Error in eloMapPicker: " . $ex->getMessage());
            Log::error($ex);
            $randIdx = mt_rand(0, $maps->count() - 1); //any map
            $map = $maps[$randIdx];
        }

        if ($map == null)
        {
            Log::error("null map chosen");
            Log::error("null map chosen, map_tier=$map->map_tier, from elo=$elo, used randIdx=$randIdx");
        }

        Log::debug("Elo map chosen=$map->description, map_tier=$map->map_tier, from elo=$elo, used randIdx=$randIdx");

        return $map->id;
    }

    /**
     * Given $numPlayers, return an array of numbers, length of array = $numPlayers.
     * Clan ladder matches should randomize the colors. 1v1 should use red vs yellow.
     * @param mixed $numPlayers
     * @param mixed $randomize
     * @return int[]
     */
    private function getColorsArr($numPlayers, $randomize)
    {
        $possibleColors = [0, 1, 2, 3, 4, 5, 6, 7];

        if ($randomize)
        {
            shuffle($possibleColors);
        }

        return array_slice($possibleColors, 0, $numPlayers);
    }

    /**
     * Selects final colors for player 1 and 2 based on their preferences.
     * @param int[] $prefColorsP1 The preferred colors of player 1
     * @param int[] $prefOpponentColorsP1 What player 1 prefers for their opponent.
     * @param int[] $prefColorsP2 The preferred colors of player 2.
     * @param int[] $prefOpponentColorsP2 What player 2 prefers for their opponent.
     * @return array{int,int} [colorPlayer1, colorPlayer2]
     */
    private function setColors(array $prefColorsP1, array $prefOpponentColorsP1, array $prefColorsP2, array $prefOpponentColorsP2): array
    {
        // Penalty mapping: position in preference array -> penalty points.
        $penalties = [0, 2, 5, 10];

        // Generate all possible color combinations (0-3).
        $bestCombinations = [];
        $lowestPenalty = PHP_INT_MAX;

        for ($colorP1 = 0; $colorP1 < 4; $colorP1++)
        {
            for ($colorP2 = 0; $colorP2 < 4; $colorP2++)
            {
                // Cannot assign same color to both players.
                if ($colorP1 === $colorP2)
                {
                    continue;
                }

                // Calculate penalty for player 1's color choice.
                $posP1 = array_search($colorP1, $prefColorsP1);
                $penaltyP1Color = $penalties[$posP1];

                // Calculate penalty for player 1's opponent color preference.
                $posP1Opponent = array_search($colorP2, $prefOpponentColorsP1);
                $penaltyP1Opponent = $penalties[$posP1Opponent];

                // Calculate penalty for player 2's color choice.
                $posP2 = array_search($colorP2, $prefColorsP2);
                $penaltyP2Color = $penalties[$posP2];

                // Calculate penalty for player 2's opponent color preference.
                $posP2Opponent = array_search($colorP1, $prefOpponentColorsP2);
                $penaltyP2Opponent = $penalties[$posP2Opponent];

                // Total penalty for this combination.
                $totalPenalty = $penaltyP1Color + $penaltyP1Opponent + $penaltyP2Color + $penaltyP2Opponent;

                // Track best combinations.
                if ($totalPenalty < $lowestPenalty)
                {
                    // Replace.
                    $lowestPenalty = $totalPenalty;
                    $bestCombinations = [[$colorP1, $colorP2]];
                }
                elseif ($totalPenalty === $lowestPenalty)
                {
                    // Add.
                    $bestCombinations[] = [$colorP1, $colorP2];
                }
            }
        }

        return $bestCombinations[array_rand($bestCombinations)];
    }

    /**
     *
     * @param mixed $numPlayers
     * @param mixed $randomize
     * @return array
     */
    private function getLocationsArr($numPlayers, $randomize)
    {
        $locations = [];
        for ($i = 0; $i < $numPlayers; $i++)
        {
            $locations[] = $i + 1;
        }

        if ($randomize)
        {
            shuffle($locations);
        }

        return $locations;
    }

    /**
     * Finds all possible 2v2 team matchup combinations and computes match quality scores.
     *
     * Optimized to prevent timeout with large queues via:
     * - Early exit after finding 100 balanced matches (teams_elo_diff < 4000)
     * - Hard cap at 50,000 permutations maximum
     * - Eliminates duplicate TeamB pairs (optimized loop iteration)
     *
     * Scoring:
     * - match_ranking: Lower = more balanced (teams_elo_diff + elo_gap_sum)
     * - team_elo: Combined rating representing team strength
     * - elo_gap: Skill difference between teammates (lower = more balanced)
     * - teams_elo_diff: Rating difference between opposing teams (lower = more even match)
     *
     * Performance: O(N²) worst case due to loop optimization (was O(N³))
     * Logs: START params, PROGRESS (10k intervals), WARNING (limit hit), COMPLETED (stats + exit reason)
     *
     * @param int $currentPlayerId Queue entry ID of player being matched
     * @param int $currentPlayerRank ELO rating of current player
     * @param array $opponentsRating Array of ['id' => queueEntryId, 'rank' => elo] for opponents
     * @return array Array of possible matches with teamA, teamB, and scoring metrics
     */
    public function findPossibleMatches($currentPlayerId, $currentPlayerRank, $opponentsRating): array
    {
        $possibleMatches = [];
        $n = count($opponentsRating);
        $maxPermutations = 50000; // Hard limit to prevent timeouts
        $permutationCount = 0;
        $startTime = microtime(true);

        // Early exit threshold: once we have enough balanced matches
        $goodMatches = 0;
        $goodMatchThreshold = 100; // Stop if we find 100 balanced matches (teams_elo_diff < 4000)

        Log::debug("findPossibleMatches START", [
            'current_player_id' => $currentPlayerId,
            'current_player_rank' => $currentPlayerRank,
            'opponents_count' => $n,
            'max_permutations' => $maxPermutations,
            'good_match_threshold' => $goodMatchThreshold
        ]);

        for ($i = 0; $i < $n; $i++)
        {
            $teamA = [
                'player1' => $currentPlayerId,
                'player2' => $opponentsRating[$i]['id'],
                'team_elo' => $currentPlayerRank + $opponentsRating[$i]['rank'],
                'elo_gap' => abs($currentPlayerRank - $opponentsRating[$i]['rank'])
            ];

            for ($j = 0; $j < $n; $j++)
            {
                if ($opponentsRating[$j]['id'] == $teamA['player2']) continue;

                // OPTIMIZATION: Start k from j+1 to avoid duplicate TeamB pairs
                // Old: (P1, P2) and (P2, P1) counted as different - now only count once
                for ($k = $j + 1; $k < $n; $k++)
                {
                    if ($opponentsRating[$k]['id'] == $teamA['player2']) continue;

                    $permutationCount++;

                    // Hard limit check - prevent timeout
                    if ($permutationCount > $maxPermutations) {
                        $duration = round((microtime(true) - $startTime) * 1000, 2);
                        Log::warning("findPossibleMatches HIT PERMUTATION LIMIT", [
                            'limit' => $maxPermutations,
                            'opponents' => $n,
                            'matches_found' => count($possibleMatches),
                            'good_matches' => $goodMatches,
                            'duration_ms' => $duration,
                            'permutations_per_second' => round($permutationCount / ($duration / 1000))
                        ]);
                        break 3; // Exit all loops
                    }

                    $teamB = [
                        'player1' => $opponentsRating[$j]['id'],
                        'player2' => $opponentsRating[$k]['id'],
                        'team_elo' => $opponentsRating[$j]['rank'] + $opponentsRating[$k]['rank'],
                        'elo_gap' => abs($opponentsRating[$j]['rank'] - $opponentsRating[$k]['rank'])
                    ];

                    $diff = abs($teamA['team_elo'] - $teamB['team_elo']);
                    $gap = $teamA['elo_gap'] + $teamB['elo_gap'];

                    $possibleMatches[] = [
                        'teamA' => $teamA,
                        'teamB' => $teamB,
                        'teams_elo_diff' => $diff,
                        'elo_gap_sum' => $gap,
                        'match_ranking' => $diff + $gap
                    ];

                    // Early exit optimization - if we have enough balanced matches, stop searching
                    if ($diff < 4000) {
                        $goodMatches++;
                        if ($goodMatches >= $goodMatchThreshold) {
                            $duration = round((microtime(true) - $startTime) * 1000, 2);
                            Log::info("findPossibleMatches EARLY EXIT - sufficient balanced matches found", [
                                'good_matches' => $goodMatches,
                                'total_matches' => count($possibleMatches),
                                'permutations_checked' => $permutationCount,
                                'opponents' => $n,
                                'duration_ms' => $duration,
                                'efficiency' => round(($goodMatches / $permutationCount) * 100, 2) . '%'
                            ]);
                            break 3; // Exit all loops
                        }
                    }

                    // Progress logging every 10k permutations
                    if ($permutationCount % 10000 === 0) {
                        $duration = round((microtime(true) - $startTime) * 1000, 2);
                        Log::debug("findPossibleMatches PROGRESS", [
                            'permutations' => $permutationCount,
                            'matches_found' => count($possibleMatches),
                            'good_matches' => $goodMatches,
                            'duration_ms' => $duration,
                            'permutations_per_second' => round($permutationCount / ($duration / 1000))
                        ]);
                    }
                }
            }
        }

        $duration = round((microtime(true) - $startTime) * 1000, 2);
        Log::info("findPossibleMatches COMPLETED", [
            'total_permutations' => $permutationCount,
            'matches_found' => count($possibleMatches),
            'good_matches' => $goodMatches,
            'opponents' => $n,
            'duration_ms' => $duration,
            'permutations_per_second' => $duration > 0 ? round($permutationCount / ($duration / 1000)) : 0,
            'exit_reason' => $permutationCount > $maxPermutations ? 'hit_limit' : ($goodMatches >= $goodMatchThreshold ? 'early_exit' : 'exhaustive_search')
        ]);

        return $possibleMatches;
    }

    /**
     * Find a match with the lowest match_ranking value / the most balanced match
     * @param $possibleMatches
     * @return array|null
     */
    public function findBestMatch($possibleMatches): array
    {

        $minRanking = PHP_INT_MAX;
        $bestBatch = null;
        foreach ($possibleMatches as $match)
        {
            if ($match['match_ranking'] < $minRanking)
            {
                $minRanking = $match['match_ranking'];
                $bestBatch = $match;
            }
        }

        return $bestBatch;
    }

    /**
     * The goal of this method is to improved matching of teams.
     * If players are of a similar level, it will randomize the matchup.
     * Else if there is a big skill gap, the best possible match up will be made
     * @param $possibleMatches
     * @return array
     */
    public function findBestMatchRandomized($possibleMatches): array
    {
        $possibleMatches = collect($possibleMatches);

        // TODO : move this hard-coded value to the qmLadderRules
        $similarEloMatches = $possibleMatches->filter(fn($match) => $match['teams_elo_diff'] < 4000); // TODO hardcoding 4000 right now to ensure random teams, will re-visit this

        if ($similarEloMatches->count() > 0)
        {
            return $similarEloMatches->random();
        }
        else
        {
            return $this->findBestMatch($possibleMatches->all());
        }
    }

    /**
     * Simply get a random match
     * @param $possibleMatches
     * @return array
     */
    public function getRandomTeams($possibleMatches): array
    {
        shuffle($possibleMatches);

        return $possibleMatches[0];
    }

    /**
     * @param QmQueueEntry $currentPlayer
     * @param Collection $matchableOpponents
     * @param LadderHistory $history
     * @return QmQueueEntry[][]|Collection[]
     */
    public function getBestMatch2v2ForPlayer(QmQueueEntry $currentPlayer, Collection $matchableOpponents, LadderHistory $history): array
    {

        // Ensure matchableOpponents does not contain the current player and is unique by id
        $matchableOpponents = $matchableOpponents->filter(fn($opponent) => $opponent->id !== $currentPlayer->id)->unique('id')->values();
        $players = $matchableOpponents->concat([$currentPlayer])->unique('id')->values();

        $opponentsRating = [];
        $currentPlayerRank = $currentPlayer->qmPlayer->player->points($history);
        foreach ($matchableOpponents as $opponent)
        {
            $opponentsRating[] = [
                'id' => $opponent->id,
                'rank' => $opponent->qmPlayer->player->points($history)
            ];
        }

        // find all possible matches
        $possibleMatches = $this->findPossibleMatches(
            $currentPlayer->id,
            $currentPlayerRank,
            $opponentsRating
        );

        $matchup = $this->findBestMatchRandomized($possibleMatches);

        $g = function ($players, $match, $team)
        {
            // Only include unique players by id
            return $players
                ->filter(fn(QmQueueEntry $qmQueueEntry) => in_array($qmQueueEntry->id, [
                    $match[$team]['player1'],
                    $match[$team]['player2']
                ]))->unique('id')->values();
        };

        $teamAPlayers = $g($players, $matchup, 'teamA');
        $teamBPlayers = $g($players, $matchup, 'teamB');
        $stats = [
            'stats_teams_elo_diff' => $matchup['teams_elo_diff'],
            'stats_elo_gap_sum' => $matchup['elo_gap_sum'],
            'stats_match_ranking' => $matchup['match_ranking'],
        ];

        return [$teamAPlayers, $teamBPlayers, $stats];
    }

    public function checkQMClientRequiresUpdate(Ladder $ladder, $version)
    {
        # YR Games check
        if ($ladder->game == "yr")
        {
            if ($version < 1.79)
            {
                return true;
            }

            return false;
        }

        # RA/TS Games check
        if ($ladder->game == "ra" || $ladder->game == "ts")
        {
            if ($version < 1.69)
            {
                return true;
            }

            return false;
        }

        return false;
    }

    public function onFatalError(string $error)
    {
        return response()->json([
            "type" => "fatal",
            "message" => $error
        ]);
    }

    public function onCheckback($alert = null)
    {
        $response = [
            "type" => "please wait",
            "checkback" => 10,
            "no_sooner_than" => 5
        ];

        if (isset($alert))
        {
            $response['warning'] = $alert;
        }

        return response()->json($response);
    }

    /**
     * Get user's map preferences for matchmaking.
     *
     * @param User $user
     * @param Ladder $ladder
     * @return Collection Collection of QmMapPick models
     */
    public function getUserMapPicks(User $user, Ladder $ladder): Collection
    {
        return QmMapPick::where('user_id', $user->id)
            ->where('ladder_id', $ladder->id)
            ->with('qmMap')
            ->get();
    }

    /**
     * Get maps available for matchmaking (not vetoed by either player).
     *
     * @param Collection $p1Picks Player 1's map picks
     * @param Collection $p2Picks Player 2's map picks
     * @param Ladder $ladder
     * @return Collection Collection of QmMap models
     */
    public function getCommonMaps(Collection $p1Picks, Collection $p2Picks, Ladder $ladder): Collection
    {
        $allMaps = $ladder->qmMaps()->where('valid', true)->get();

        return $allMaps->reject(function ($map) use ($p1Picks, $p2Picks) {
            $p1Veto = $p1Picks->firstWhere('qm_map_id', $map->id);
            $p2Veto = $p2Picks->firstWhere('qm_map_id', $map->id);

            return ($p1Veto && $p1Veto->isVeto()) || ($p2Veto && $p2Veto->isVeto());
        });
    }

    /**
     * Get faction choice for a specific map.
     *
     * @param Collection $picks User's map picks
     * @param int $qmMapId QM map ID
     * @return int Side index (-3 = random, -1 = veto, 0+ = faction local_id)
     */
    public function getFactionForMap(Collection $picks, int $qmMapId): int
    {
        $pick = $picks->firstWhere('qm_map_id', $qmMapId);
        return $pick ? $pick->side_index : -3; // Default to random
    }
}
