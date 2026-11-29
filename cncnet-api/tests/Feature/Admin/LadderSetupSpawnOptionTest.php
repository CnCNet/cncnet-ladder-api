<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderAdmin;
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
}
