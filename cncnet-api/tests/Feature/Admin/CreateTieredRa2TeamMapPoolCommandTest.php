<?php

namespace Tests\Feature\Admin;

use App\Console\Commands\CreateTieredRa2TeamMapPool as Cmd;
use App\Models\Ladder;
use App\Models\Map;
use App\Models\MapPool;
use App\Models\MapTier;
use App\Models\QmMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateTieredRa2TeamMapPoolCommandTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;
    private MapPool $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ladder = Ladder::factory()->create(['abbreviation' => Cmd::LADDER_ABBREVIATION]);
        $this->source = MapPool::factory()->create([
            'ladder_id' => $this->ladder->id,
            'name' => 'Ra2 2v2 - January 2026 clone',
        ]);
        $this->source->invalid_faction_pairs = [[1, 2]];
        $this->source->save();
        $this->ladder->update(['map_pool_id' => $this->source->id]);

        MapTier::create(['map_pool_id' => $this->source->id, 'tier' => 1, 'name' => 'Maps', 'max_vetoes' => 4]);

        $i = 0;
        foreach (array_keys(Cmd::MAP_TIERS) as $description)
        {
            $this->makeQmMap($description, $i++);
        }
        // invalid maps are not copied
        $this->makeQmMap('Old Map', $i, ['valid' => 0]);
    }

    private function makeQmMap(string $description, int $bitIdx, array $extra = []): QmMap
    {
        $map = Map::factory()->create(['ladder_id' => $this->ladder->id]);

        return QmMap::factory()->create(array_merge([
            'ladder_id' => $this->ladder->id,
            'map_pool_id' => $this->source->id,
            'map_id' => $map->id,
            'description' => $description,
            'valid' => 1,
            'bit_idx' => $bitIdx,
            'map_tier' => 1,
            'weight' => $description === 'Heck Freezes Over With Ore' ? 2 : 1,
        ], $extra));
    }

    public function test_creates_tiered_pool_without_switching_ladder(): void
    {
        $this->artisan('qm:create-tiered-ra2-2v2-pool')->assertSuccessful();

        $pool = MapPool::where('name', 'Ra2 2v2 - Tiered')->firstOrFail();
        $this->assertSame($this->ladder->id, $pool->ladder_id);
        $this->assertSame([[1, 2]], $pool->invalid_faction_pairs);
        $this->assertSame($this->source->id, $this->ladder->fresh()->map_pool_id);

        $tiers = $pool->tiers()->orderBy('tier')->get(['tier', 'name', 'max_vetoes'])->toArray();
        $this->assertSame([
            ['tier' => 1, 'name' => 'Tier 1', 'max_vetoes' => 1],
            ['tier' => 2, 'name' => 'Tier 2', 'max_vetoes' => 1],
            ['tier' => 3, 'name' => 'Tier 3', 'max_vetoes' => 2],
        ], $tiers);

        $maps = $pool->maps;
        $this->assertCount(43, $maps);
        $this->assertSame([1 => 10, 2 => 15, 3 => 18], $maps->countBy('map_tier')->sortKeys()->all());
        foreach ($maps as $m)
        {
            $this->assertSame(Cmd::MAP_TIERS[$m->description], (int) $m->map_tier, $m->description);
        }
        $this->assertSame(2, (int) $maps->firstWhere('description', 'Heck Freezes Over With Ore')->weight);
        $this->assertSame(range(0, 42), $maps->pluck('bit_idx')->map(fn ($b) => (int) $b)->all());

        // source pool untouched
        $this->assertSame(1, (int) $this->source->maps()->max('map_tier'));
    }

    public function test_matches_descriptions_ignoring_extra_whitespace(): void
    {
        QmMap::where('description', 'Heck Freezes Over (Gems Mid)')->update(['description' => 'Heck Freezes Over  (Gems Mid)']);

        $this->artisan('qm:create-tiered-ra2-2v2-pool')->assertSuccessful();

        $copy = MapPool::where('name', 'Ra2 2v2 - Tiered')->firstOrFail()->maps
            ->firstWhere('description', 'Heck Freezes Over  (Gems Mid)');
        $this->assertSame(2, (int) $copy->map_tier);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('qm:create-tiered-ra2-2v2-pool --dry-run')->assertSuccessful();

        $this->assertSame(1, MapPool::count());
    }

    public function test_aborts_when_source_has_unlisted_map(): void
    {
        $this->makeQmMap('Brand New Map', 50);

        $this->artisan('qm:create-tiered-ra2-2v2-pool')
            ->expectsOutputToContain('No tier for source map: Brand New Map')
            ->assertFailed();

        $this->assertSame(1, MapPool::count());
    }

    public function test_aborts_when_listed_map_is_missing(): void
    {
        QmMap::where('description', 'Barrens')->update(['valid' => 0]);

        $this->artisan('qm:create-tiered-ra2-2v2-pool')
            ->expectsOutputToContain('Listed map not in source pool: Barrens')
            ->assertFailed();

        $this->assertSame(1, MapPool::count());
    }

    public function test_refuses_existing_pool_name(): void
    {
        $this->artisan('qm:create-tiered-ra2-2v2-pool')->assertSuccessful();
        $this->artisan('qm:create-tiered-ra2-2v2-pool')->assertFailed();

        $this->assertSame(2, MapPool::count());
    }
}
