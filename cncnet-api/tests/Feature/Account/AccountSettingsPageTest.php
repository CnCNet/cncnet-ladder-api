<?php

namespace Tests\Feature\Account;

use App\Models\Ladder;
use App\Models\QmLadderRules;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /account/settings — tabbed account settings page.
 */
class AccountSettingsPageTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private const URL = '/account/settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function assertTabActive(string $html, string $key): void
    {
        $this->assertMatchesRegularExpression(
            '/<button class="nav-link text-nowrap active"\s+id="tab-' . preg_quote($key, '/') . '-btn"/',
            $html,
            "Tab button {$key} is not active"
        );
        $this->assertMatchesRegularExpression(
            '/<button class="nav-link text-nowrap active"\s+id="tab-' . preg_quote($key, '/') . '-btn"[^>]*aria-selected="true"/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<div class="tab-pane fade show active" id="tab-' . preg_quote($key, '/') . '"/',
            $html,
            "Tab pane {$key} is not active"
        );
    }

    private function assertChecked(string $html, string $id, bool $checked): void
    {
        preg_match('/<input[^>]*id="' . preg_quote($id, '/') . '"[^>]*>/s', $html, $m);
        $this->assertNotEmpty($m, "Input {$id} not found");
        $this->assertSame($checked, str_contains($m[0], 'checked'), "Input {$id} checked state");
    }

    private function ladderWithUnlock(string $name, int $games): \App\Models\Ladder
    {
        $ladder = \App\Models\Ladder::factory()->create(['name' => $name]);
        \App\Models\QmLadderRules::factory()->create(['ladder_id' => $ladder->id, 'team_map_unlock_games' => $games]);

        return $ladder;
    }

    private function recordGames(\App\Models\Ladder $ladder, User $user, int $n): void
    {
        $player = \App\Models\Player::create(['user_id' => $user->id, 'username' => $user->name . 'P', 'ladder_id' => $ladder->id]);
        for ($i = 0; $i < $n; $i++)
        {
            $gameId = \Illuminate\Support\Facades\DB::table('games')->insertGetId(['ladder_history_id' => 0]);
            $reportId = \Illuminate\Support\Facades\DB::table('game_reports')->insertGetId(['game_id' => $gameId, 'player_id' => $player->id, 'valid' => 1, 'best_report' => 1]);
            \Illuminate\Support\Facades\DB::table('player_game_reports')->insert(['game_id' => $gameId, 'game_report_id' => $reportId, 'player_id' => $player->id, 'spectator' => 0]);
        }
    }

    public function test_team_map_pool_select_shows_stored_preference(): void
    {
        $user = $this->makeUser('TeamPref', User::User);
        $this->makeSettings($user, ['team_max_map_tier' => 2]);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select id="settings_team_max_map_tier" name="team_max_map_tier"/', $html);
        $this->assertMatchesRegularExpression('/<option value="2"\s+selected/', $html);
        foreach (['Tier 1 only', 'Tiers 1–2', 'All maps'] as $label)
            $this->assertStringContainsString($label, $html);
    }

    public function test_team_map_pool_lists_ladders_with_unlock_threshold(): void
    {
        $this->ladderWithUnlock('Red Alert 2 2v2', 25);
        $user = $this->makeUser('TeamList', User::User);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertStringContainsString('Red Alert 2 2v2: 0 / 25 games, Tier 1 maps only for now', $html);
    }

    public function test_team_map_pool_does_not_list_private_ladders(): void
    {
        $this->ladderWithUnlock('Red Alert 2 2v2', 25);
        $this->ladderWithUnlock('Secret 2v2', 25)->forceFill(['private' => true])->save();
        $user = $this->makeUser('TeamPrivate', User::User);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertStringContainsString('Red Alert 2 2v2: 0 / 25 games', $html);
        $this->assertStringNotContainsString('Secret 2v2', $html);
    }

    public function test_team_map_pool_shows_progress_while_locked(): void
    {
        $ladder = $this->ladderWithUnlock('Red Alert 2 2v2', 25);
        $user = $this->makeUser('TeamLocked', User::User);
        $this->makeSettings($user);
        $this->recordGames($ladder, $user, 12);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertStringContainsString('Red Alert 2 2v2: 12 / 25 games, Tier 1 maps only for now', $html);
    }

    public function test_team_map_pool_shows_unlocked_at_threshold(): void
    {
        $ladder = $this->ladderWithUnlock('Red Alert 2 2v2', 25);
        $user = $this->makeUser('TeamUnlocked', User::User);
        $this->makeSettings($user);
        $this->recordGames($ladder, $user, 25);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertStringContainsString('Red Alert 2 2v2: all maps unlocked', $html);
        $this->assertStringNotContainsString('Tier 1 maps only for now', $html);
    }

    public function test_team_map_pool_defaults_to_all_maps_without_settings_row(): void
    {
        $user = $this->makeUser('TeamNoRow', User::User);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value=""\s+selected/', $html);
    }

    public function test_team_map_pool_renders_when_no_ladder_has_threshold(): void
    {
        $user = $this->makeUser('TeamNone', User::User);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertStringContainsString('Team Ladder Map Pool', $html);
        $this->assertStringNotContainsString('Your progress:', $html);
    }

    // FR-001
    public function test_non_observer_sees_four_tabs_in_order(): void
    {
        $user = $this->makeUser('Normal', User::User);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        preg_match_all('/id="tab-([a-z-]+)-btn"/', $html, $m);
        $this->assertSame(['profile', 'social', 'quick-match', 'account'], $m[1]);

        foreach (['profile', 'social', 'quick-match', 'account'] as $key)
            $this->assertStringContainsString('id="tab-' . $key . '"', $html);

        $this->assertStringNotContainsString('id="tab-observer"', $html);
        $this->assertStringNotContainsString('name="observer_mode"', $html);
    }

    // FR-001, FR-019
    public function test_observer_sees_observer_tab_last(): void
    {
        $user = $this->makeUser('Obs', User::Observer);
        $this->makeSettings($user, ['observer_mode' => null]);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        preg_match_all('/id="tab-([a-z-]+)-btn"/', $html, $m);
        $this->assertSame(['profile', 'social', 'quick-match', 'observer', 'account'], $m[1]);

        // Play Only checked when observer_mode is null
        $this->assertChecked($html, 'settings_observer_mode_play', true);
        $this->assertChecked($html, 'settings_observer_mode_observe_only', false);
    }

    // FR-002
    public function test_tab_query_renders_that_tab_active(): void
    {
        $user = $this->makeUser('Tab');
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertTabActive($html, 'quick-match');
        $this->assertStringNotContainsString('class="tab-pane fade show active" id="tab-profile"', $html);
    }

    public function test_account_tab_query_renders_the_account_tab_active(): void
    {
        $user = $this->makeUser('Acct');
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=account')->assertOk()->getContent();

        $this->assertTabActive($html, 'account');
    }

    // FR-003
    public function test_invalid_tab_falls_back_to_profile_without_echo(): void
    {
        $user = $this->makeUser('Bad');
        $this->makeSettings($user);

        foreach (['', '?tab=bogus', '?tab=%3Cscript%3Ealert(1)%3C/script%3E', '?tab[]=x'] as $query)
        {
            $html = $this->actingAs($user)->get(self::URL . $query)->assertOk()->getContent();

            $this->assertTabActive($html, 'profile');
            $this->assertStringNotContainsString('bogus', $html);
            $this->assertStringNotContainsString('<script>alert(1)', $html);
        }
    }

    // FR-003: a non-observer cannot open the Observer tab
    public function test_non_observer_observer_tab_falls_back_to_profile(): void
    {
        $user = $this->makeUser('NoObs', User::User);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL . '?tab=observer')->assertOk()->getContent();

        $this->assertTabActive($html, 'profile');
        $this->assertStringNotContainsString('id="tab-observer"', $html);
    }

    // FR-012
    public function test_upload_not_allowed_shows_message_and_no_picker(): void
    {
        $user = $this->makeUser('NoUpload', null, ['avatar_upload_allowed' => false]);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        $this->assertStringContainsString('Avatar and emoji uploads are disabled for this account.', $html);
        $this->assertStringNotContainsString('emoji-picker-element', $html);
        $this->assertStringNotContainsString('name="avatar"', $html);
        $this->assertStringNotContainsString('id="emojiModal"', $html);
    }

    // FR-009, FR-011, FR-012: uploads allowed
    public function test_upload_allowed_shows_avatar_and_emoji_picker(): void
    {
        $user = $this->makeUser('Upload');
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        $this->assertStringContainsString('emoji-picker-element@1.29.1', $html);
        $this->assertStringContainsString('name="avatar"', $html);
        $this->assertStringContainsString('form="profileSettingsForm"', $html);
        // No avatar yet: no "Remove avatar"
        $this->assertStringNotContainsString('name="removeAvatar"', $html);
    }

    // FR-027
    public function test_user_without_settings_row_gets_defaults(): void
    {
        $user = $this->makeUser('NoRow');

        $html = $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();

        $this->assertChecked($html, 'settings_match_ai', true);
        $this->assertChecked($html, 'settings_disabled_point_filter', false);
        $this->assertChecked($html, 'settings_match_any_map', false);
        $this->assertChecked($html, 'settings_skip_score_screen', false);
        $this->assertChecked($html, 'settings_is_anonymous', false);
        $this->assertNull($this->settingsOf($user));
    }

    // FR-010
    public function test_page_shows_avatar_limit_from_constant(): void
    {
        $user = $this->makeUser('Limit');
        $this->makeSettings($user);

        $this->actingAs($user)->get(self::URL)->assertOk()->assertSee('Max file size: 2 MB');
    }

    // FR-018
    public function test_ai_bot_text_names_league(): void
    {
        $user = $this->makeUser('League');
        $this->makeSettings($user);

        $this->actingAs($user)->get(self::URL)->assertOk()
            ->assertSee(\App\Helpers\LeagueHelper::getLeagueNameByTier(2));
    }

    // FR-021: every checkbox has a hidden 0 before it
    public function test_checkboxes_have_hidden_zero_inputs(): void
    {
        $user = $this->makeUser('Hidden', null, ['avatar_path' => 'avatars/1/x.png']);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        foreach (['is_anonymous', 'match_ai', 'disabledPointFilter', 'match_any_map', 'skip_score_screen', 'removeAvatar', 'remove_emoji'] as $name)
        {
            $this->assertMatchesRegularExpression(
                '/<input type="hidden" name="' . $name . '" value="0">\s*<input[^>]*type="checkbox"[^>]*name="' . $name . '" value="1"/s',
                $html,
                "Checkbox {$name} lacks its hidden 0 input"
            );
        }
    }

    // NFR-002: no duplicate ids; every label[for] resolves
    public function test_no_duplicate_ids_and_labels_resolve(): void
    {
        $user = $this->makeUser('Ids', User::Observer, ['avatar_path' => 'avatars/1/x.png', 'emoji' => json_encode('🔥')]);
        $this->makeSettings($user);

        $html = $this->actingAs($user)->get(self::URL)->assertOk()->getContent();

        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);

        $section = $xpath->query('//section[contains(@class, "account-settings")]')->item(0);
        $this->assertNotNull($section);

        $ids = [];
        foreach ($xpath->query('.//*[@id]', $section) as $el)
            $ids[] = $el->getAttribute('id');
        $this->assertSame([], array_keys(array_filter(array_count_values($ids), fn ($n) => $n > 1)), 'Duplicate ids');

        foreach ($xpath->query('.//label[@for]', $section) as $label)
            $this->assertContains($label->getAttribute('for'), $ids, 'Broken label[for]');
    }

    public function test_point_filter_card_explains_1v1_and_2v2(): void
    {
        $user = $this->makeUser('Normal', User::User);
        $this->makeSettings($user);

        $this->actingAs($user)->get(self::URL . '?tab=quick-match')
            ->assertOk()
            ->assertSee('1v1 and 2v2')
            ->assertSee('In 2v2, the point check is only skipped between players who have both disabled it')
            ->assertSee('Advanced players only!', false)
            ->assertSee('id="settings_disabled_point_filter"', false)
            ->assertSee('name="disabledPointFilter"', false);
    }

    // NFR-001: route middleware unchanged
    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(self::URL)->assertRedirect();
        $this->assertGuest();
    }

    public function test_locked_user_sees_ranked_2v2_locked_notice(): void
    {
        $user = $this->makeUser('Locked');
        $this->makeSettings($user, ['unrestricted_2v2' => 0]);

        $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()
            ->assertSee('Ranked 2v2 locked')
            ->assertSee('not a ban')
            ->assertSee('practice in unranked 2v2')
            ->assertSee('<a href="https://discord.gg/grHVS7DZsJ" target="_blank" rel="noopener noreferrer">CnCNet Discord</a>', false)
            ->assertDontSee('name="unrestricted_2v2"', false);
    }

    public function test_allowed_user_does_not_see_ranked_2v2_locked_notice(): void
    {
        $user = $this->makeUser('Allowed');
        $this->makeSettings($user, ['unrestricted_2v2' => 1]);

        $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()
            ->assertDontSee('Ranked 2v2 locked')
            ->assertDontSee('practice in unranked 2v2');
    }

    public function test_user_without_settings_row_does_not_see_ranked_2v2_locked_notice(): void
    {
        $user = $this->makeUser('NoRowLock');

        $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()
            ->assertDontSee('Ranked 2v2 locked');
        $this->assertNull($this->settingsOf($user));
    }

    private function make2v2Ladder(string $name, int $range, bool $private = false): void
    {
        $ladder = Ladder::factory()->create(['name' => $name, 'private' => $private]);
        $ladder->ladder_type = Ladder::TWO_VS_TWO;
        $ladder->save();
        QmLadderRules::factory()->create(['ladder_id' => $ladder->id, 'restricted_elo_range' => $range]);
    }

    private function quickMatchTab(User $user): string
    {
        return $this->actingAs($user)->get(self::URL . '?tab=quick-match')->assertOk()->getContent();
    }

    public function test_flagged_user_sees_limited_and_locked_2v2_ladders(): void
    {
        $this->make2v2Ladder('Alpha 2v2', 200);
        $this->make2v2Ladder('Beta 2v2', 0);
        $user = $this->makeUser('Flagged');
        $this->makeSettings($user, ['unrestricted_2v2' => 0]);

        $html = $this->quickMatchTab($user);

        $this->assertStringContainsString('Ranked 2v2 limited matchmaking', $html);
        $this->assertStringContainsString('You can play ranked 2v2 on Alpha 2v2.', $html);
        $this->assertStringContainsString('may wait longer', $html);
        $this->assertStringContainsString('not a ban', $html);
        $this->assertStringContainsString('https://discord.gg/grHVS7DZsJ', $html);
        $this->assertStringContainsString('Still locked for your account: Beta 2v2.', $html);
        $this->assertStringNotContainsString('Ranked 2v2 locked', $html);
    }

    public function test_flagged_user_sees_locked_notice_when_no_ladder_has_a_range(): void
    {
        $this->make2v2Ladder('Beta 2v2', 0);
        $user = $this->makeUser('Flagged');
        $this->makeSettings($user, ['unrestricted_2v2' => 0]);

        $html = $this->quickMatchTab($user);

        $this->assertStringContainsString('Ranked 2v2 locked', $html);
        $this->assertStringNotContainsString('Ranked 2v2 limited matchmaking', $html);
    }

    public function test_unflagged_user_sees_no_2v2_notice_when_a_ladder_has_a_range(): void
    {
        $this->make2v2Ladder('Alpha 2v2', 200);
        $allowed = $this->makeUser('Allowed');
        $this->makeSettings($allowed, ['unrestricted_2v2' => 1]);

        foreach ([$allowed, $this->makeUser('NoSettings')] as $user)
        {
            $html = $this->quickMatchTab($user);

            $this->assertStringNotContainsString('Ranked 2v2 locked', $html);
            $this->assertStringNotContainsString('Ranked 2v2 limited matchmaking', $html);
        }
    }

    public function test_private_2v2_ladder_is_not_named_in_notice(): void
    {
        $this->make2v2Ladder('Alpha 2v2', 200);
        $this->make2v2Ladder('Secret 2v2', 200, true);
        $user = $this->makeUser('Flagged');
        $this->makeSettings($user, ['unrestricted_2v2' => 0]);

        $html = $this->quickMatchTab($user);

        $this->assertStringContainsString('Ranked 2v2 limited matchmaking', $html);
        $this->assertStringNotContainsString('Secret 2v2', $html);
    }
}
