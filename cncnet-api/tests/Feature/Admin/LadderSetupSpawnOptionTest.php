<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\Map;
use App\Models\MapPool;
use App\Models\QmMap;
use App\Models\SpawnOption;
use App\Models\SpawnOptionString;
use App\Models\SpawnOptionValue;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /admin/setup/{ladderId}/optval — ladder spawn option values (FR-016).
 * The success flash must describe what happened (it used to always read "No action applied").
 */
class LadderSetupSpawnOptionTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;
    private User $admin;
    private SpawnOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ladder = Ladder::factory()->create();

        $this->admin = new User();
        $this->admin->name = 'LadderAdmin';
        $this->admin->email = 'ladder-admin-' . uniqid() . '@test.com';
        $this->admin->password = 'x';
        $this->admin->save();

        $la = LadderAdmin::findOrCreate($this->admin->id, $this->ladder->id);
        $la->admin = true;
        $la->moderator = true;
        $la->tester = false;
        $la->save();

        $this->option = SpawnOption::makeOne(1, 'GameSpeed', 'Settings', 'GameSpeed');
        $this->option->save();
    }

    private function postOptval(array $data)
    {
        return $this->actingAs($this->admin)
            ->withoutMiddleware(VerifyCsrfToken::class)
            ->from('/admin/setup/' . $this->ladder->id . '/edit?tab=maps')
            ->post('/admin/setup/' . $this->ladder->id . '/optval', array_merge([
                'ladder_id' => $this->ladder->id,
                'qm_map_id' => '',
                'spawn_option_id' => $this->option->id,
            ], $data));
    }

    private function makeValue(string $value): SpawnOptionValue
    {
        $sov = new SpawnOptionValue();
        $sov->ladder_id = $this->ladder->id;
        $sov->spawn_option_id = $this->option->id;
        $sov->value_id = SpawnOptionString::findOrCreate($value)->id;
        $sov->save();

        return $sov;
    }

    // FR-016, FR-005
    public function test_adding_a_value_flashes_updated(): void
    {
        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 1])
            ->assertRedirect('/admin/setup/' . $this->ladder->id . '/edit?tab=maps')
            ->assertSessionHas('success', 'Option has been updated.');

        $sov = SpawnOptionValue::where('ladder_id', $this->ladder->id)->first();
        $this->assertNotNull($sov);
        $this->assertSame('6', $sov->value->string);
    }

    // FR-016
    public function test_updating_a_value_flashes_updated(): void
    {
        $sov = $this->makeValue('6');

        $this->postOptval(['id' => $sov->id, 'value' => '5', 'update' => 1])
            ->assertSessionHas('success', 'Option has been updated.');

        $this->assertSame('5', $sov->fresh()->value->string);
    }

    // FR-016
    public function test_removing_a_value_flashes_deleted(): void
    {
        $sov = $this->makeValue('6');

        $this->postOptval(['id' => $sov->id, 'value' => '6', 'update' => 2])
            ->assertSessionHas('success', 'Option has been deleted.');

        $this->assertNull(SpawnOptionValue::find($sov->id));
    }

    // FR-016: removing a value that no longer exists shows an error instead of a server error
    public function test_removing_a_missing_value_flashes_error(): void
    {
        $sov = $this->makeValue('6');
        $id = $sov->id;
        $sov->delete();

        $this->postOptval(['id' => $id, 'value' => '6', 'update' => 2])
            ->assertRedirect('/admin/setup/' . $this->ladder->id . '/edit?tab=maps')
            ->assertSessionHas('error', 'Option not found, it may already have been removed.')
            ->assertSessionMissing('success');
    }

    private function makeQmMap(Ladder $ladder): QmMap
    {
        $pool = MapPool::factory()->create(['ladder_id' => $ladder->id]);
        $map = Map::factory()->create(['ladder_id' => $ladder->id]);

        return QmMap::factory()->create([
            'ladder_id' => $ladder->id,
            'map_pool_id' => $pool->id,
            'map_id' => $map->id,
            'description' => 'Test map',
            'valid' => 1,
            'bit_idx' => 0,
            'spawn_order' => '0,0',
            'allowed_sides' => '0,1',
        ]);
    }

    private function makeForeignValue(Ladder $otherLadder, string $value): SpawnOptionValue
    {
        $sov = new SpawnOptionValue();
        $sov->ladder_id = $otherLadder->id;
        $sov->spawn_option_id = $this->option->id;
        $sov->value_id = SpawnOptionString::findOrCreate($value)->id;
        $sov->save();

        return $sov;
    }

    // Security: a ladder admin cannot remove another ladder's spawn option
    public function test_cannot_remove_another_ladders_value(): void
    {
        $foreign = $this->makeForeignValue(Ladder::factory()->create(), '6');

        $this->postOptval(['id' => $foreign->id, 'value' => '6', 'update' => 2])
            ->assertSessionHas('error', 'Option not found, it may already have been removed.');

        $this->assertNotNull(SpawnOptionValue::find($foreign->id));
    }

    // Security: a ladder admin cannot update another ladder's spawn option
    public function test_cannot_update_another_ladders_value(): void
    {
        $other = Ladder::factory()->create();
        $foreign = $this->makeForeignValue($other, '6');

        $this->postOptval(['id' => $foreign->id, 'value' => '1', 'update' => 1])
            ->assertSessionHas('error', 'Option not found, it may already have been removed.');

        $foreign->refresh();
        $this->assertSame('6', $foreign->value->string);
        $this->assertEquals($other->id, $foreign->ladder_id);
        $this->assertSame(0, SpawnOptionValue::where('ladder_id', $this->ladder->id)->count());
    }

    // Security: the ladder_id field in the request is ignored; the URL decides the ladder
    public function test_new_value_is_created_on_the_url_ladder(): void
    {
        $other = Ladder::factory()->create();

        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 1, 'ladder_id' => $other->id])
            ->assertSessionHas('success', 'Option has been updated.');

        $this->assertSame(1, SpawnOptionValue::where('ladder_id', $this->ladder->id)->count());
        $this->assertSame(0, SpawnOptionValue::where('ladder_id', $other->id)->count());
    }

    // Security: cannot attach an option to another ladder's map
    public function test_cannot_add_value_to_another_ladders_map(): void
    {
        $foreignMap = $this->makeQmMap(Ladder::factory()->create());

        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 1, 'qm_map_id' => $foreignMap->id])
            ->assertSessionHas('error', 'Map not found on this ladder.');

        $this->assertSame(0, SpawnOptionValue::where('qm_map_id', $foreignMap->id)->count());
    }

    // Unchanged: the map pool edit page can still add, update and remove map options
    public function test_map_options_on_own_ladder_still_work(): void
    {
        $qmMap = $this->makeQmMap($this->ladder);
        $url = '/admin/setup/' . $this->ladder->id . '/mappool/' . $qmMap->map_pool_id . '/optval';
        $post = fn (array $data) => $this->actingAs($this->admin)
            ->withoutMiddleware(VerifyCsrfToken::class)
            ->post($url, array_merge(['ladder_id' => '', 'qm_map_id' => $qmMap->id, 'spawn_option_id' => $this->option->id], $data));

        $post(['id' => 'new', 'value' => '6', 'update' => 1])->assertSessionHas('success', 'Option has been updated.');
        $sov = SpawnOptionValue::where('qm_map_id', $qmMap->id)->first();
        $this->assertNotNull($sov);
        $this->assertNull($sov->ladder_id);

        $post(['id' => $sov->id, 'value' => '5', 'update' => 1])->assertSessionHas('success', 'Option has been updated.');
        $this->assertSame('5', $sov->fresh()->value->string);

        $post(['id' => $sov->id, 'value' => '5', 'update' => 2])->assertSessionHas('success', 'Option has been deleted.');
        $this->assertNull(SpawnOptionValue::find($sov->id));
    }

    // Validation: a missing or unknown spawn option is rejected instead of causing a SQL error
    public function test_missing_or_unknown_spawn_option_is_rejected(): void
    {
        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 1, 'spawn_option_id' => ''])
            ->assertRedirect()
            ->assertSessionHas('error', 'Spawn option not found.');

        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 1, 'spawn_option_id' => 99999])
            ->assertSessionHas('error', 'Spawn option not found.');

        $this->assertSame(0, SpawnOptionValue::where('ladder_id', $this->ladder->id)->count());
    }

    // Validation: an empty value is rejected
    public function test_empty_value_is_rejected(): void
    {
        $sov = $this->makeValue('6');

        $this->postOptval(['id' => $sov->id, 'value' => '', 'update' => 1])
            ->assertSessionHas('error', 'A value is required.');

        $this->assertSame('6', $sov->fresh()->value->string);
    }

    // An update keeps a map option on its map even if the request omits qm_map_id
    public function test_updating_a_map_option_keeps_its_scope(): void
    {
        $qmMap = $this->makeQmMap($this->ladder);
        $sov = new SpawnOptionValue();
        $sov->qm_map_id = $qmMap->id;
        $sov->spawn_option_id = $this->option->id;
        $sov->value_id = SpawnOptionString::findOrCreate('6')->id;
        $sov->save();

        $this->postOptval(['id' => $sov->id, 'value' => '5', 'update' => 1, 'qm_map_id' => ''])
            ->assertSessionHas('success', 'Option has been updated.');

        $sov = $sov->fresh();
        $this->assertSame($qmMap->id, (int) $sov->qm_map_id);
        $this->assertNull($sov->ladder_id);
        $this->assertSame('5', $sov->value->string);
    }

    // Security: another ladder's map option cannot be removed through this ladder's URL
    public function test_cannot_remove_another_ladders_map_option(): void
    {
        $foreignMap = $this->makeQmMap(Ladder::factory()->create());
        $sov = new SpawnOptionValue();
        $sov->qm_map_id = $foreignMap->id;
        $sov->spawn_option_id = $this->option->id;
        $sov->value_id = SpawnOptionString::findOrCreate('6')->id;
        $sov->save();

        $this->postOptval(['id' => $sov->id, 'value' => '6', 'update' => 2])
            ->assertSessionHas('error');

        $this->assertNotNull(SpawnOptionValue::find($sov->id));
    }

    // FR-016: Remove on the Add row ('new') is not offered, but must not crash if posted
    public function test_removing_new_flashes_error(): void
    {
        $this->postOptval(['id' => 'new', 'value' => '6', 'update' => 2])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, SpawnOptionValue::where('ladder_id', $this->ladder->id)->count());
    }
}
