<?php

namespace Tests\Unit\Models;

use App\Models\BanEvasionHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BanEvasionHashTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_is_trimmed_and_lowercased_before_hashing_with_configured_secret(): void
    {
        config(['account_deletion.ban_hash_secret' => 's1']);

        $this->assertSame(
            hash_hmac('sha256', 'a@b.com', 's1'),
            BanEvasionHash::hashValue('email', ' A@B.com ')
        );
    }

    public function test_falls_back_to_app_key_when_secret_is_null(): void
    {
        config(['account_deletion.ban_hash_secret' => null, 'app.key' => 'k']);

        $this->assertSame(
            hash_hmac('sha256', 'a@b.com', 'k'),
            BanEvasionHash::hashValue('email', ' A@B.com ')
        );
    }

    public function test_non_email_values_are_trimmed_but_keep_their_case(): void
    {
        config(['account_deletion.ban_hash_secret' => 's1']);

        $this->assertSame(hash_hmac('sha256', 'AbC', 's1'), BanEvasionHash::hashValue('qm_user_id', ' AbC '));
    }

    public function test_matches_is_true_only_for_the_same_type_and_value(): void
    {
        config(['account_deletion.ban_hash_secret' => 's1']);
        BanEvasionHash::create([
            'type' => 'email',
            'hash' => BanEvasionHash::hashValue('email', 'bob@example.com'),
            'source_user_id' => 1,
        ]);

        $this->assertTrue(BanEvasionHash::matches('email', ' BOB@example.com '));
        $this->assertFalse(BanEvasionHash::matches('email', 'carol@example.com'));
        $this->assertFalse(BanEvasionHash::matches('ip', 'bob@example.com'));
    }
}
