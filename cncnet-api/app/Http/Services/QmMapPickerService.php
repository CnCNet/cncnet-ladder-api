<?php

namespace App\Http\Services;

use App\Helpers\GameHelper;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\MapPool;
use App\Models\MapSideString;
use App\Models\PlayerGameReport;
use App\Models\QmMap;
use App\Models\QmMatchPlayer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Map selection for Quick Match, shared by 1v1, 2v2, clan and AI matches.
 * Callers only need pickMap().
 */
class QmMapPickerService
{
    /** Descriptions that mark map pool entries which are not real maps. */
    private const PLACEHOLDER_MARKERS = [
        'Map Info',
        'Map Guide',
        'Ladder Guide',
        'Ladder Info',
        'Ladder Rules',
    ];

    // TODO set the ELO threshold as a qm ladder rules configurable value
    private const ELO_BEGINNER_THRESHOLD = 1200;

    // TODO store which maps do not work with the AI in the model (e.g. a flag on qm_maps)
    // instead of relying on a hardcoded map pool id, which only covers Blitz
    /** Map pool listing the Blitz maps that work with the AI. */
    private const BLITZ_AI_MAP_POOL_ID = 63;

    /**
     * Pick the map for a match: one every player accepts and has unlocked, that none of them
     * played recently (qm_ladder_rules.reduce_map_repeats), chosen by the ladder's map picker rule.
     *
     * @param Collection|QmMatchPlayer[] $qmPlayers human players of the match, no observers
     * @param bool $againstAi only pick maps that work with the AI
     * @return QmMap|null null when there is no map every player accepts and has unlocked
     */
    public function pickMap(LadderHistory $history, Collection $qmPlayers, bool $againstAi = false): ?QmMap
    {
        $maps = $this->commonMaps($history->ladder, $qmPlayers);

        if ($againstAi)
        {
            $maps = $this->withoutAiIncompatibleMaps($history->ladder, $maps);
        }

        $maps = $this->withoutLockedTierMaps($history->ladder, $maps, $qmPlayers);

        if ($maps->isEmpty())
        {
            return null;
        }

        $maps = $this->withoutRecentMaps($history, $maps, $qmPlayers);

        return $this->pickByLadderRule($history, $maps, $qmPlayers);
    }

    /**
     * Whether any map suits every player, before map tier locks. Tells why pickMap() returned null.
     *
     * @param Collection|QmMatchPlayer[] $qmPlayers human players of the match, no observers
     */
    public function sharesMap(Ladder $ladder, Collection $qmPlayers): bool
    {
        return $this->commonMaps($ladder, $qmPlayers)->isNotEmpty();
    }

    /**
     * Playable maps of the ladder's pool that every given player accepts.
     * Placeholder entries ("Map Info", "Ladder Rules", ...) are left out.
     *
     * @param Collection|QmMatchPlayer[] $qmPlayers
     * @return Collection|QmMap[]
     */
    private function commonMaps(Ladder $ladder, Collection $qmPlayers): Collection
    {
        return $this->withoutPlaceholders($ladder->mapPool->maps)
            ->filter(function (QmMap $qmMap) use ($qmPlayers)
            {
                foreach ($qmPlayers as $qmPlayer)
                {
                    $playerMapSides = $qmPlayer->map_side_array();

                    $accepted = array_key_exists($qmMap->bit_idx, $playerMapSides)
                        && $playerMapSides[$qmMap->bit_idx] > MapSideString::VETOED
                        && in_array($playerMapSides[$qmMap->bit_idx], $qmMap->sides_array());

                    if (!$accepted)
                    {
                        return false;
                    }
                }
                return true;
            })
            ->values();
    }

    /**
     * Remove maps any of the players played in their last N games this month,
     * N = qm_ladder_rules.reduce_map_repeats.
     *
     * Does nothing when the rule is off or not smaller than the map pool. If every
     * map would be removed, the maps are returned unfiltered so a match can still start.
     *
     * @param Collection|QmMap[] $maps
     * @param Collection|QmMatchPlayer[] $qmPlayers
     * @return Collection|QmMap[]
     */
    private function withoutRecentMaps(LadderHistory $history, Collection $maps, Collection $qmPlayers): Collection
    {
        $ladder = $history->ladder;
        $mapRepeats = (int) $ladder->qmLadderRules->reduce_map_repeats;

        if ($mapRepeats <= 0 || $mapRepeats >= $ladder->mapPool->maps->count())
        {
            return $maps;
        }

        $recentHashes = $qmPlayers
            ->flatMap(fn(QmMatchPlayer $qmPlayer) => $this->recentMapHashes($history, $qmPlayer, $mapRepeats))
            ->unique()
            ->all();

        $filtered = $maps
            ->filter(fn(QmMap $map) => !in_array($map->map?->hash, $recentHashes))
            ->values();

        if ($filtered->isEmpty())
        {
            Log::debug("QmMapPickerService ** All {$maps->count()} common maps were played recently, ignoring reduce_map_repeats for this match");
            return $maps;
        }

        return $filtered;
    }

    /**
     * On team ladders, keep only the map tiers every player has unlocked
     * (qm_ladder_rules.team_map_unlock_games).
     *
     * @param Collection|QmMap[] $maps
     * @param Collection|QmMatchPlayer[] $qmPlayers
     * @return Collection|QmMap[]
     */
    private function withoutLockedTierMaps(Ladder $ladder, Collection $maps, Collection $qmPlayers): Collection
    {
        if ($maps->isEmpty() || $ladder->clans_allowed || $ladder->qmLadderRules->player_count <= 2)
        {
            return $maps;
        }

        $allowed = app(TeamMapTierUnlockService::class)->filterAllowedMaps($ladder, $qmPlayers, $maps);

        if ($allowed->isEmpty())
        {
            Log::info("QmMapPickerService ** No common maps left within the allowed map tiers");
        }

        return $allowed;
    }

    /**
     * On Blitz, keep only the maps listed in the AI map pool. Maps are compared by hash:
     * the players' map sides are only valid for the ladder's own pool.
     *
     * @param Collection|QmMap[] $maps
     * @return Collection|QmMap[]
     */
    private function withoutAiIncompatibleMaps(Ladder $ladder, Collection $maps): Collection
    {
        if ($ladder->abbreviation !== GameHelper::$GAME_BLITZ)
        {
            return $maps;
        }

        $aiHashes = $this->blitzAiMapHashes();

        if (empty($aiHashes))
        {
            Log::warning("QmMapPickerService ** Blitz AI map pool " . self::BLITZ_AI_MAP_POOL_ID . " is missing or empty, no AI match possible");
        }

        return $maps
            ->filter(fn(QmMap $map) => in_array($map->map?->hash, $aiHashes))
            ->values();
    }

    /** @return string[] */
    private function blitzAiMapHashes(): array
    {
        return MapPool::find(self::BLITZ_AI_MAP_POOL_ID)?->maps
            ->map(fn(QmMap $map) => $map->map?->hash)
            ->filter()
            ->all() ?? [];
    }

    /**
     * Remove map pool entries that are information pages, not playable maps.
     *
     * @param Collection|QmMap[] $maps
     * @return Collection|QmMap[]
     */
    private function withoutPlaceholders(Collection $maps): Collection
    {
        return $maps
            ->reject(fn(QmMap $map) => collect(self::PLACEHOLDER_MARKERS)
                ->contains(fn(string $marker) => str_contains((string) $map->description, $marker)))
            ->values();
    }

    /**
     * Pick one of the maps according to the ladder's map picker rule.
     * The pick is based on the weakest player: worst rank, lowest points or lowest ELO.
     *
     * @param Collection|QmMap[] $maps must not be empty
     * @param Collection|QmMatchPlayer[] $qmPlayers
     */
    private function pickByLadderRule(LadderHistory $history, Collection $maps, Collection $qmPlayers): QmMap
    {
        $rules = $history->ladder->qmLadderRules;
        $players = $qmPlayers->map(fn(QmMatchPlayer $qmPlayer) => $qmPlayer->player);

        $matchAnyMap = $players->every(fn($player) => (bool) $player->user?->userSettings?->match_any_map);

        if ($rules->use_ranked_map_picker)
        {
            $rank = $players->map(fn($player) => $player->rank($history))->max();
            $points = $players->map(fn($player) => $player->points($history))->min();

            return $this->pickRanked($maps, (int) $rank, (int) $points, $matchAnyMap);
        }

        if ($rules->use_elo_map_picker)
        {
            $elo = $players
                ->map(fn($player) => $player->user->getEffectiveUserRatingForLadder($history->ladder->id)->rating)
                ->min();

            return $this->pickByElo($maps, (int) $elo, $matchAnyMap);
        }

        return $this->pickWeighted($maps);
    }

    /**
     * Ranked picker: lower ranked players get easier maps (qm_maps.map_tier,
     * 1 = beginner, 2 = intermediate, 3 = advanced, 4 = expert).
     * Maps without a tier are never picked, unless no map has one.
     *
     * @param Collection|QmMap[] $maps
     */
    private function pickRanked(Collection $maps, int $rank, int $points, bool $matchAnyMap): QmMap
    {
        $tiered = $maps->filter(fn(QmMap $map) => $map->map_tier > 0)->values();

        if ($tiered->isEmpty())
        {
            Log::warning("QmMapPickerService ** Ranked map picker: no map has a map_tier, using weighted random pick");
            return $this->pickWeighted($maps);
        }

        $byTier = fn(int ...$tiers) => $tiered->filter(fn(QmMap $map) => in_array((int) $map->map_tier, $tiers))->values();
        $chance = mt_rand(0, 99);

        if ($matchAnyMap)
        {
            $candidates = $tiered;
        }
        else if ($rank >= 90 || $points < 150)
        {
            $candidates = $byTier(1);
        }
        else if ($rank >= 75 || $points < 300)
        {
            $candidates = $byTier(1, 2);
        }
        else if ($rank >= 50 || $points < 400)
        {
            $candidates = $chance < 60 ? $byTier(1, 2) : $byTier(3);
        }
        else if ($rank >= 20)
        {
            $candidates = $chance < 70 ? $byTier(1, 2, 3) : $byTier(4);
        }
        else
        {
            $candidates = $tiered;
        }

        if ($candidates->isEmpty())
        {
            Log::debug("QmMapPickerService ** Ranked map picker: no map in the wanted tiers for rank $rank, points $points, using any tiered map");
            $candidates = $tiered;
        }

        $map = $candidates->random();
        Log::debug("QmMapPickerService ** Ranked map chosen={$map->description}, map_tier={$map->map_tier}, rank=$rank, points=$points, anyMap=" . ($matchAnyMap ? 'yes' : 'no'));

        return $map;
    }

    /**
     * ELO picker: players at or below the ELO threshold (new players start at it) get a tier 1 map when there is one.
     * Maps without a tier are never picked, unless no map has one.
     *
     * @param Collection|QmMap[] $maps
     */
    private function pickByElo(Collection $maps, int $elo, bool $matchAnyMap): QmMap
    {
        $tiered = $maps->filter(fn(QmMap $map) => $map->map_tier > 0)->values();

        if ($tiered->isEmpty())
        {
            Log::warning("QmMapPickerService ** ELO map picker: no map has a map_tier, using weighted random pick");
            return $this->pickWeighted($maps);
        }

        $tier1 = $tiered->filter(fn(QmMap $map) => (int) $map->map_tier === 1)->values();

        $candidates = (!$matchAnyMap && $elo <= self::ELO_BEGINNER_THRESHOLD && $tier1->isNotEmpty())
            ? $tier1
            : $tiered;

        $map = $candidates->random();
        Log::debug("QmMapPickerService ** ELO map chosen={$map->description}, map_tier={$map->map_tier}, elo=$elo, anyMap=" . ($matchAnyMap ? 'yes' : 'no'));

        return $map;
    }

    /**
     * Random pick where a map with weight 3 is three times as likely as one with weight 1.
     * Falls back to an even pick when no map has a positive weight.
     *
     * @param Collection|QmMap[] $maps
     */
    private function pickWeighted(Collection $maps): QmMap
    {
        $totalWeight = $maps->sum(fn(QmMap $map) => max(0, (int) $map->weight));

        if ($totalWeight <= 0)
        {
            return $maps->random();
        }

        $roll = mt_rand(1, $totalWeight);
        foreach ($maps as $map)
        {
            $roll -= max(0, (int) $map->weight);
            if ($roll <= 0)
            {
                return $map;
            }
        }

        return $maps->last();
    }

    /**
     * Hashes of the maps of a player's last $limit finished games this ladder month.
     *
     * @return string[]
     */
    private function recentMapHashes(LadderHistory $history, QmMatchPlayer $qmPlayer, int $limit): array
    {
        return $qmPlayer->player->playerGames()
            ->where('ladder_history_id', '=', $history->id)
            ->where('player_game_reports.spectator', '=', 0)
            ->where('disconnected', '=', 0)
            ->where('no_completion', '=', 0)
            ->where('draw', '=', 0)
            ->orderBy('created_at', 'DESC')
            ->limit($limit)
            ->get()
            ->map(fn(PlayerGameReport $report) => $report->game->map?->hash)
            ->filter()
            ->all();
    }
}
