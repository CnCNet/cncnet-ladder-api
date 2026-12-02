<?php

namespace Tests\Feature\Api\Player;

use App\Models\PlayerActiveHandle;
use App\Models\QmLadderRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class TogglePlayerStatusTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;
    use PlayedGameHelper;

    private $user;
    private $ladder;
    private $alpha;
    private $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('owner');
        $this->ladder = $this->makeLadder(2);
        $this->alpha = $this->makePlayerForLadder('alpha', $this->ladder, $this->user);
        $this->bravo = $this->makePlayerForLadder('bravo', $this->ladder, $this->user);
    }

    private function toggle(string $username)
    {
        return $this->jwtAuth($this->user)->postJson('/api/v1/player/status', [
            'username' => $username,
            'ladderAbbrev' => 'tl',
        ]);
    }

    private function activate($player): void
    {
        PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $player->id, $this->user->id);
    }

    private function handleCount($player): int
    {
        return PlayerActiveHandle::where('player_id', $player->id)->count();
    }

    public function test_activate_at_limit_returns_400_with_existing_message(): void
    {
        $this->activate($this->alpha);

        $response = $this->toggle('bravo');

        $response->assertStatus(400);
        $this->assertEquals(
            'You already have an active username, deactivate that username to activate another. The maximum amount of active usernames at one time is 1',
            $response->json('message')
        );
        $this->assertEquals(0, $this->handleCount($this->bravo));
    }

    public function test_activate_below_limit_returns_200_and_creates_handle(): void
    {
        $response = $this->toggle('alpha');

        $response->assertStatus(200);
        $this->assertEquals('alpha is now active on the ladder. You can now play in Ranked Matches!', $response->json('message'));
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }

    public function test_deactivate_without_games_returns_200(): void
    {
        $this->activate($this->alpha);

        $response = $this->toggle('alpha');

        $response->assertStatus(200);
        $this->assertEquals('Username deactivated', $response->json('message'));
        $this->assertEquals(0, $this->handleCount($this->alpha));
    }

    public function test_deactivate_with_games_returns_400_and_keeps_handle(): void
    {
        $this->activate($this->alpha);
        $this->makePlayedGame($this->alpha, $this->ladder);

        $response = $this->toggle('alpha');

        $response->assertStatus(400);
        $this->assertEquals(
            'Unable to deactivate username: alpha because alpha has played games this month already.',
            $response->json('message')
        );
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }

    public function test_ladder_without_rules_uses_limit_of_one(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->delete();
        $this->activate($this->alpha);

        $response = $this->toggle('bravo');

        $response->assertStatus(400);
        $this->assertStringEndsWith('at one time is 1', $response->json('message'));
    }

    public function test_unowned_username_returns_400(): void
    {
        $response = $this->toggle('nobody');

        $response->assertStatus(400);
        $this->assertEquals('You do not own this username', $response->json('message'));
    }
}
