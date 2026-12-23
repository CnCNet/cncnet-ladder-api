<?php

namespace App\Extensions\Qm\Matchup;

use App\Http\Services\TeamMapTierUnlockService;
use App\Models\Game;
use App\Models\Ladder;
use App\Models\QmQueueEntry;
use App\Models\QmQueueSession;
use App\Models\QmLadderRules;
use App\Models\UserRating;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class TeamMatchupHandler extends BaseMatchupHandler
{
    /** Ladder ELO by user id. A handler lives for one matchmaking run. */
    private array $ladderRatings = [];

    /** Why the last point range search came up empty. */
    private string $rangeRejection = QmQueueSession::REASON_POINTS_GAP;

    /** Opponents within points range that the restricted ELO range turned down. */
    private int $restrictedRejections = 0;

    private bool $groupRejectedByRange = false;

    public function matchup(): void
    {
        $ladder = $this->history->ladder;
        $ladderRules = $ladder->qmLadderRules;
        $playerInQueue = $this->qmPlayer?->player?->username; // Null-safe evaluation

        // Check if current player is an observer
        if ($this->qmPlayer->isObserver())
        {
            Log::debug("TeamMatchup ** {$playerInQueue} is an observer, skipping matchup process. Will be added to match when other players form one.");
            return;
        }

        // Fetch all other players in the queue and exclude current player
        $opponents = $this->quickMatchService->fetchQmQueueEntry($this->history, $this->qmQueueEntry)
            ->filter(function($entry) {
                return $entry->id !== $this->qmQueueEntry->id;
            })->values();

        $totalInQueue = $opponents->count() + 1;
        $timeInQueue = $this->qmQueueEntry->secondsinQueue();
        $waitTimeBonus = $timeInQueue * $ladderRules->points_per_second;
        $effectiveRange = $ladderRules->max_points_difference + $waitTimeBonus;

        Log::info("=== TeamMatchup START for {$playerInQueue} ===");
        Log::info("  Player: {$playerInQueue} | Points: {$this->qmQueueEntry->points} | Ladder: {$ladder->abbreviation}");
        Log::info("  Time in queue: {$timeInQueue}s | Wait bonus: +{$waitTimeBonus} pts | Effective range: {$effectiveRange} pts");
        Log::info("  Total players in queue: {$totalInQueue} (including {$playerInQueue})");

        $allPlayerNames = $opponents->map(function($e) {
            $name = $e->qmPlayer?->player?->username ?? 'Unknown';
            // Add mode indicator
            if ($e->qmPlayer) {
                if ($e->qmPlayer->isObserver()) {
                    $name .= '[obs]';
                } elseif ($e->qmPlayer?->player?->user?->userSettings?->canPlayAndObserve()) {
                    $name .= '[p+o]';
                }
            }
            return $name;
        })->implode(', ');

        // Add mode indicator for current player
        $currentPlayerMode = '';
        if ($this->qmPlayer?->player?->user?->userSettings?->canPlayAndObserve()) {
            $currentPlayerMode = '[p+o]';
        }

        Log::debug("  All players in queue: {$playerInQueue}{$currentPlayerMode}, {$allPlayerNames}");

        // Find opponents in same tier with current player.
        $beforeTierFilter = $opponents->count();
        $matchableOpponents = $this->quickMatchService->getEntriesInSameTier($ladder, $this->qmQueueEntry, $opponents);
        $sameTierOpponents = $matchableOpponents;
        $afterTierFilter = $matchableOpponents->count();

        if ($afterTierFilter < $beforeTierFilter) {
            $filtered = $beforeTierFilter - $afterTierFilter;
            Log::debug("  Tier filter: {$filtered} players filtered out ({$afterTierFilter} remain in same tier)");
        }

        // Find opponents that can be matched with current player based on points.
        $matchableOpponents = $this->getEntriesInPointRange2v2($this->qmQueueEntry, $matchableOpponents);

        $opponentCount = $matchableOpponents->count();
        $matchableNames = $matchableOpponents->map(function($entry) {
            $name = $entry->qmPlayer?->player?->username ?? 'Unknown';
            // Add mode indicator
            if ($entry->qmPlayer?->player?->user?->userSettings?->canPlayAndObserve()) {
                $name .= '[p+o]';
            }
            return $name;
        })->implode(', ');

        // Add current player to matchable list with mode indicator
        $currentPlayerName = $playerInQueue;
        if ($this->qmPlayer?->player?->user?->userSettings?->canPlayAndObserve()) {
            $currentPlayerName .= '[p+o]';
        }

        if ($opponentCount > 0) {
            Log::info("  Point filter passed: {$opponentCount} matchable opponents found");
            Log::debug("     Matchable players: [{$currentPlayerName}, {$matchableNames}]");
        } else {
            Log::info("  Point filter: No matchable opponents found after point range validation");
        }

        // Count the number of players we need to start a match
        // Excluding current player
        $numberOfOpponentsNeeded = $ladderRules->player_count - 1;

        // Check if there is enough opponents
        $matchableOpponentsCount = $matchableOpponents->count();
        if ($matchableOpponentsCount < $numberOfOpponentsNeeded)
        {
            Log::info("  MATCH FAILED: Not enough players ({$matchableOpponentsCount}/{$numberOfOpponentsNeeded} needed)");
            Log::info("=== TeamMatchup END for {$playerInQueue} - NO MATCH ===\n");
            $this->noMatch(match (true)
            {
                $this->countPlayers($opponents) < $numberOfOpponentsNeeded => QmQueueSession::REASON_TOO_FEW_PLAYERS,
                $this->countPlayers($sameTierOpponents) < $numberOfOpponentsNeeded => QmQueueSession::REASON_LEAGUE_TIER,
                default => $this->rangeRejection,
            });
            return;
        }

        Log::debug("  Sufficient players found, attempting to form teams...");

        [$teamAPlayers, $teamBPlayers, $stats] = $this->quickMatchService->getBestMatch2v2ForPlayer(
            $this->qmQueueEntry,
            $matchableOpponents,
            $this->history
        );

        // Log player names and their team
        $teamALog = $teamAPlayers->map(function($entry) {
            $pts = $entry->points;
            $name = $entry->qmPlayer?->player?->username ?? 'Unknown';
            return "{$name} ({$pts} pts)";
        })->implode(', ');
        $teamBLog = $teamBPlayers->map(function($entry) {
            $pts = $entry->points;
            $name = $entry->qmPlayer?->player?->username ?? 'Unknown';
            return "{$name} ({$pts} pts)";
        })->implode(', ');

        Log::info("  Teams formed:");
        Log::info("    Team A ({$teamAPlayers->count()}): {$teamALog}");
        Log::info("    Team B ({$teamBPlayers->count()}): {$teamBLog}");

        // Ensure both teams have exactly two players
        if ($teamAPlayers->count() !== 2 || $teamBPlayers->count() !== 2) {
            Log::warning("  Team size error: Team A has {$teamAPlayers->count()} players, Team B has {$teamBPlayers->count()} players. Expected 2 each.");
        }

        $players = $teamAPlayers->merge($teamBPlayers);

        $commonQmMaps = $this->quickMatchService->getCommonMapsForPlayers($ladder, $players);
        $mapCount = count($commonQmMaps);

        if ($mapCount < 1)
        {
            Log::info("  MATCH FAILED: No common maps available between all players");
            Log::info("=== TeamMatchup END for {$playerInQueue} - NO MATCH ===\n");
            $this->noMatch(QmQueueSession::REASON_NO_COMMON_MAP);
            return;
        }

        Log::debug("  Map validation: {$mapCount} common maps available");

        $allowedQmMaps = app(TeamMapTierUnlockService::class)->filterAllowedMaps($ladder, $players, $commonQmMaps);
        if ($allowedQmMaps->isEmpty())
        {
            Log::info("  MATCH FAILED: No common maps left within the allowed map tiers");
            Log::info("=== TeamMatchup END for {$playerInQueue} - NO MATCH ===\n");
            $this->noMatch(QmQueueSession::REASON_MAP_TIER_LIMIT);
            return;
        }

        // Add observers to the match if there is any (maximum of one observer per match)
        // Priority 1: observe_only players
        // Priority 2: play_and_observe players who were excluded from the match
        $allObservers = collect();

        // Get observe_only players
        $observeOnlyPlayers = $opponents->filter(fn(QmQueueEntry $qmQueueEntry) => $qmQueueEntry->qmPlayer?->isObserver());
        $allObservers = $allObservers->merge($observeOnlyPlayers);

        // Get play_and_observe players who were excluded from match
        $playerIds = $players->pluck('qmPlayer.player.id')->filter();
        $playAndObservePlayers = $this->findPlayAndObservePlayers($opponents, $playerIds);

        if ($playAndObservePlayers->count() > 0) {
            $playAndObserveNames = $playAndObservePlayers->map(fn($e) => $e->qmPlayer?->player?->username ?? 'Unknown')->implode(', ');
            Log::debug("  Found {$playAndObservePlayers->count()} play_and_observe player(s) excluded from match: {$playAndObserveNames}");
        }

        $allObservers = $allObservers->merge($playAndObservePlayers);

        // Prioritize observers who have been waiting the longest
        $observers = $allObservers->sortBy('created_at')->take(1);

        if ($observers->count() > 0) {
            $this->matchHasObservers = true;
            $observer = $observers->first();
            $observerName = $observer->qmPlayer?->player?->username ?? 'Unknown';
            $observerWait = $observer->secondsinQueue();

            // Determine observer type
            $observerType = 'observe_only';
            if ($observer->qmPlayer && !$observer->qmPlayer->isObserver()) {
                $observerType = 'play_and_observe (excluded from match)';
            }

            Log::info("  Observer added: {$observerName} (waited {$observerWait}s, mode: {$observerType})");

            if ($allObservers->count() > 1) {
                $remainingCount = $allObservers->count() - 1;
                Log::debug("     {$remainingCount} other observer(s) remain in queue");
            }
        } else {
            Log::debug("  No observers in queue");
        }

        // Throw exception if team sizes are not exactly two
        if ($teamAPlayers->count() !== 2 || $teamBPlayers->count() !== 2) {
            Log::error("  MATCH FAILED: Invalid team sizes - Team A: {$teamAPlayers->count()}, Team B: {$teamBPlayers->count()}");
            throw new \RuntimeException("Team size error: Team A has {$teamAPlayers->count()} players, Team B has {$teamBPlayers->count()} players. Expected 2 each.");
        }

        Log::info("  MATCH CREATED: All validations passed, creating match...");

        // Start the match with all other players and other observers if there is any
        $qmMatch = $this->createTeamMatch($allowedQmMaps, $teamAPlayers, $teamBPlayers, $observers, $stats);

        $mapName = $qmMatch->map->description ?? 'Unknown';
        Log::info("  Map selected: {$mapName}");
        Log::info("=== TeamMatchup END for {$playerInQueue} - MATCH CREATED ===\n");
    }

    private function createTeamMatch(Collection $maps, Collection $teamAPlayers, Collection $teamBPlayers, Collection $observers, array $stats): \App\Models\QmMatch
    {

        // filter out placeholder maps
        $filteredMaps = $maps->filter(function ($map)
        {
            return
                !strpos($map->description, 'Map Info')
                && !strpos($map->description, 'Map Guide')
                && !strpos($map->description, 'Ladder Guide')
                && !strpos($map->description, 'Ladder Rules');
        });

        return $this->quickMatchService->createTeamQmMatch(
            $this->history,
            $filteredMaps,
            $teamAPlayers,
            $teamBPlayers,
            $observers,
            Game::GAME_TYPE_2VS2,
            $stats
        );
    }

    /**
     * Attempt to find a valid 2v2 match for the given player.
     * Ensures that:
     * - The current player is always included in the match.
     * - All players in the match are within each other's allowed point range, or have both disabled the point filter.
     * - Every pair with a restricted player is also within the ladder's restricted ELO range. Wait time and
     *   the point filter setting do not affect this.
     * - The result is sorted by closeness in point range to improve match fairness.
     *
     * @param QmQueueEntry $currentQmQueueEntry
     * @param Collection|QmQueueEntry[] $opponents
     * @return Collection|QmQueueEntry[]  A collection containing the matched players (including current), or empty if no match found
     */
    public function getEntriesInPointRange2v2(QmQueueEntry $currentQmQueueEntry, Collection $opponents): Collection
    {
        $rules = $currentQmQueueEntry->ladderHistory->ladder->qmLadderRules;
        $playerName = $currentQmQueueEntry->qmPlayer?->player?->username ?? 'Unknown';
        $playerPoints = $currentQmQueueEntry->points;
        $playerWaitTime = $currentQmQueueEntry->secondsinQueue();
        $waitBonus = $playerWaitTime * $rules->points_per_second;

        $this->rangeRejection = QmQueueSession::REASON_POINTS_GAP;
        $this->groupRejectedByRange = false;

        Log::debug("  --- 2v2 Point Range Search for {$playerName} ({$playerPoints} pts, +{$waitBonus} wait bonus) ---");

        // Filter opponents to those that pass point range check with the current player
        $potentialOpponents = $this->filterOpponentsInRange($currentQmQueueEntry, $opponents, $rules)
            ->filter(function($opponent) use ($currentQmQueueEntry) {
                return $opponent->id !== $currentQmQueueEntry->id;
            })->values();

        $potentialCount = $potentialOpponents->count();
        $potentialNames = $potentialOpponents->map(function($e) {
            return $e->qmPlayer?->player?->username . ' (' . $e->points . ' pts)';
        })->implode(', ');

        Log::debug("     Initial filter: {$potentialCount} potential opponents pass 1-on-1 range check");
        if ($potentialCount > 0) {
            Log::debug("     Potential: {$potentialNames}");
        }

        if ($potentialOpponents->count() < 3)
        {
            if ($potentialCount + $this->restrictedRejections >= 3)
            {
                $this->rangeRejection = QmQueueSession::REASON_RESTRICTED_RANGE;
            }

            Log::debug("     Not enough opponents for 2v2: {$potentialCount}/3 needed");
            return collect();
        }

        // Sort opponents by a combination of point difference and time in queue bonus
        $pointsPerSecond = $rules->points_per_second;
        $sortedOpponents = $potentialOpponents->sortBy(function ($opponent) use ($currentQmQueueEntry, $pointsPerSecond) {
            $pointDiff = abs($currentQmQueueEntry->points - $opponent->points);
            $waitTimeBonus = $opponent->secondsinQueue() * $pointsPerSecond;
            return $pointDiff - $waitTimeBonus;
        })->values();

        Log::debug("     Sorted opponents by closeness (considering wait time)");

        // Try all possible 3-player combinations (since the current player makes 4)
        $combinationsTried = 0;
        foreach ($this->getCombinations($sortedOpponents, 3) as $threeOthers)
        {
            $matchPlayers = collect([$currentQmQueueEntry])->merge($threeOthers)->unique('id')->values();

            if ($matchPlayers->count() !== 4) {
                continue;
            }

            $combinationsTried++;
            $comboNames = $matchPlayers->pluck('qmPlayer.player.username')->implode(', ');

            if ($this->allPlayersInRange($matchPlayers, $rules))
            {
                Log::debug("     Found valid 2v2 match after trying {$combinationsTried} combination(s)");
                Log::debug("     Match: {$comboNames}");
                return $matchPlayers;
            }
        }

        if ($this->groupRejectedByRange)
        {
            $this->rangeRejection = QmQueueSession::REASON_RESTRICTED_RANGE;
        }

        Log::debug("     No valid 2v2 match found after trying {$combinationsTried} combination(s)");
        Log::debug("     Reason: All combinations failed cross-player range validation");
        return collect();
    }

    /**
     * Generate combinations of a given size from a collection.
     *
     * @param Collection $items
     * @param int $size
     * @return Collection
     */
    private function getCombinations(Collection $items, int $size): Collection
    {
        $array = $items->all();
        $results = [];

        $recurse = function ($arr, $size, $start = 0, $current = []) use (&$results, &$recurse)
        {
            if (count($current) === $size)
            {
                $results[] = $current;
                return;
            }
            for ($i = $start; $i < count($arr); $i++)
            {
                $current[] = $arr[$i];
                $recurse($arr, $size, $i + 1, $current);
                array_pop($current);
            }
        };

        $recurse($array, $size);

        return collect($results);
    }

    /**
     * Whether both entries have the global "disable point filter" setting on.
     * Missing relations count as the filter being on (not disabled).
     */
    private function bothDisabledPointFilter(QmQueueEntry $a, QmQueueEntry $b): bool
    {
        return (bool) $a->qmPlayer?->player?->user?->userSettings?->disabledPointFilter
            && (bool) $b->qmPlayer?->player?->user?->userSettings?->disabledPointFilter;
    }

    private function isFlagged(QmQueueEntry $entry): bool
    {
        return $entry->qmPlayer?->player?->user?->userSettings?->isRanked2v2Locked() ?? false;
    }

    /**
     * ELO used by the restricted range check. A restricted player with few rated games counts as at most
     * the ladder's assumed ELO: they would otherwise start at the default, or far above it after a lucky win.
     */
    private function ladderRating(QmQueueEntry $entry, Ladder $ladder): int
    {
        $user = $entry->qmPlayer?->player?->user;
        if ($user === null)
        {
            return UserRating::$DEFAULT_RATING;
        }

        if (!isset($this->ladderRatings[$user->id]))
        {
            $userRating = $user->getEffectiveUserRatingForLadder($ladder->id);
            $rating = (int) $userRating->rating;

            if ($this->isFlagged($entry) && $userRating->rated_games < QmLadderRules::RESTRICTED_MIN_RATED_GAMES)
            {
                $rating = min($rating, (int) $ladder->qmLadderRules->restricted_assumed_elo);
            }

            $this->ladderRatings[$user->id] = $rating;
        }

        return $this->ladderRatings[$user->id];
    }

    /**
     * ELO gap if the pair breaks the ladder's restricted range, otherwise null.
     */
    private function restrictedRangeViolation(QmQueueEntry $a, QmQueueEntry $b, ?Ladder $ladder): ?int
    {
        $range = $ladder?->restrictedEloRange() ?? 0;
        if ($range === 0 || (!$this->isFlagged($a) && !$this->isFlagged($b)))
        {
            return null;
        }

        $gap = abs($this->ladderRating($a, $ladder) - $this->ladderRating($b, $ladder));

        return $gap > $range ? $gap : null;
    }

    private function logRestrictedRangeRejection(QmQueueEntry $a, QmQueueEntry $b, int $gap, Ladder $ladder): void
    {
        $nameA = $a->qmPlayer?->player?->username ?? 'Unknown';
        $nameB = $b->qmPlayer?->player?->username ?? 'Unknown';

        Log::debug("       - {$nameA} <-> {$nameB}: ELO gap {$gap} > {$ladder->restrictedEloRange()}, rejected (restricted ELO range)");
    }

    /**
     * Filter opponents that are within point range of the current player.
     *
     * @param QmQueueEntry $current
     * @param Collection|QmQueueEntry[] $opponents
     * @param QmLadderRules $rules
     * @return Collection|QmQueueEntry[]
     */
    private function filterOpponentsInRange(QmQueueEntry $current, Collection $opponents, QmLadderRules $rules): Collection
    {
        $pointsPerSecond = $rules->points_per_second;
        $maxPointsDifference = $rules->max_points_difference;
        $currentPlayer = $current->qmPlayer?->player?->username ?? 'Unknown';
        $ladder = $current->ladderHistory?->ladder;

        $matchable = collect();
        $filtered = collect();
        $this->restrictedRejections = 0;

        foreach ($opponents as $opponent)
        {
            // Skip if no qmPlayer or if they are observe_only (but allow play_and_observe users)
            if (!isset($opponent->qmPlayer))
            {
                continue;
            }

            // Only skip observe_only observers, not play_and_observe
            if ($opponent->qmPlayer->isObserver())
            {
                continue;
            }

            $opponentName = $opponent->qmPlayer?->player?->username ?? 'Unknown';
            $diff = abs($current->points - $opponent->points);
            $waitTimeBonus = $current->secondsinQueue() * $pointsPerSecond;
            $effectiveRange = $waitTimeBonus + $maxPointsDifference;

            $inNormalRange = $effectiveRange > $diff;
            $bothDisabledFilter = $this->bothDisabledPointFilter($current, $opponent);

            if ($inNormalRange || $bothDisabledFilter)
            {
                $gap = $this->restrictedRangeViolation($current, $opponent, $ladder);
                if ($gap !== null)
                {
                    $this->logRestrictedRangeRejection($current, $opponent, $gap, $ladder);
                    $this->restrictedRejections++;
                    continue;
                }

                $matchable->push($opponent);

                if (!$inNormalRange)
                {
                    Log::debug("       + {$opponentName} ({$opponent->points} pts): Δ{$diff} outside {$effectiveRange} range, passed (both disabled point filter)");
                }
            }
            else
            {
                $filtered->put($opponentName, [
                    'points' => $opponent->points,
                    'diff' => $diff,
                    'range' => $effectiveRange,
                    'reason' => $diff > $effectiveRange ? 'Points too far' : 'Filter mismatch'
                ]);
            }
        }

        if ($filtered->count() > 0) {
            Log::debug("     Filtered out {$filtered->count()} player(s) outside point range:");
            foreach ($filtered as $name => $info) {
                Log::debug("       - {$name} ({$info['points']} pts): Δ{$info['diff']} > {$info['range']} range");
            }
        }

        return $matchable;
    }

    /**
     * Check if all players in the given collection are within point range of each other.
     * Logs a pass/fail table for each comparison.
     *
     * @param Collection|QmQueueEntry[] $players
     * @param QmLadderRules $rules
     * @return bool
     */
    private function allPlayersInRange(Collection $players, QmLadderRules $rules): bool
    {
        $pointsPerSecond = $rules->points_per_second;
        $maxPointsDifference = $rules->max_points_difference;
        $comparisonResults = [];
        // The first entry is the current player, so no opponent's history is lazy loaded.
        $ladder = $players->first()?->ladderHistory?->ladder;

        foreach ($players as $i => $p1)
        {
            foreach ($players as $j => $p2)
            {
                if ($i >= $j) continue; // Skip self and duplicate checks

                $diff = abs($p1->points - $p2->points);
                $waitTimeBonusP1 = $p1->secondsinQueue() * $pointsPerSecond;
                $waitTimeBonusP2 = $p2->secondsinQueue() * $pointsPerSecond;

                $passesNormalRange = ($waitTimeBonusP1 + $maxPointsDifference >= $diff)
                    || ($waitTimeBonusP2 + $maxPointsDifference >= $diff);

                $passesDisabledFilter = $this->bothDisabledPointFilter($p1, $p2);

                $pass = $passesNormalRange || $passesDisabledFilter;

                if ($pass && ($gap = $this->restrictedRangeViolation($p1, $p2, $ladder)) !== null)
                {
                    $this->logRestrictedRangeRejection($p1, $p2, $gap, $ladder);
                    $this->groupRejectedByRange = true;
                    $pass = false;
                }

                $comparisonResults[] = [
                    'p1' => $p1->qmPlayer?->player?->username ?? 'Unknown',
                    'p2' => $p2->qmPlayer?->player?->username ?? 'Unknown',
                    'points1' => $p1->points,
                    'points2' => $p2->points,
                    'diff' => $diff,
                    'wait1' => $p1->secondsinQueue(),
                    'wait2' => $p2->secondsinQueue(),
                    'pass' => $pass,
                    'bypass' => !$passesNormalRange && $passesDisabledFilter
                ];

                if (!$pass)
                {
                    $this->logComparisonTable($comparisonResults);
                    return false;
                }
            }
        }

        $this->logComparisonTable($comparisonResults);
        return true;
    }

    /**
     * Logs the comparison results for all player pairs.
     *
     * @param array $comparisonResults
     */
    private function logComparisonTable(array $comparisonResults): void
    {
        Log::debug("     === 2v2 Player Pair Validation ===");
        $passCount = 0;
        $failCount = 0;

        foreach ($comparisonResults as $result)
        {
            $status = $result['pass'] ? 'PASS' : 'FAIL';
            if ($result['pass']) {
                $passCount++;
            } else {
                $failCount++;
            }

            $waitInfo = isset($result['wait1']) && isset($result['wait2'])
                ? " | Wait: {$result['wait1']}s/{$result['wait2']}s"
                : "";

            $bypassInfo = !empty($result['bypass']) ? " | both disabled point filter" : "";

            Log::debug(sprintf(
                "     %s %-15s (%4d) <-> %-15s (%4d) | Delta %4d%s%s",
                $status,
                $result['p1'],
                $result['points1'],
                $result['p2'],
                $result['points2'],
                $result['diff'],
                $waitInfo,
                $bypassInfo
            ));
        }

        $total = $passCount + $failCount;
        Log::debug("     Summary: {$passCount}/{$total} pairs passed, {$failCount}/{$total} failed");
        Log::debug("     =====================================");
    }

    /**
     * Find play_and_observe players who were excluded from the match and can observe.
     * Validates they have play_and_observe mode enabled, were not selected for the match,
     * and pass Twitch requirements.
     *
     * @param Collection|QmQueueEntry[] $opponents All opponents in queue
     * @param Collection $playerIds IDs of players selected for the match
     * @return Collection|QmQueueEntry[] Filtered play_and_observe players who can observe
     */
    private function findPlayAndObservePlayers(Collection $opponents, Collection $playerIds): Collection
    {
        return $opponents->filter(function(QmQueueEntry $qmQueueEntry) use ($playerIds) {
            if (!$qmQueueEntry->qmPlayer || !$qmQueueEntry->qmPlayer->player) {
                return false;
            }

            // Check if they have play_and_observe mode
            $userSettings = $qmQueueEntry->qmPlayer?->player?->user?->userSettings;
            if (!$userSettings || !$userSettings->canPlayAndObserve()) {
                return false;
            }

            // Check if they were excluded from the match
            if ($playerIds->contains($qmQueueEntry->qmPlayer->player->id)) {
                return false;
            }

            // Validate Twitch requirements using helper method
            $player = $qmQueueEntry->qmPlayer->player;
            $canObserve = $this->quickMatchService->canPlayerObserve($player, false);

            if ($canObserve) {
                Log::debug("  play_and_observe: {$player->username} validated for observing");
            }

            return $canObserve;
        });
    }
}
