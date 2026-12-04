<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AnonymizedUserAccessTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private function anonymize($user)
    {
        Mail::fake();
        app(AnonymizeUserAction::class)->execute($user);

        return $user->fresh();
    }

    public function test_web_login_is_refused_for_an_anonymized_user_even_with_matching_credentials(): void
    {
        $user = $this->anonymize($this->makeUser('bob'));
        DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('known')]);

        $response = $this->post('/auth/login', ['email' => "deleted+{$user->id}@invalid", 'password' => 'known']);

        $this->assertGuest();
        $response->assertSessionHasErrors('email');
    }

    public function test_an_active_web_session_of_an_anonymized_user_is_logged_out_and_redirected(): void
    {
        $user = $this->anonymize($this->makeUser('bob'));

        $response = $this->actingAs($user)->get('/account');

        $response->assertRedirect('/auth/login');
        $response->assertSessionHas('error', 'This account has been deleted.');
        $this->assertGuest();
    }

    public function test_the_deleted_account_message_is_shown_on_the_login_page_after_the_redirect(): void
    {
        $this->withoutVite();
        $user = $this->anonymize($this->makeUser('bob'));

        $this->actingAs($user)->followingRedirects()->get('/account')
            ->assertOk()->assertSee('This account has been deleted.');

        $this->assertGuest();
    }

    public function test_a_plain_guest_login_page_does_not_show_the_deleted_account_message(): void
    {
        $this->withoutVite();

        $this->get('/auth/login')->assertOk()->assertDontSee('This account has been deleted.');
    }

    public function test_a_normal_user_session_is_not_affected(): void
    {
        $user = $this->makeUser('bob');

        $this->actingAs($user)->get('/account')->assertStatus(200);
        $this->assertAuthenticatedAs($user);
    }

    public function test_password_reset_link_request_is_refused_for_an_anonymized_user(): void
    {
        $user = $this->anonymize($this->makeUser('bob'));
        Notification::fake();

        $this->post('/auth/password/email', ['email' => "deleted+{$user->id}@invalid"]);

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_resets')->where('email', "deleted+{$user->id}@invalid")->count());
    }

    public function test_password_reset_submit_is_refused_for_an_anonymized_user(): void
    {
        $user = $this->anonymize($this->makeUser('bob'));
        $email = "deleted+{$user->id}@invalid";
        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);
        $passwordBefore = $user->password;

        $this->post('/auth/password/reset', [
            'token' => $token,
            'email' => $email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ]);

        $fresh = $user->fresh();
        $this->assertSame($passwordBefore, $fresh->password);
        $this->assertFalse(Hash::check('brand-new-pass', $fresh->password));
    }
}
