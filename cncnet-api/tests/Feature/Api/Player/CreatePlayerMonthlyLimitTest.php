<?php

namespace Tests\Feature\Api\Player;

use App\Models\Player;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class CreatePlayerMonthlyLimitTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $user;
    private $ladder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('owner');
        $this->ladder = $this->makeLadder(2);
    }

    private function create(string $username, string $ladder = 'tl')
    {
        return $this->jwtAuth($this->user)->postJson('/api/v1/player/create', [
            'username' => $username,
            'ladderAbbrev' => $ladder,
        ]);
    }

    public function test_first_nickname_this_month_is_created(): void
    {
        $this->makeLadderHistory($this->ladder);

        $response = $this->create('alpha');

        $response->assertStatus(200);
        $this->assertEquals('Successfully created', $response->json('message'));
        $this->assertTrue(Player::where('username', 'alpha')->where('user_id', $this->user->id)->exists());
    }

    public function test_second_nickname_same_month_is_rejected(): void
    {
        $this->makeLadderHistory($this->ladder);

        $this->create('alpha')->assertStatus(200);
        $response = $this->create('bravo');

        $response->assertStatus(400);
        $this->assertEquals('You have already created a new nickname this month.', $response->json('message'));
        $this->assertFalse(Player::where('username', 'bravo')->exists());
    }

    public function test_nickname_created_before_current_history_does_not_block(): void
    {
        $this->makeLadderHistory($this->ladder);
        $old = $this->makePlayerForLadder('oldnick', $this->ladder, $this->user);
        $old->created_at = now()->subMonths(2);
        $old->save();

        $response = $this->create('bravo');

        $response->assertStatus(200);
        $this->assertEquals('Successfully created', $response->json('message'));
    }

    public function test_unknown_ladder_returns_400(): void
    {
        $response = $this->create('alpha', 'nope');

        $response->assertStatus(400);
        $this->assertEquals('Ladder does not exist', $response->json('message'));
    }

    public function test_ladder_without_current_history_returns_400(): void
    {
        $response = $this->create('alpha');

        $response->assertStatus(400);
        $this->assertEquals('Ladder does not exist', $response->json('message'));
    }
}
