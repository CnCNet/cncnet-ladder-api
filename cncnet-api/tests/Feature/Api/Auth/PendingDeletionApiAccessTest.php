<?php

namespace Tests\Feature\Api\Auth;

use App\Models\QmQueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Account\AccountDeletionTestHelpers;
use Tests\TestCase;

class PendingDeletionApiAccessTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;
    use JwtAuthHelper;

    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('bob');
    }

    private function makePending(): void
    {
        DB::table('users')->where('id', $this->user->id)->update([
            'deletion_requested_at' => now(),
            'deletion_scheduled_for' => '2026-12-10 10:00:00',
        ]);
    }

    public function test_login_is_refused_with_the_date_and_no_token(): void
    {
        $this->makePending();

        $response = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'bob']);

        $response->assertStatus(403)->assertJson(['error' => 'account_pending_deletion']);
        $this->assertStringContainsString('2026-12-10', $response->json('message'));
        $this->assertArrayNotHasKey('token', $response->json());
    }

    public function test_token_endpoint_handler_is_refused_for_a_pending_user(): void
    {
        // The route's auth.basic.once middleware alias is not registered in this app,
        // so the handler is exercised directly with the user authenticated.
        $this->makePending();
        $this->actingAs($this->user);

        $response = app(\App\Http\Controllers\ApiAuthController::class)->getAuth(request());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('account_pending_deletion', $response->getData(true)['error']);
        $this->assertArrayNotHasKey('token', $response->getData(true));
    }

    public function test_refresh_with_a_token_issued_before_the_request_is_refused(): void
    {
        $headers = $this->jwtAuth($this->user);
        $this->makePending();

        $headers->getJson('/api/v1/auth/refresh')
            ->assertStatus(403)->assertJson(['error' => 'account_pending_deletion']);
    }

    public function test_quick_match_request_gets_a_fatal_message_and_creates_no_queue_entry(): void
    {
        $ladder = $this->makeLadder(2);
        $player = $this->makePlayerForLadder('bobplayer', $ladder, $this->user);
        $this->makePlayerHistory($player, $this->makeLadderHistory($ladder));
        $this->makePending();

        $response = $this->jwtAuth($this->user)->postJson("/api/v1/qm/{$ladder->abbreviation}/bobplayer", [
            'version' => '1.83', 'type' => 'match me up', 'map_bitfield' => 234325324, 'side' => 1,
        ]);

        $this->assertSame('fatal', $response->json('type'));
        $this->assertStringContainsString('scheduled for deletion', $response->json('message'));
        $this->assertStringContainsString('2026-12-10', $response->json('message'));
        $this->assertSame(0, QmQueueEntry::count());
    }
}
