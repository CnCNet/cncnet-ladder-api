<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LadderSetupMatchReportsTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;
    private User $admin;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ladder = Ladder::factory()->create();
        $this->base = '/admin/setup/' . $this->ladder->id;

        $this->admin = new User();
        $this->admin->name = 'LadderAdmin';
        $this->admin->email = 'ladder-admin@test.com';
        $this->admin->password = 'x';
        $this->admin->save();

        $la = LadderAdmin::findOrCreate($this->admin->id, $this->ladder->id);
        $la->admin = true;
        $la->moderator = true;
        $la->tester = false;
        $la->save();
    }

    private function save(array $extra = []): void
    {
        $this->actingAs($this->admin)->post($this->base . '/ladder', array_merge([
            'name' => $this->ladder->name,
            'abbreviation' => $this->ladder->abbreviation,
            'game' => $this->ladder->game,
            'clans_allowed' => 0,
            'game_object_schema_id' => $this->ladder->game_object_schema_id,
            'private' => 0,
        ], $extra))->assertRedirect("/admin/setup/{$this->ladder->id}/edit");
    }

    private function assertSelected(string $value): void
    {
        $html = $this->actingAs($this->admin)->get($this->base . '/edit')->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<select name="match_reports_enabled"[^>]*>(?:(?!<\/select>).)*<option value="' . $value . '"\s+selected/s',
            $html
        );
    }

    public function test_a_ladder_admin_turns_match_reports_on_and_off_and_the_page_shows_it(): void
    {
        $this->assertSelected('0');

        $this->save(['match_reports_enabled' => '1']);
        $this->assertTrue($this->ladder->fresh()->match_reports_enabled);
        $this->assertSelected('1');

        $this->save(['match_reports_enabled' => '0']);
        $this->assertFalse($this->ladder->fresh()->match_reports_enabled);
        $this->assertSelected('0');
    }

    public function test_saving_without_the_switch_keeps_its_value(): void
    {
        $this->save(['match_reports_enabled' => '1']);

        $this->save();

        $this->assertTrue($this->ladder->fresh()->match_reports_enabled);
    }
}
