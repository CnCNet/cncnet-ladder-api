<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\QmLadderRules;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /admin/setup/{ladderId}/rules — partial update behaviour (FR-023 – FR-029, NFR-006).
 */
class LadderSetupRulesTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;
    private User $admin;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ladder = Ladder::factory()->create();
        $this->url = '/admin/setup/' . $this->ladder->id . '/rules';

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
    }

    private function makeRule(array $attributes = []): QmLadderRules
    {
        return QmLadderRules::factory()->create(array_merge([
            'ladder_id' => $this->ladder->id,
            'bail_time' => 60,
            'ladder_rules_message' => 'Be nice',
            'ladder_discord' => 'https://discord.gg/x',
            'match_ai_after_seconds' => 120,
            'max_active_players' => 2,
        ], $attributes));
    }

    private function postRules(array $data)
    {
        return $this->actingAs($this->admin)
            ->withoutMiddleware(VerifyCsrfToken::class)
            ->from('/admin/setup/' . $this->ladder->id . '/edit?tab=scoring')
            ->post($this->url, $data);
    }

    // FR-023, FR-018
    public function test_posting_only_scoring_fields_leaves_other_fields_unchanged(): void
    {
        $rule = $this->makeRule(['wol_k' => 32, 'player_count' => 2, 'allowed_sides' => '0,1,2', 'use_elo_map_picker' => 1]);
        $before = $rule->fresh()->getAttributes();

        $this->postRules([
            'id' => $rule->id,
            'wol_k' => 40,
            'upset_k' => 21,
            'upset_k_loser_multiplier' => 0.5,
            'fixed_points' => 10,
            'no_negative_points' => 0,
        ])->assertRedirect('/admin/setup/' . $this->ladder->id . '/edit?tab=scoring')
          ->assertSessionHas('success', 'Changes Saved');

        $after = $rule->fresh()->getAttributes();
        $this->assertEquals(40, $after['wol_k']);
        $this->assertEquals(21, $after['upset_k']);
        $this->assertEquals(0.5, $after['upset_k_loser_multiplier']);
        $this->assertEquals(10, $after['fixed_points']);
        $this->assertEquals(0, $after['no_negative_points']);

        $changed = ['wol_k', 'upset_k', 'upset_k_loser_multiplier', 'fixed_points', 'no_negative_points', 'updated_at'];
        foreach ($before as $column => $value)
        {
            if (in_array($column, $changed))
                continue;
            $this->assertEquals($value, $after[$column], "Column {$column} changed");
        }
    }

    // FR-023
    public function test_single_field_update(): void
    {
        $rule = $this->makeRule(['player_count' => 2, 'wol_k' => 32, 'bail_time' => 60]);

        $this->postRules(['id' => $rule->id, 'wol_k' => 40]);

        $rule->refresh();
        $this->assertEquals(40, $rule->wol_k);
        $this->assertEquals(2, $rule->player_count);
        $this->assertEquals(60, $rule->bail_time);
    }

    // FR-024
    public function test_present_but_empty_field_is_stored_as_null(): void
    {
        $rule = $this->makeRule(['ladder_discord' => 'https://discord.gg/x']);

        $this->postRules([
            'id' => $rule->id,
            'bail_time' => 60,
            'bail_fps' => 30,
            'replays' => 0,
            'ladder_rules_message' => 'Be nice',
            'ladder_discord' => '',
        ])->assertSessionHas('success');

        // Laravel converts '' to null; the NOT NULL column on a non-strict connection
        // then stores ''. Either way the value is cleared, exactly as before this change.
        $this->assertEmpty($rule->fresh()->ladder_discord);
        $this->assertEquals('Be nice', $rule->fresh()->ladder_rules_message);
    }

    // FR-025
    public function test_use_elo_map_picker_untouched_when_absent(): void
    {
        $rule = $this->makeRule(['use_elo_map_picker' => 1]);

        $this->postRules(['id' => $rule->id, 'wol_k' => 40]);

        $this->assertTrue((bool) $rule->fresh()->use_elo_map_picker);
    }

    // FR-025
    public function test_use_elo_map_picker_checked_sets_true(): void
    {
        $rule = $this->makeRule(['use_elo_map_picker' => 0]);

        // hidden "0" followed by the checked box "1": PHP keeps the last value
        $this->postRules(['id' => $rule->id, 'map_vetoes' => 1, 'use_elo_map_picker' => '1']);

        $this->assertTrue((bool) $rule->fresh()->use_elo_map_picker);
    }

    // FR-025, FR-017
    public function test_use_elo_map_picker_unchecked_sets_false_and_leaves_other_fields(): void
    {
        $rule = $this->makeRule(['use_elo_map_picker' => 1, 'wol_k' => 64, 'player_count' => 2]);

        $this->postRules([
            'id' => $rule->id,
            'map_vetoes' => 2,
            'reduce_map_repeats' => 3,
            'show_map_preview' => 1,
            'use_elo_map_picker' => '0',
        ]);

        $rule->refresh();
        $this->assertFalse((bool) $rule->use_elo_map_picker);
        $this->assertEquals(2, $rule->map_vetoes);
        $this->assertEquals(3, $rule->reduce_map_repeats);
        $this->assertEquals(64, $rule->wol_k);
        $this->assertEquals(2, $rule->player_count);
    }

    // FR-026
    public function test_allowed_sides_untouched_without_marker(): void
    {
        $rule = $this->makeRule(['allowed_sides' => '0,1']);

        $this->postRules(['id' => $rule->id, 'wol_k' => 40]);

        $this->assertSame('0,1', $rule->fresh()->allowed_sides);
    }

    // FR-013, FR-026
    public function test_allowed_sides_saved_with_marker(): void
    {
        $rule = $this->makeRule(['allowed_sides' => '0,1,2', 'all_sides' => '0,1']);

        $this->postRules([
            'id' => $rule->id,
            'allowed_sides_present' => 1,
            'allowed_sides' => ['0', '1'],
            'all_sides' => '0,1',
        ]);

        $rule->refresh();
        $this->assertSame('0,1', $rule->allowed_sides);
        $this->assertSame('0,1', $rule->all_sides);
    }

    // FR-014, FR-026
    public function test_allowed_sides_all_unchecked_stores_empty_string_without_error(): void
    {
        $rule = $this->makeRule(['allowed_sides' => '0,1']);

        $this->postRules([
            'id' => $rule->id,
            'allowed_sides_present' => 1,
            'all_sides' => '0,1',
        ])->assertRedirect()->assertSessionHas('success', 'Changes Saved');

        $this->assertSame('', $rule->fresh()->allowed_sides);
    }

    // FR-027
    public function test_use_ranked_map_picker_is_never_written(): void
    {
        $rule = $this->makeRule(['use_ranked_map_picker' => 1]);

        $this->postRules([
            'id' => $rule->id,
            'map_vetoes' => 1,
            'use_elo_map_picker' => '0',
            'use_ranked_map_picker' => '0',
        ]);

        $this->assertTrue((bool) $rule->fresh()->use_ranked_map_picker);
    }

    // FR-023 (no mass assignment of unlisted columns)
    public function test_unlisted_columns_cannot_be_written(): void
    {
        $rule = $this->makeRule();
        $otherLadder = Ladder::factory()->create();

        $this->postRules(['id' => $rule->id, 'ladder_id' => $otherLadder->id, 'use_elo_points' => 0]);

        $rule->refresh();
        $this->assertEquals($this->ladder->id, $rule->ladder_id);
        $this->assertEquals(1, $rule->use_elo_points);
    }

    // FR-028
    public function test_new_creates_default_rules(): void
    {
        $this->postRules(['id' => 'new'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Default Quick Match rules added');

        $rule = QmLadderRules::where('ladder_id', $this->ladder->id)->first();
        $this->assertNotNull($rule);
        $this->assertEquals(QmLadderRules::newDefault($this->ladder->id)->wol_k, $rule->wol_k);
        $this->assertSame(0, (int) $rule->team_map_unlock_games);
        $this->assertSame(0, QmLadderRules::newDefault($this->ladder->id)->team_map_unlock_games);
    }

    public function test_team_map_unlock_games_saved(): void
    {
        $rule = $this->makeRule();
        $this->postRules(['id' => $rule->id, 'team_map_unlock_games' => 25])->assertSessionHas('success');
        $this->assertSame(25, (int) $rule->fresh()->team_map_unlock_games);
    }

    public function test_negative_team_map_unlock_games_stored_as_zero(): void
    {
        $rule = $this->makeRule(['team_map_unlock_games' => 25]);
        $this->postRules(['id' => $rule->id, 'team_map_unlock_games' => -5])->assertSessionHas('success');
        $this->assertSame(0, (int) $rule->fresh()->team_map_unlock_games);
    }

    public function test_empty_team_map_unlock_games_stored_as_zero(): void
    {
        $rule = $this->makeRule(['team_map_unlock_games' => 25]);
        $this->postRules(['id' => $rule->id, 'team_map_unlock_games' => ''])->assertSessionHas('success');
        $this->assertSame(0, (int) $rule->fresh()->team_map_unlock_games);
    }

    public function test_team_map_unlock_games_untouched_when_absent(): void
    {
        $rule = $this->makeRule(['team_map_unlock_games' => 25]);
        $this->postRules(['id' => $rule->id, 'wol_k' => 40])->assertSessionHas('success');
        $this->assertSame(25, (int) $rule->fresh()->team_map_unlock_games);
    }

    // FR-028, FR-021
    public function test_submit_delete_deletes_rules(): void
    {
        $rule = $this->makeRule();

        $this->postRules(['id' => $rule->id, 'submit' => 'delete'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Quick Match Rules have been deleted');

        $this->assertNull(QmLadderRules::find($rule->id));
    }

    // FR-029
    public function test_unknown_id_flashes_error_and_changes_nothing(): void
    {
        $rule = $this->makeRule(['wol_k' => 32]);

        $this->postRules(['id' => 99999, 'wol_k' => 1])
            ->assertRedirect()
            ->assertSessionHas('error', 'Error no ladder rules found');

        $this->assertEquals(32, $rule->fresh()->wol_k);
    }

    // Security: another ladder's rules id is treated as not found (FR-029)
    public function test_cannot_update_another_ladders_rules(): void
    {
        $foreign = QmLadderRules::factory()->create(['ladder_id' => Ladder::factory()->create()->id, 'wol_k' => 32]);

        $this->postRules(['id' => $foreign->id, 'wol_k' => 1])
            ->assertRedirect()
            ->assertSessionHas('error', 'Error no ladder rules found');

        $this->assertEquals(32, $foreign->fresh()->wol_k);
    }

    // Security: another ladder's rules cannot be deleted through this ladder's URL
    public function test_cannot_delete_another_ladders_rules(): void
    {
        $foreign = QmLadderRules::factory()->create(['ladder_id' => Ladder::factory()->create()->id]);

        $this->postRules(['id' => $foreign->id, 'submit' => 'delete'])
            ->assertSessionHas('error', 'Error no ladder rules found');

        $this->assertNotNull(QmLadderRules::find($foreign->id));
    }

    // A repeated "Enable QuickMatch" (double submit, stale tab) does not create a second set of rules
    public function test_new_does_not_duplicate_existing_rules(): void
    {
        $rule = $this->makeRule();

        $this->postRules(['id' => 'new'])
            ->assertRedirect()
            ->assertSessionHas('error', 'Quick Match rules already exist for this ladder');

        $this->assertSame(1, QmLadderRules::where('ladder_id', $this->ladder->id)->count());
        $this->assertNotNull($rule->fresh());
    }

    public function test_restricted_elo_range_is_saved(): void
    {
        $rule = $this->makeRule();

        $this->postRules(['id' => $rule->id, 'restricted_elo_range' => '200'])
            ->assertSessionHas('success', 'Changes Saved');

        $this->assertEquals(200, $rule->fresh()->restricted_elo_range);
    }

    public function test_invalid_restricted_elo_range_is_rejected_and_nothing_saved(): void
    {
        $rule = $this->makeRule(['restricted_elo_range' => 200, 'player_count' => 4]);

        foreach (['-1', '', 'abc', '1.5', '10001'] as $value)
        {
            $this->postRules(['id' => $rule->id, 'restricted_elo_range' => $value, 'player_count' => 2])
                ->assertSessionHasErrors('restricted_elo_range');

            $rule->refresh();
            $this->assertEquals(200, $rule->restricted_elo_range, "Value '{$value}' changed the range");
            $this->assertEquals(4, $rule->player_count, "Value '{$value}' saved other fields");
        }
    }

    public function test_restricted_assumed_elo_is_saved_and_validated(): void
    {
        $rule = $this->makeRule();
        $this->assertEquals(1100, $rule->fresh()->restricted_assumed_elo);

        $this->postRules(['id' => $rule->id, 'restricted_assumed_elo' => '1050'])
            ->assertSessionHas('success', 'Changes Saved');
        $this->assertEquals(1050, $rule->fresh()->restricted_assumed_elo);

        foreach (['-1', '', 'abc', '10001'] as $value)
        {
            $this->postRules(['id' => $rule->id, 'restricted_assumed_elo' => $value])
                ->assertSessionHasErrors('restricted_assumed_elo');
            $this->assertEquals(1050, $rule->fresh()->restricted_assumed_elo);
        }
    }

    public function test_restricted_elo_range_untouched_when_absent(): void
    {
        $rule = $this->makeRule(['restricted_elo_range' => 200]);

        $this->postRules(['id' => $rule->id, 'wol_k' => 40]);

        $this->assertEquals(200, $rule->fresh()->restricted_elo_range);
    }
}
