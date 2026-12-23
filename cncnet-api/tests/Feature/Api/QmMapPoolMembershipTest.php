<?php

namespace Tests\Feature\Api;

use App\Models\MapSideString;
use App\Models\QmMap;
use App\Models\QmMapPick;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

/**
 * Maps belong to a ladder through their map pool. qm_maps.ladder_id is stale on maps copied by
 * cloning a pool (often 0 on production), so nothing may depend on it.
 */
class QmMapPoolMembershipTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $user;
    private $ladder;
    private $qmMaps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser('testuser');
        $this->ladder = $this->makeLadder(2);
        $this->qmMaps = $this->ladder->mapPool->maps;
    }

    /**
     * Simulate the production state: a pool map whose ladder_id is wrong. Written with the query
     * builder because QmMap's saving hook would correct it.
     */
    private function makeLadderIdStale(QmMap $qmMap, int $staleLadderId = 0): void
    {
        DB::table('qm_maps')->where('id', $qmMap->id)->update(['ladder_id' => $staleLadderId]);
    }

    private function makeOtherLadder()
    {
        $other = $this->makeLadder(2);
        $other->update(['abbreviation' => 'tl2']);
        return $other;
    }

    public function test_bulk_update_accepts_pool_map_with_stale_ladder_id(): void
    {
        $this->makeLadderIdStale($this->qmMaps[0]);

        $response = $this->jwtAuth($this->user)->postJson('/api/v1/user/map-picks', [
            'ladder_id' => $this->ladder->id,
            'mapChoices' => [
                ['qm_map_id' => $this->qmMaps[0]->id, 'side_index' => 1],
                ['qm_map_id' => $this->qmMaps[1]->id, 'side_index' => 2],
            ],
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true, 'updated' => 2]);
        $this->assertDatabaseHas('qm_map_picks', [
            'user_id' => $this->user->id,
            'ladder_id' => $this->ladder->id,
            'qm_map_id' => $this->qmMaps[0]->id,
            'side_index' => 1,
        ]);
    }

    public function test_bulk_update_rejects_map_from_another_ladders_pool(): void
    {
        $other = $this->makeOtherLadder();
        $otherMap = $other->mapPool->maps->first();

        // Even with a ladder_id that claims our ladder, the pool decides.
        $this->makeLadderIdStale($otherMap, $this->ladder->id);

        $response = $this->jwtAuth($this->user)->postJson('/api/v1/user/map-picks', [
            'ladder_id' => $this->ladder->id,
            'mapChoices' => [
                ['qm_map_id' => $otherMap->id, 'side_index' => 1],
            ],
        ]);

        $response->assertStatus(400);
        $this->assertDatabaseMissing('qm_map_picks', ['qm_map_id' => $otherMap->id]);
    }

    public function test_map_list_includes_pool_maps_with_stale_ladder_id(): void
    {
        foreach ($this->qmMaps as $qmMap) {
            $this->makeLadderIdStale($qmMap);
        }

        $maps = QmMap::findMapsByLadder($this->ladder->id);

        $this->assertCount($this->qmMaps->count(), $maps);
    }

    public function test_saving_a_map_syncs_ladder_id_from_its_pool(): void
    {
        $other = $this->makeOtherLadder();
        $qmMap = $other->mapPool->maps->first();

        // A copy of another ladder's map moved into this ladder's pool, as cloning a pool does.
        $copy = $qmMap->replicate();
        $copy->map_pool_id = $this->ladder->map_pool_id;
        $copy->save();

        $this->assertSame($this->ladder->id, (int) $copy->fresh()->ladder_id);
    }

    public function test_migration_command_migrates_pool_maps_with_stale_ladder_id(): void
    {
        foreach ($this->qmMaps as $qmMap) {
            $this->makeLadderIdStale($qmMap);
        }

        $this->makeLadderHistory($this->ladder);
        $player = $this->makePlayerForLadder('handle1', $this->ladder, $this->user);
        $match = $this->makeQmMatch($this->ladder, $this->qmMaps[0]);
        $this->makeQmMatchPlayer($player, $this->ladder, $match, [
            'map_sides_id' => MapSideString::findValue('1,-2,0,2')->id,
        ]);

        $this->artisan('migrate:map-picks')->assertExitCode(0);

        $picks = QmMapPick::where('user_id', $this->user->id)
            ->where('ladder_id', $this->ladder->id)
            ->pluck('side_index', 'qm_map_id');

        $this->assertCount(4, $picks);
        $this->assertSame(-2, $picks[$this->qmMaps[1]->id]);
    }

    public function test_migration_command_uses_latest_match_across_a_users_handles(): void
    {
        $this->makeLadderHistory($this->ladder);
        $older = $this->makePlayerForLadder('handle1', $this->ladder, $this->user);
        $newer = $this->makePlayerForLadder('handle2', $this->ladder, $this->user);

        // Older handle's match is created first, so it has the lower id.
        $this->makeQmMatchPlayer($older, $this->ladder, $this->makeQmMatch($this->ladder, $this->qmMaps[0]), [
            'map_sides_id' => MapSideString::findValue('0,0,0,0')->id,
        ]);
        $this->makeQmMatchPlayer($newer, $this->ladder, $this->makeQmMatch($this->ladder, $this->qmMaps[0]), [
            'map_sides_id' => MapSideString::findValue('-2,1,-1,2')->id,
        ]);

        $this->artisan('migrate:map-picks')->assertExitCode(0);

        $picks = QmMapPick::where('user_id', $this->user->id)
            ->where('ladder_id', $this->ladder->id)
            ->pluck('side_index', 'qm_map_id');

        $this->assertCount(4, $picks);
        $this->assertSame(-2, $picks[$this->qmMaps[0]->id]);
        $this->assertSame(1, $picks[$this->qmMaps[1]->id]);
        $this->assertSame(-1, $picks[$this->qmMaps[2]->id]);
        $this->assertSame(2, $picks[$this->qmMaps[3]->id]);
    }

    public function test_migration_command_stores_main_faction_picks_as_unset(): void
    {
        // default_reject is not fillable
        DB::table('qm_maps')->where('id', $this->qmMaps[3]->id)->update(['default_reject' => 1]);

        $this->makeLadderHistory($this->ladder);
        $player = $this->makePlayerForLadder('handle1', $this->ladder, $this->user);
        $this->makeQmMatchPlayer($player, $this->ladder, $this->makeQmMatch($this->ladder, $this->qmMaps[0]), [
            'chosen_side' => 1,
            'map_sides_id' => MapSideString::findValue('1,2,-2,1')->id,
        ]);

        $this->artisan('migrate:map-picks')->assertExitCode(0);

        $picks = QmMapPick::where('user_id', $this->user->id)
            ->where('ladder_id', $this->ladder->id)
            ->pluck('side_index', 'qm_map_id');

        $this->assertSame(-3, $picks[$this->qmMaps[0]->id]);
        $this->assertSame(2, $picks[$this->qmMaps[1]->id]);
        $this->assertSame(-2, $picks[$this->qmMaps[2]->id]);
        // The client vetoes default-rejected maps without a pick, so this one stays explicit.
        $this->assertSame(1, $picks[$this->qmMaps[3]->id]);
    }

    public function test_backfill_migration_sets_ladder_id_from_pool(): void
    {
        $this->makeLadderIdStale($this->qmMaps[0], 0);
        $this->makeLadderIdStale($this->qmMaps[1], 999);

        $migration = require database_path('migrations/2026_12_03_000001_backfill_qm_maps_ladder_id_from_map_pool.php');
        $migration->up();

        foreach ($this->qmMaps as $qmMap) {
            $this->assertSame($this->ladder->id, (int) DB::table('qm_maps')->where('id', $qmMap->id)->value('ladder_id'));
        }
    }
}
