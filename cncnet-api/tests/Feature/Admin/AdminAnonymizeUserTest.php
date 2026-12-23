<?php

namespace Tests\Feature\Admin;

use App\Actions\User\AnonymizeUserAction;
use App\DataTransferObjects\AnonymizationResult;
use App\Mail\AccountAnonymizedMail;
use App\Mail\AccountDeletionScheduledMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Account\AccountDeletionTestHelpers;
use Tests\TestCase;

class AdminAnonymizeUserTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
    }

    private function makeStaff(string $name, string $group): User
    {
        $user = $this->makeUser($name);
        DB::table('users')->where('id', $user->id)->update(['group' => $group]);

        return $user->fresh();
    }

    private function anonymizeUrl(User $user): string
    {
        return "/admin/users/edit/{$user->id}/anonymize";
    }

    private function anonymizedAt(User $user)
    {
        return $user->fresh()->anonymized_at;
    }

    public function test_edit_page_shows_the_button_a_modal_listing_the_group_and_the_form_action(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        [$target, $dup] = $this->makeGroup('t', 1);

        $html = $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()->getContent();

        $this->assertStringContainsString('Anonymize account', $html);
        $this->assertStringContainsString('id="anonymizeUserModal"', $html);
        $this->assertStringContainsString("#{$target->id} {$target->name}", $html);
        $this->assertStringContainsString("#{$dup->id} {$dup->name}", $html);
        $this->assertMatchesRegularExpression('#<form[^>]*action="' . preg_quote($this->anonymizeUrl($target), '#') . '".*?name="_token"#s', $html);
    }

    public function test_admin_post_anonymizes_the_group_logs_the_action_and_sends_only_the_completion_mail(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        [$target, $dup] = $this->makeGroup('t', 1);

        $response = $this->actingAs($admin)->post($this->anonymizeUrl($target), ['confirm_name' => $target->name]);

        $response->assertRedirect("/admin/users/edit/{$target->id}");
        $response->assertSessionHas('success');
        $this->assertNotNull($this->anonymizedAt($target));
        $this->assertNotNull($this->anonymizedAt($dup));

        $row = DB::table('activity_log')->where('event', 'anonymized')->first();
        $this->assertNotNull($row);
        $this->assertEquals($admin->id, $row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertEquals($target->id, $row->subject_id);
        $ids = json_decode($row->properties, true)['user_ids'];
        $this->assertEqualsCanonicalizing([$target->id, $dup->id], $ids);
        $this->assertStringNotContainsString($target->email, $row->properties);

        Mail::assertSent(AccountAnonymizedMail::class, 2);
        Mail::assertNotSent(AccountDeletionScheduledMail::class);
    }

    public function test_a_moderator_gets_401_and_nothing_changes(): void
    {
        $mod = $this->makeStaff('mod', User::Moderator);
        $target = $this->makeUser('t');

        $this->actingAs($mod)->post($this->anonymizeUrl($target))->assertStatus(401);

        $this->assertNull($this->anonymizedAt($target));
    }

    public function test_an_empty_action_result_writes_no_activity_row_and_shows_the_already_anonymized_message(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('t');
        $this->app->bind(AnonymizeUserAction::class, fn () => new class extends AnonymizeUserAction {
            public function __construct()
            {
            }

            public function execute(User $user, bool $onlyIfDue = false): AnonymizationResult
            {
                return new AnonymizationResult([]);
            }
        });

        $response = $this->actingAs($admin)->post($this->anonymizeUrl($target), ['confirm_name' => $target->name]);

        $response->assertRedirect("/admin/users/edit/{$target->id}");
        $response->assertSessionHas('info', 'Account is already anonymized');
        $response->assertSessionMissing('success');
        $this->assertSame(0, DB::table('activity_log')->where('event', 'anonymized')->count());
    }

    public function test_a_regular_user_gets_401(): void
    {
        $user = $this->makeUser('plain');
        $target = $this->makeUser('t');

        $this->actingAs($user)->post($this->anonymizeUrl($target))->assertStatus(401);

        $this->assertNull($this->anonymizedAt($target));
    }

    public function test_staff_target_staff_duplicate_and_own_account_are_refused(): void
    {
        $god = $this->makeStaff('god', User::God);
        $adminTarget = $this->makeStaff('admtarget', User::Admin);
        [$target, $modDup] = $this->makeGroup('t', 1);
        DB::table('users')->where('id', $modDup->id)->update(['group' => User::Moderator]);

        foreach ([$adminTarget, $target, $god] as $victim)
        {
            $response = $this->actingAs($god)->from('/admin/users')->post($this->anonymizeUrl($victim));
            $response->assertRedirect('/admin/users');
            $response->assertSessionHas('error', 'Staff accounts and your own account cannot be anonymized.');
            $this->assertNull($this->anonymizedAt($victim));
        }
        $this->assertNull($this->anonymizedAt($modDup));
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('activity_log')->where('event', 'anonymized')->count());
    }

    public function test_an_already_anonymized_target_shows_the_date_and_a_post_is_a_no_op(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('t');
        DB::table('users')->where('id', $target->id)->update(['anonymized_at' => '2026-11-01 08:30:00']);

        $html = $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()->getContent();
        $this->assertStringContainsString('Account anonymized on 2026-11-01 08:30', $html);
        $this->assertStringNotContainsString('action="' . $this->anonymizeUrl($target) . '"', $html);

        $this->actingAs($admin)->post($this->anonymizeUrl($target))
            ->assertRedirect("/admin/users/edit/{$target->id}")->assertSessionHas('info');

        $this->assertSame('2026-11-01 08:30:00', $this->anonymizedAt($target)->format('Y-m-d H:i:s'));
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('activity_log')->where('event', 'anonymized')->count());
    }

    public function test_the_edit_page_renders_for_a_user_without_a_settings_row(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('t');
        DB::table('user_settings')->where('user_id', $target->id)->delete();

        $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk();
    }

    public function test_no_activity_log_row_added_by_the_request_contains_the_old_email_or_username(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('bobuniquename');
        $ladder = $this->makeLadder(2);
        $this->makePlayerForLadder('bobnick', $ladder, $target);
        $this->seedSideTables($target);
        $email = $target->email;
        $before = DB::table('activity_log')->max('id') ?? 0;

        $this->actingAs($admin)->post($this->anonymizeUrl($target), ['confirm_name' => $target->name])->assertSessionHas('success');

        $rows = DB::table('activity_log')->where('id', '>', $before)->get();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row)
        {
            $blob = json_encode($row);
            $this->assertStringNotContainsString($email, $blob);
            $this->assertStringNotContainsString('bobuniquename', $blob);
            $this->assertStringNotContainsString('bobnick', $blob);
        }
    }

    public function test_the_danger_zone_is_the_last_section_of_the_edit_page(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('t');

        $html = $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()->getContent();

        $this->assertStringContainsString('class="danger-zone', $html);
        $zone = strpos($html, 'id="danger_zone"');
        $this->assertNotFalse($zone);
        $this->assertGreaterThan(strpos($html, 'id="settings"'), $zone);
        $this->assertGreaterThan(strpos($html, 'id="duplicate_handling"'), $zone);
    }

    public function test_the_modal_has_a_labelled_name_input_and_a_disabled_submit_button(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('tp');

        $html = $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<label for="anonymize_confirm_name"[^>]*>\s*Type <strong>tp</strong> to confirm#', $html);
        $this->assertMatchesRegularExpression('#<input id="anonymize_confirm_name"[^>]*name="confirm_name"[^>]*data-confirm-gate-match="tp"#s', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" id="anonymizeSubmitButton"[^>]*\sdisabled#', $html);
        $this->assertMatchesRegularExpression('#class="danger-zone-title">\s*<span[^>]*aria-hidden="true">warning</span>\s*Danger zone#', $html);
    }

    public static function invalidConfirmations(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'wrong case' => ['TP'],
            'duplicates name' => ['DUP'],
            'array' => [['tp']],
        ];
    }

    /**
     * @dataProvider invalidConfirmations
     */
    public function test_an_invalid_name_confirmation_anonymizes_nobody_and_flashes_an_error($typed): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('tp');
        $dup = $this->makeUser('dupname');
        $dup->primary_user_id = $target->id;
        $dup->save();
        $data = $typed === 'DUP' ? ['confirm_name' => $dup->name] : ($typed === null ? [] : ['confirm_name' => $typed]);

        $response = $this->actingAs($admin)->from("/admin/users/edit/{$target->id}")->post($this->anonymizeUrl($target), $data);

        $response->assertRedirect("/admin/users/edit/{$target->id}");
        $response->assertSessionHas('error');
        $this->assertNull($this->anonymizedAt($target));
        $this->assertNull($this->anonymizedAt($dup));
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('activity_log')->where('event', 'anonymized')->count());
    }

    public function test_a_name_confirmation_with_surrounding_whitespace_anonymizes_the_group(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        [$target, $dup] = $this->makeGroup('t', 1);

        $response = $this->actingAs($admin)->post($this->anonymizeUrl($target), ['confirm_name' => " {$target->name} "]);

        $response->assertRedirect("/admin/users/edit/{$target->id}");
        $response->assertSessionHas('success');
        $this->assertNotNull($this->anonymizedAt($target));
        $this->assertNotNull($this->anonymizedAt($dup));
        $this->assertSame(1, DB::table('activity_log')->where('event', 'anonymized')->count());
        Mail::assertSent(AccountAnonymizedMail::class, 2);
    }

    public function test_an_anonymized_target_page_has_no_danger_zone(): void
    {
        $admin = $this->makeStaff('adm', User::Admin);
        $target = $this->makeUser('t');
        DB::table('users')->where('id', $target->id)->update(['anonymized_at' => '2026-11-01 08:30:00']);

        $html = $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()->getContent();

        $this->assertStringNotContainsString('danger-zone', $html);
    }
}
