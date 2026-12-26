<?php

namespace App\Console\Commands;

use App\Models\Ladder;
use App\Models\MapPool;
use App\Models\MapTier;
use App\Models\QmMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off: clones the ra2-2v2 map pool into a new pool split into three map tiers,
 * for use with the team ladder map tier unlock (team_map_unlock_games).
 *
 * Maps are matched to tiers by description (whitespace-normalised). The run aborts
 * without writing if any valid source map has no tier, or any listed map is missing.
 * The ladder's active pool is not changed: switch it in the admin ladder setup.
 *
 * See .specs/features/team-ladder-map-tier-unlock/map-pool-split.md
 */
class CreateTieredRa2TeamMapPool extends Command
{
    protected $signature = 'qm:create-tiered-ra2-2v2-pool
                            {--source-pool= : Map pool id to clone (default: the ladder\'s current pool)}
                            {--name=Ra2 2v2 - Tiered : Name of the new map pool}
                            {--dry-run : Show the tier split without writing}';

    protected $description = 'Clones the ra2-2v2 map pool into a new pool split into three map tiers';

    public const LADDER_ABBREVIATION = 'ra2-2v2';

    /** tier => [name, max_vetoes] */
    public const TIERS = [
        1 => ['Tier 1', 1],
        2 => ['Tier 2', 1],
        3 => ['Tier 3', 2],
    ];

    /** QmMap description => tier */
    public const MAP_TIERS = [
        // Tier 1 (10)
        'Barrens' => 1,
        'Bridgehead' => 1,
        'Caverns of Siberia' => 1,
        'Coldest Peak' => 1,
        'Country Swing LE' => 1,
        'Desert Island (LvR)' => 1,
        'Heck Freezes Over With Ore' => 1,
        'Jungle of Vietnam (Original)' => 1,
        'Montana DMZ LE (LvR)' => 1,
        'Tour of Egypt' => 1,

        // Tier 2 (15)
        'Dawn of Peril (TvB)' => 2,
        'Dorado Descent' => 2,
        'Dusk Ravine' => 2,
        'Genies Wish' => 2,
        'Heck Freezes Over (Gems Mid)' => 2,
        'Jungle of Vietnam YR LE' => 2,
        'Kwos Prime' => 2,
        'Red Valley (LvR)' => 2,
        'Sector 9 (LvR)' => 2,
        'Snow Patrol LE' => 2,
        'Snowdrop' => 2,
        'South Pacific (LvR)' => 2,
        'Stronghold (LvR)' => 2,
        'Sunset Riders (TvB)' => 2,
        'Yin Yang LE' => 2,

        // Tier 3 (18)
        'Arctic Circle PreCap' => 3,
        'Cliffs of Mongolia (TL vs BR)' => 3,
        'Destructure' => 3,
        'Distant Quasar' => 3,
        'Divide and Conquer' => 3,
        'Fjord (TvB)' => 3,
        'Hidden Dragon' => 3,
        'Interstellar (BL vs TR)' => 3,
        'Lake Island LE' => 3,
        'Official Tournamnet Map D' => 3,
        'Parkside Gardens' => 3,
        'River Rampage LE (LvR)' => 3,
        'Road Fighter' => 3,
        'Scorpion Trail' => 3,
        'Skirmish Park (LvR)' => 3,
        'Street Dispute (LvR)' => 3,
        'Tutankhamun (TvB)' => 3,
        'Wood Market' => 3,
    ];

    public static function normalise(?string $description): string
    {
        return preg_replace('/\s+/', ' ', trim((string) $description));
    }

    public function handle(): int
    {
        $ladder = Ladder::where('abbreviation', self::LADDER_ABBREVIATION)->first();
        if (!$ladder)
        {
            $this->error('Ladder ' . self::LADDER_ABBREVIATION . ' not found');
            return self::FAILURE;
        }

        $sourceId = $this->option('source-pool') ?: $ladder->map_pool_id;
        $source = MapPool::where('id', $sourceId)->where('ladder_id', $ladder->id)->first();
        if (!$source)
        {
            $this->error("Map pool {$sourceId} not found on ladder " . self::LADDER_ABBREVIATION);
            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));
        if ($name === '')
        {
            $this->error('Empty map pool name');
            return self::FAILURE;
        }
        if (MapPool::where('ladder_id', $ladder->id)->where('name', $name)->exists())
        {
            $this->error("A map pool named '{$name}' already exists on this ladder");
            return self::FAILURE;
        }

        $tierByName = [];
        foreach (self::MAP_TIERS as $description => $tier)
        {
            $tierByName[self::normalise($description)] = $tier;
        }

        $maps = $source->maps; // valid maps, ordered by bit_idx
        $unmatched = [];
        $seen = [];
        foreach ($maps as $map)
        {
            $key = self::normalise($map->description);
            if (!isset($tierByName[$key]))
            {
                $unmatched[] = $map->description;
                continue;
            }
            if (isset($seen[$key]))
            {
                $this->error("Duplicate map description in source pool: {$map->description}");
                return self::FAILURE;
            }
            $seen[$key] = true;
        }
        $missing = array_keys(array_diff_key($tierByName, $seen));

        if ($unmatched || $missing)
        {
            foreach ($unmatched as $d) $this->error("No tier for source map: {$d}");
            foreach ($missing as $d) $this->error("Listed map not in source pool: {$d}");
            return self::FAILURE;
        }

        $this->info("Source: pool {$source->id} '{$source->name}', {$maps->count()} valid maps");
        foreach (self::TIERS as $tier => [$tierName, $vetoes])
        {
            $inTier = $maps->filter(fn (QmMap $m) => $tierByName[self::normalise($m->description)] === $tier);
            $this->line("{$tierName} ({$inTier->count()} maps, {$vetoes} veto(es)): " . $inTier->pluck('description')->implode(', '));
        }

        if ($this->option('dry-run'))
        {
            $this->info("Dry run: nothing written. Would create pool '{$name}'");
            return self::SUCCESS;
        }

        $pool = DB::transaction(function () use ($ladder, $source, $name, $maps, $tierByName)
        {
            $pool = new MapPool;
            $pool->name = $name;
            $pool->ladder_id = $ladder->id;
            $pool->invalid_faction_pairs = $source->invalid_faction_pairs;
            $pool->forced_faction_ratio = $source->forced_faction_ratio;
            $pool->forced_faction_id = $source->forced_faction_id;
            $pool->save();

            foreach (self::TIERS as $tier => [$tierName, $vetoes])
            {
                $mapTier = new MapTier;
                $mapTier->map_pool_id = $pool->id;
                $mapTier->tier = $tier;
                $mapTier->name = $tierName;
                $mapTier->max_vetoes = $vetoes;
                $mapTier->save();
            }

            foreach ($maps as $map)
            {
                $copy = $map->replicate();
                $copy->map_pool_id = $pool->id;
                $copy->map_tier = $tierByName[self::normalise($map->description)];
                $copy->save();
            }

            return $pool;
        });

        $this->info("Created map pool {$pool->id} '{$pool->name}'. The ladder's active pool is unchanged.");
        return self::SUCCESS;
    }
}
