<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BanEvasionRegistrationTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private const GENERIC_ERROR = 'Registration could not be completed. Please contact an administrator.';

    private function register(string $email)
    {
        return $this->from('/auth/register')->post('/auth/register', [
            'name' => 'Newcomer',
            'email' => $email,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);
    }

    public function test_registering_with_the_email_of_an_anonymized_banned_user_is_refused_without_mentioning_a_ban(): void
    {
        Mail::fake();
        $banned = $this->makeUser('bob');
        $banned->email = 'bob@example.com';
        $banned->save();
        $this->makeActiveBan($banned);
        app(AnonymizeUserAction::class)->execute($banned);

        $response = $this->register('BOB@Example.com');

        $response->assertSessionHasErrors(['email' => self::GENERIC_ERROR]);
        $this->assertStringNotContainsStringIgnoringCase('ban', session('errors')->first('email'));
        $this->assertSame(0, User::where('email', 'like', 'bob@example.com')->count());
        $this->assertSame(0, User::where('name', 'Newcomer')->count());
    }

    public function test_an_email_without_a_stored_hash_registers_normally(): void
    {
        $this->register('carol@example.com');

        $this->assertSame(1, User::where('email', 'carol@example.com')->count());
    }

    public function test_the_email_of_an_anonymized_user_without_a_ban_can_register_again(): void
    {
        Mail::fake();
        $user = $this->makeUser('dave');
        $user->email = 'dave@example.com';
        $user->save();
        app(AnonymizeUserAction::class)->execute($user);

        $this->register('dave@example.com');

        $this->assertSame(1, User::where('email', 'dave@example.com')->count());
    }
}
