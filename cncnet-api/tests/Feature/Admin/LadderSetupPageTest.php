<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\AdminController;
use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\QmLadderRules;
use App\Models\Side;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /admin/setup/{ladderId}/edit — tabbed ladder setup page.
 */
class LadderSetupPageTest extends TestCase
{
    use RefreshDatabase;

    private Ladder $ladder;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ladder = Ladder::factory()->create();
        $this->url = '/admin/setup/' . $this->ladder->id . '/edit';
    }

    private function makeUser(string $name, ?string $group = null): User
    {
        $user = new User();
        $user->name = $name;
        $user->email = strtolower($name) . '-' . uniqid() . '@test.com';
        $user->password = 'x';
        if ($group !== null)
            $user->group = $group;
        $user->save();

        return $user;
    }

    private function makeStaff(string $name, bool $admin, bool $moderator, bool $tester): User
    {
        $user = $this->makeUser($name);
        $la = LadderAdmin::findOrCreate($user->id, $this->ladder->id);
        $la->admin = $admin;
        $la->moderator = $moderator;
        $la->tester = $tester;
        $la->save();

        return $user;
    }

    private function ladderAdmin(): User
    {
        return $this->makeStaff('LadderAdmin', true, true, false);
    }

    private function makeRule(): QmLadderRules
    {
        return QmLadderRules::factory()->create([
            'ladder_id' => $this->ladder->id,
            'bail_time' => 60,
            'ladder_rules_message' => 'Be nice',
            'ladder_discord' => 'https://discord.gg/x',
            'match_ai_after_seconds' => 120,
            'max_active_players' => 2,
        ]);
    }

    private function assertTabActive(string $html, string $key): void
    {
        $this->assertMatchesRegularExpression(
            '/<button class="nav-link text-nowrap active[^"]*"\s+id="tab-' . preg_quote($key, '/') . '-btn"/',
            $html,
            "Tab button {$key} is not active"
        );
        $this->assertMatchesRegularExpression(
            '/id="tab-' . preg_quote($key, '/') . '-btn"[^>]*aria-selected="true"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<div class="tab-pane fade show active" id="tab-' . preg_quote($key, '/') . '"/',
            $html,
            "Tab pane {$key} is not active"
        );
        $this->assertSame(1, substr_count($html, 'aria-selected="true"'), 'Exactly one tab must be selected');
        $this->assertSame(1, substr_count($html, 'tab-pane fade show active'), 'Exactly one pane must be active');
    }

    // FR-001
    public function test_page_renders_all_eight_tabs_in_order(): void
    {
        $this->makeRule();

        $html = $this->actingAs($this->ladderAdmin())->get($this->url)->assertOk()->getContent();

        $positions = [];
        foreach (AdminController::LADDER_SETUP_TABS as $key => $label)
        {
            $this->assertStringContainsString('id="tab-' . $key . '-btn"', $html);
            $this->assertStringContainsString('id="tab-' . $key . '"', $html);
            $positions[] = strpos($html, 'id="tab-' . $key . '-btn"');
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Tabs are not in the specified order');
        $this->assertSame(
            ['General', 'Staff', 'Factions', 'Maps', 'Matchmaking', 'Scoring', 'Game & Client', 'Danger zone'],
            array_values(AdminController::LADDER_SETUP_TABS)
        );
    }

    // FR-002
    public function test_requested_tab_is_rendered_active(): void
    {
        $this->makeRule();

        $html = $this->actingAs($this->ladderAdmin())->get($this->url . '?tab=scoring')->assertOk()->getContent();

        $this->assertTabActive($html, 'scoring');
    }

    // FR-003
    public function test_missing_or_invalid_tab_falls_back_to_general(): void
    {
        $this->makeRule();
        $admin = $this->ladderAdmin();

        foreach (['', '?tab=bogus', '?tab=' . urlencode('<script>alert(1)</script>'), '?tab[]=scoring'] as $query)
        {
            $html = $this->actingAs($admin)->get($this->url . $query)->assertOk()->getContent();
            $this->assertTabActive($html, 'general');
            $this->assertStringNotContainsString('bogus', $html);
            $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
            $this->assertStringNotContainsString('&lt;script&gt;alert(1)', $html);
        }
    }

    // FR-006
    public function test_flash_message_is_above_the_tab_bar(): void
    {
        $html = $this->actingAs($this->ladderAdmin())
            ->withSession(['success' => 'Changes Saved'])
            ->get($this->url . '?tab=danger')
            ->assertOk()
            ->getContent();

        $this->assertLessThan(strpos($html, 'id="ladderSetupTabs"'), strpos($html, 'Changes Saved'));
    }

    // FR-020
    public function test_page_without_qm_rules_shows_enable_button_on_qm_tabs(): void
    {
        $html = $this->actingAs($this->ladderAdmin())->get($this->url . '?tab=matchmaking')->assertOk()->getContent();

        $this->assertTabActive($html, 'matchmaking');
        $this->assertStringContainsString('Quick Match is not enabled for this ladder', $html);
        // Matchmaking, Scoring, Game & Client, Danger zone each carry the button
        $this->assertSame(4, substr_count($html, 'Enable QuickMatch</button>'));
        $this->assertStringNotContainsString('name="wol_k"', $html);
        $this->assertStringNotContainsString('name="allowed_sides_present"', $html);
        $this->assertStringNotContainsString('id="deleteQmRulesBtn"', $html);
    }

    public function test_maps_pane_shows_team_map_unlock_games_value(): void
    {
        $this->makeRule()->update(['team_map_unlock_games' => 25]);

        $html = $this->actingAs($this->ladderAdmin())->get($this->url)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="team_map_unlock_games"[^>]*value="25"/s', $this->pane($html, 'maps'));
    }

    // FR-013, FR-017, FR-018, FR-021, FR-022, FR-027
    public function test_page_with_qm_rules_has_one_form_per_section(): void
    {
        $this->makeRule();

        $html = $this->actingAs($this->ladderAdmin())->get($this->url)->assertOk()->getContent();

        $sections = [
            'factions' => ['allowed_sides_present', 'all_sides'],
            'maps' => ['map_vetoes', 'reduce_map_repeats', 'use_elo_map_picker', 'show_map_preview', 'team_map_unlock_games'],
            'matchmaking' => ['player_count', 'match_ai_after_seconds', 'max_difference', 'rating_per_second', 'max_points_difference', 'points_per_second', 'restricted_elo_range', 'restricted_assumed_elo', 'point_filter_rank_threshold', 'tier2_rating', 'max_active_players'],
            'scoring' => ['wol_k', 'upset_k', 'upset_k_loser_multiplier', 'fixed_points', 'no_negative_points'],
            'game-client' => ['bail_time', 'bail_fps', 'replays', 'ladder_rules_message', 'ladder_discord'],
        ];

        $allFields = array_merge(...array_values($sections));
        foreach ($sections as $tab => $fields)
        {
            $pane = $this->pane($html, $tab);
            $this->assertSame(1, substr_count($pane, 'action="rules"'), "{$tab} must have exactly one rules form");
            foreach ($allFields as $field)
            {
                $expected = in_array($field, $fields) ? 1 : 0;
                $this->assertSame($expected, preg_match('/name="' . $field . '"/', $pane), "{$tab}: field {$field}");
            }
        }

        // hidden 0 precedes the checkbox (FR-025)
        $this->assertMatchesRegularExpression('/name="use_elo_map_picker" value="0".*?name="use_elo_map_picker" value="1"/s', $this->pane($html, 'maps'));

        // Delete only on the Danger zone tab (FR-021, FR-022)
        $this->assertSame(1, substr_count($html, 'id="deleteQmRulesBtn"'));
        $this->assertStringContainsString('id="deleteQmRulesBtn"', $this->pane($html, 'danger'));
        $this->assertStringContainsString('confirm(', $this->pane($html, 'danger'));

        // No input for the deprecated field (FR-027)
        $this->assertStringNotContainsString('use_ranked_map_picker', $html);

        // Tooltips kept (FR-019)
        $this->assertStringContainsString('the winner may gain up to upset_k bonus points', $this->pane($html, 'scoring'));
        $this->assertStringContainsString('Bail Time (seconds)', $html);
        $this->assertStringContainsString('Match AI after (seconds)', $html);
    }

    public function test_matchmaking_tab_explains_zero_range_keeps_users_locked(): void
    {
        $this->makeRule();

        $this->actingAs($this->ladderAdmin())->get($this->url . '?tab=matchmaking')->assertOk()
            ->assertSee('Restricted player ELO range')
            ->assertSee('0 keeps them locked out.');
    }

    // FR-011, FR-012
    public function test_factions_tab_lists_sides_and_prefills_next_index(): void
    {
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 0, 'name' => 'Allies']);
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 9, 'name' => 'Soviet']);

        $pane = $this->pane($this->actingAs($this->ladderAdmin())->get($this->url . '?tab=factions')->getContent(), 'factions');

        $this->assertTrue(strpos($pane, 'Allies') < strpos($pane, 'Soviet'));
        $this->assertSame(2, substr_count($pane, 'action="remSide"'));
        $this->assertStringContainsString('name="local_id" value="9"', $pane);
        $this->assertMatchesRegularExpression('/id="add_side_local_id"[^>]*value="10"/', $pane);
    }

    // FR-013: stored lists with spaces ("0, 1") still check the right boxes, so saving does not drop sides
    public function test_allowed_sides_with_spaces_are_checked(): void
    {
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 0, 'name' => 'Allies']);
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 1, 'name' => 'Soviet']);
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 2, 'name' => 'Yuri']);
        $rule = $this->makeRule();
        $rule->allowed_sides = '0, 1';
        $rule->save();

        $pane = $this->pane($this->actingAs($this->ladderAdmin())->get($this->url . '?tab=factions')->getContent(), 'factions');

        $this->assertMatchesRegularExpression('/name="allowed_sides\[\]"\s+value="0"\s+checked/', $pane);
        $this->assertMatchesRegularExpression('/name="allowed_sides\[\]"\s+value="1"\s+checked/', $pane);
        $this->assertDoesNotMatchRegularExpression('/name="allowed_sides\[\]"\s+value="2"\s+checked/', $pane);
    }

    // FR-012 (no sides yet: first index is 0)
    public function test_next_side_index_is_zero_without_sides(): void
    {
        $pane = $this->pane($this->actingAs($this->ladderAdmin())->get($this->url)->getContent(), 'factions');

        $this->assertMatchesRegularExpression('/id="add_side_local_id"[^>]*value="0"/', $pane);
    }

    // FR-008
    public function test_ladder_moderator_sees_no_alerts_card(): void
    {
        $mod = $this->makeStaff('LadderMod', false, true, false);

        $html = $this->actingAs($mod)->get($this->url)->assertOk()->getContent();

        $this->assertStringNotContainsString('id="alertList"', $html);
        $this->assertStringNotContainsString('ladderAlerts', $html);
    }

    // FR-008
    public function test_ladder_admin_sees_alerts_card(): void
    {
        $html = $this->actingAs($this->ladderAdmin())->get($this->url)->assertOk()->getContent();

        $this->assertStringContainsString('id="alertList"', $this->pane($html, 'general'));
    }

    // FR-009
    public function test_staff_permissions_for_ladder_admin_and_moderator(): void
    {
        $this->makeStaff('OtherAdmin', true, true, false);
        $this->makeStaff('SomeMod', false, true, false);
        $this->makeStaff('SomeTester', false, false, true);

        // Ladder admin (not God)
        $pane = $this->pane($this->actingAs($this->ladderAdmin())->get($this->url)->getContent(), 'staff');
        $admins = $this->section($pane, 'admin');
        $this->assertStringContainsString('OtherAdmin', $admins);
        $this->assertStringNotContainsString('Remove', $admins);
        $this->assertStringNotContainsString('@test.com', $admins);
        $this->assertStringNotContainsString('add/admin', $admins);
        $this->assertStringContainsString('remove/moderator', $this->section($pane, 'moderator'));
        $this->assertStringContainsString('add/moderator', $this->section($pane, 'moderator'));
        $this->assertStringNotContainsString('@test.com', $this->section($pane, 'moderator'));
        $this->assertStringContainsString('remove/tester', $this->section($pane, 'tester'));
        $this->assertStringContainsString('@test.com', $this->section($pane, 'tester'));

        // Ladder moderator
        $mod = $this->makeStaff('LadderMod', false, true, false);
        $pane = $this->pane($this->actingAs($mod)->get($this->url)->getContent(), 'staff');
        $this->assertStringNotContainsString('remove/admin', $pane);
        $this->assertStringNotContainsString('remove/moderator', $pane);
        $this->assertStringNotContainsString('add/moderator', $pane);
        $this->assertStringContainsString('remove/tester', $pane);
        $this->assertStringContainsString('add/tester', $pane);
    }

    // FR-009
    public function test_god_sees_all_staff_actions_and_emails(): void
    {
        $this->makeStaff('OtherAdmin', true, true, false);
        $this->makeStaff('SomeMod', false, true, false);
        $god = $this->makeUser('God', User::God);

        $pane = $this->pane($this->actingAs($god)->get($this->url)->assertOk()->getContent(), 'staff');

        foreach (['admin', 'moderator', 'tester'] as $key)
        {
            $section = $this->section($pane, $key);
            $this->assertStringContainsString('add/' . $key, $section);
        }
        $this->assertStringContainsString('remove/admin', $this->section($pane, 'admin'));
        $this->assertStringContainsString('@test.com', $this->section($pane, 'admin'));
        $this->assertStringContainsString('@test.com', $this->section($pane, 'moderator'));
    }

    // NFR-002
    public function test_no_duplicate_ids_and_all_labels_resolve(): void
    {
        $this->makeRule();
        $this->makeStaff('OtherAdmin', true, true, false);
        $this->makeStaff('SomeMod', false, true, false);
        $this->makeStaff('SomeTester', false, false, true);
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 0, 'name' => 'Allies']);
        Side::create(['ladder_id' => $this->ladder->id, 'local_id' => 1, 'name' => 'Soviet']);
        $god = $this->makeUser('God', User::God);

        $html = $this->actingAs($god)->get($this->url)->assertOk()->getContent();
        $content = $this->between($html, '<div class="ladder-admin ladder-setup">', '@section-end') ?? $html;

        preg_match_all('/\sid="([^"]+)"/', $content, $ids);
        $counts = array_count_values($ids[1]);
        $duplicates = array_keys(array_filter($counts, fn ($c) => $c > 1));
        $this->assertSame([], $duplicates, 'Duplicate ids: ' . implode(', ', $duplicates));

        preg_match_all('/<label[^>]*\sfor="([^"]+)"/', $content, $fors);
        foreach ($fors[1] as $for)
        {
            $this->assertArrayHasKey($for, $counts, "label for=\"{$for}\" has no matching element");
        }
    }

    // NFR-005
    public function test_views_do_not_query_the_database(): void
    {
        $files = array_merge(
            [resource_path('views/admin/ladder-setup.blade.php')],
            glob(resource_path('views/admin/ladder-setup/*.blade.php'))
        );
        // shell + 8 tab partials + _qm-disabled + _spawn-option-row
        $this->assertCount(11, $files);

        foreach ($files as $file)
        {
            $source = file_get_contents($file);
            foreach (['->get()', '::where(', '->max('] as $needle)
            {
                $this->assertStringNotContainsString($needle, $source, basename($file) . " contains {$needle}");
            }
        }
    }

    private function pane(string $html, string $key): string
    {
        $start = strpos($html, '<div class="tab-pane fade');
        $start = strpos($html, 'id="tab-' . $key . '"', $start);
        $this->assertNotFalse($start, "Pane {$key} not found");
        $next = strpos($html, '<div class="tab-pane fade', $start);
        $end = $next === false ? strpos($html, 'id="newMapPool"', $start) : $next;

        return substr($html, $start, $end - $start);
    }

    private function section(string $pane, string $key): string
    {
        $start = strpos($pane, 'id="staff-' . $key . '"');
        $this->assertNotFalse($start, "Staff section {$key} not found");
        $next = strpos($pane, 'id="staff-', $start + 1);

        return substr($pane, $start, ($next === false ? strlen($pane) : $next) - $start);
    }

    private function between(string $html, string $from, string $to): ?string
    {
        $start = strpos($html, $from);
        if ($start === false)
            return null;
        $end = strpos($html, $to, $start);

        return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
    }
}
