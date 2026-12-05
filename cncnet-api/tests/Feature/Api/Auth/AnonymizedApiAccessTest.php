<?php

namespace Tests\Feature\Api\Auth;

use App\Actions\User\AnonymizeUserAction;
use App\Models\QmQueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Account\AccountDeletionTestHelpers;
use Tests\TestCase;

class AnonymizedApiAccessTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;
    use JwtAuthHelper;

    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->user = $this->makeUser('bob');
    }

    /** Anonymizes the user after a token has been issued for them. */
    private function tokenHolder()
    {
        $headers = $this->jwtAuth($this->user);
        app(AnonymizeUserAction::class)->execute($this->user);

        return $headers;
    }

    public function test_pre_existing_token_gets_account_deleted_on_user_account_endpoints_and_refresh(): void
    {
        $this->tokenHolder()->getJson('/api/v1/user/account')
            ->assertStatus(401)->assertJson(['error' => 'account_deleted']);

        $this->jwtAuth($this->user)->getJson('/api/v2/user/account')
            ->assertStatus(401)->assertJson(['error' => 'account_deleted']);

        $this->jwtAuth($this->user)->getJson('/api/v1/auth/refresh')
            ->assertStatus(401)->assertJson(['error' => 'account_deleted'])
            ->assertJsonMissing(['token']);
    }

    public function test_pre_existing_token_cannot_use_quick_match_and_creates_no_queue_entry(): void
    {
        $ladder = $this->makeLadder(2);
        $player = $this->makePlayerForLadder('bobplayer', $ladder, $this->user);
        $history = $this->makeLadderHistory($ladder);
        $this->makePlayerHistory($player, $history);
        $name = $player->username;

        $this->jwtAuth($this->user);
        app(AnonymizeUserAction::class)->execute($this->user);

        $this->jwtAuth($this->user)->postJson("/api/v1/qm/{$ladder->abbreviation}/{$name}", [
            'version' => '1.83', 'type' => 'match me up', 'map_bitfield' => 234325324, 'side' => 1,
        ])->assertStatus(401)->assertJson(['error' => 'account_deleted']);

        $this->assertSame(0, QmQueueEntry::count());
    }

    public function test_normal_user_login_keeps_its_response_shape_and_account_endpoint_works(): void
    {
        $response = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'bob']);

        $response->assertStatus(200);
        $keys = array_keys($response->json());
        sort($keys);
        $this->assertSame(['email', 'name', 'token'], $keys);

        $this->jwtAuth($this->user)->getJson('/api/v1/user/account')->assertStatus(200);
    }
}
