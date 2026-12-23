<?php

namespace Tests\Feature\Account;

use App\Mail\AccountDeletionScheduledMail;
use App\Models\QmQueueEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AccountDeletionRequestTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private const SETTINGS = '/account/settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function requestDeletion(User $user, array $data = [])
    {
        return $this->actingAs($user)->from(self::SETTINGS . '?tab=account')
            ->post('/account/deletion', $data + ['password' => $user->name, 'confirm_deletion' => '1']);
    }

    private function schedule(User ...$users): void
    {
        foreach ($users as $user)
        {
            DB::table('users')->where('id', $user->id)->update([
                'deletion_requested_at' => '2026-12-03 10:00:00',
                'deletion_scheduled_for' => '2026-12-10 10:00:00',
            ]);
        }
    }

    private function deletionColumns(User $user): array
    {
        return array_map(
            fn ($v) => $v?->format('Y-m-d H:i:s'),
            $user->fresh()->only(['deletion_requested_at', 'deletion_scheduled_for'])
        );
    }

    public function test_account_pane_has_the_request_form_with_token_password_and_modal(): void
    {
        $user = $this->makeUser('bob');

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<form[^>]*action="/account/deletion"#', $html);
        $form = substr($html, strpos($html, 'action="/account/deletion"'));
        $this->assertStringContainsString('name="_token"', $form);
        $this->assertStringContainsString('name="password"', $form);
        $this->assertStringContainsString('id="accountDeletionModal"', $form);
        $this->assertStringContainsString('name="confirm_deletion"', $form);
    }

    public function test_valid_request_schedules_the_whole_group_sends_one_mail_and_flashes_the_date(): void
    {
        [$primary, $dup] = $this->makeGroup('u', 1);

        $response = $this->requestDeletion($primary, ['password' => 'up']);

        $response->assertRedirect(self::SETTINGS . '?tab=account');
        foreach ([$primary, $dup] as $u)
        {
            $this->assertSame(
                ['deletion_requested_at' => '2026-12-03 10:00:00', 'deletion_scheduled_for' => '2026-12-10 10:00:00'],
                $this->deletionColumns($u)
            );
            $this->assertNull($u->fresh()->anonymized_at);
        }
        Mail::assertSent(AccountDeletionScheduledMail::class, 1);
        Mail::assertSent(
            AccountDeletionScheduledMail::class,
            fn ($m) => $m->hasTo($primary->email) && str_contains($m->render(), '2026-12-10')
        );
        $this->assertStringContainsString('2026-12-10', session('success'));
    }

    public function test_account_tab_wraps_the_deletion_form_in_a_danger_zone(): void
    {
        $user = $this->makeUser('bob');

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertStringContainsString('class="danger-zone"', $html);
        $this->assertMatchesRegularExpression('#danger-zone-title">\s*<span[^>]*aria-hidden="true">warning</span>\s*Delete account#', $html);
        $this->assertStringNotContainsString('card border-danger', $html);
    }

    public function test_delete_button_is_disabled_and_linked_to_the_password_input(): void
    {
        $user = $this->makeUser('bob');

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button[^>]*id="deleteAccountButton"[^>]*\sdisabled#', $html);
        $this->assertMatchesRegularExpression('#<input id="deletion_password"[^>]*data-confirm-gate="\#deleteAccountButton"#', $html);
    }

    public function test_permanent_delete_button_is_disabled_and_linked_to_the_checkbox(): void
    {
        $user = $this->makeUser('bob');

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button[^>]*id="confirmDeleteAccountButton"[^>]*\sdisabled#', $html);
        $this->assertMatchesRegularExpression('#name="confirm_deletion"[^>]*data-confirm-gate="\#confirmDeleteAccountButton"#s', $html);
    }

    public function test_after_a_wrong_password_the_error_is_shown_and_the_delete_button_is_disabled_again(): void
    {
        $user = $this->makeUser('bob');

        $this->requestDeletion($user, ['password' => 'wrong'])->assertSessionHasErrors('password');
        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertStringContainsString('invalid-feedback', $html);
        $this->assertMatchesRegularExpression('#<button[^>]*id="deleteAccountButton"[^>]*\sdisabled#', $html);
    }

    public function test_pending_account_tab_has_no_danger_zone(): void
    {
        $user = $this->makeUser('bob');
        $this->schedule($user);

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();

        $this->assertStringNotContainsString('danger-zone', $html);
    }

    public function test_wrong_password_changes_nothing_and_sends_no_mail(): void
    {
        $user = $this->makeUser('bob');

        $response = $this->requestDeletion($user, ['password' => 'wrong']);

        $response->assertSessionHasErrors('password');
        $this->assertSame(['deletion_requested_at' => null, 'deletion_scheduled_for' => null], $this->deletionColumns($user));
        Mail::assertNothingSent();
    }

    public function test_missing_confirmation_changes_nothing_and_sends_no_mail(): void
    {
        $user = $this->makeUser('bob');

        $response = $this->requestDeletion($user, ['confirm_deletion' => null]);

        $response->assertSessionHasErrors('confirm_deletion');
        $this->assertSame(['deletion_requested_at' => null, 'deletion_scheduled_for' => null], $this->deletionColumns($user));
        Mail::assertNothingSent();
    }

    public function test_request_removes_the_groups_queue_entries_only(): void
    {
        [$primary, $dup] = $this->makeGroup('q', 1);
        $stranger = $this->makeUser('stranger');
        $ladder = $this->makeLadder(2);
        $history = $this->makeLadderHistory($ladder);
        $mine = $this->makePlayerForLadder('mine', $ladder, $dup);
        $theirs = $this->makePlayerForLadder('theirs', $ladder, $stranger);
        foreach ([$mine, $theirs] as $p)
        {
            $qmp = $this->makeQmMatchPlayer($p, $ladder);
            DB::table('qm_queue_entries')->insert([
                'qm_match_player_id' => $qmp->id, 'ladder_history_id' => $history->id,
                'rating' => 1, 'points' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->requestDeletion($primary, ['password' => 'qp']);

        $this->assertSame(1, QmQueueEntry::count());
        $this->assertSame($theirs->id, QmQueueEntry::first()->qmPlayer->player_id);
    }

    public function test_pending_account_pane_shows_the_date_and_cancel_form_without_a_password_input(): void
    {
        $user = $this->makeUser('bob');
        $this->schedule($user);

        $html = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->assertOk()->getContent();
        $pane = substr($html, strpos($html, 'id="tab-account"'));

        $this->assertStringContainsString('2026-12-10', $pane);
        $this->assertStringContainsString('action="/account/deletion/cancel"', $pane);
        $this->assertStringNotContainsString('name="password"', $pane);
    }

    public function test_repeat_request_keeps_the_date_and_sends_no_mail(): void
    {
        $user = $this->makeUser('bob');
        $this->schedule($user);
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 10, 0, 0, 'UTC'));

        $response = $this->requestDeletion($user);

        $response->assertSessionHas('info');
        $this->assertSame('2026-12-10 10:00:00', $this->deletionColumns($user)['deletion_scheduled_for']);
        Mail::assertNothingSent();
    }

    public function test_pending_user_can_log_in_and_sees_the_banner_on_pages(): void
    {
        $user = $this->makeUser('bob');
        $this->schedule($user);

        $this->post('/auth/login', ['email' => $user->email, 'password' => 'bob'])->assertRedirect('/account');
        $this->assertAuthenticatedAs($user);

        foreach (['/', '/account'] as $url)
        {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('Your account is scheduled for deletion on', $html);
            $this->assertStringContainsString('2026-12-10', $html);
            $this->assertMatchesRegularExpression('#<form[^>]*action="/account/deletion/cancel".*?name="_token"#s', $html);
        }
    }

    public function test_user_that_is_not_pending_sees_no_banner(): void
    {
        $user = $this->makeUser('bob');

        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('scheduled for deletion', $html);
    }

    public function test_cancel_clears_the_whole_group_banner_and_api_login_work_again(): void
    {
        [$primary, $dup] = $this->makeGroup('c', 1);
        $this->schedule($primary, $dup);

        $this->actingAs($primary)->post('/account/deletion/cancel')->assertRedirect();

        foreach ([$primary, $dup] as $u)
        {
            $this->assertSame(['deletion_requested_at' => null, 'deletion_scheduled_for' => null], $this->deletionColumns($u));
        }
        $this->assertStringNotContainsString('scheduled for deletion', $this->get('/')->getContent());
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $primary->email, 'password' => 'cp'])->assertStatus(200)->assertJsonStructure(['token']);
    }

    public function test_cancel_when_not_pending_changes_nothing(): void
    {
        $user = $this->makeUser('bob');

        $this->actingAs($user)->from('/account')->post('/account/deletion/cancel')->assertRedirect('/account');

        $this->assertSame(['deletion_requested_at' => null, 'deletion_scheduled_for' => null], $this->deletionColumns($user));
    }

    public function test_a_duplicates_pending_date_makes_the_primary_pending_and_the_primarys_cancel_clears_it(): void
    {
        [$primary, $dup] = $this->makeGroup('p', 1);
        $this->schedule($dup);

        $html = $this->actingAs($primary)->get('/')->getContent();
        $this->assertStringContainsString('2026-12-10', $html);
        $this->postJson('/api/v1/auth/login', ['email' => $primary->email, 'password' => 'pp'])
            ->assertStatus(403)->assertJson(['error' => 'account_pending_deletion']);

        $this->actingAs($primary)->post('/account/deletion/cancel');

        $this->assertNull($dup->fresh()->deletion_scheduled_for);
    }

    public function test_pending_users_public_player_profile_renders_with_the_original_name(): void
    {
        $user = $this->makeUser('bob');
        $ladder = $this->makeLadder(2);
        $history = $this->makeLadderHistory($ladder);
        $this->makePlayerWithGame($user, 'originalnick', $ladder, $history);
        $this->schedule($user);

        $response = $this->get("/ladder/{$history->short}/{$ladder->abbreviation}/player/originalnick");

        $response->assertOk();
        $this->assertStringContainsString('originalnick', $response->getContent());
    }

    public function test_guests_cannot_post_the_deletion_routes(): void
    {
        $this->post('/account/deletion')->assertRedirect('/auth/login');
        $this->post('/account/deletion/cancel')->assertRedirect('/auth/login');
    }

    public function test_forms_carry_a_csrf_token_and_routes_are_in_the_web_middleware_group(): void
    {
        $user = $this->makeUser('bob');

        $settings = $this->actingAs($user)->get(self::SETTINGS . '?tab=account')->getContent();
        $this->assertMatchesRegularExpression('#action="/account/deletion".*?name="_token"#s', $settings);

        $this->schedule($user);
        $pending = $this->actingAs($user->fresh())->get(self::SETTINGS . '?tab=account')->getContent();
        $this->assertMatchesRegularExpression('#action="/account/deletion/cancel".*?name="_token"#s', $pending);

        foreach (['account/deletion', 'account/deletion/cancel'] as $uri)
        {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/' . $uri, 'POST'));
            $this->assertContains('web', $route->gatherMiddleware());
            $this->assertContains('auth', $route->gatherMiddleware());
        }
    }

    public function test_settings_page_runs_one_pending_query_for_users_and_none_for_guests(): void
    {
        $user = $this->makeUser('bob');
        $count = fn () => collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'deletion_scheduled_for'))->count();

        DB::enableQueryLog();
        $this->actingAs($user)->get(self::SETTINGS)->assertOk();
        $this->assertSame(1, $count());

        DB::flushQueryLog();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get('/')->assertOk();
        $this->assertSame(0, $count());
    }
}
