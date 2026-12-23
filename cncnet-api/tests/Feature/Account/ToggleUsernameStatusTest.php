<?php

namespace Tests\Feature\Account;

use App\Models\PlayerActiveHandle;
use App\Models\QmLadderRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Player\PlayedGameHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class ToggleUsernameStatusTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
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
        return $this->actingAs($this->user)
            ->from('/account')
            ->post('/account/tl/username-status', ['username' => $username]);
    }

    private function activate($player): void
    {
        PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $player->id, $this->user->id);
    }

    private function handleCount($player): int
    {
        return PlayerActiveHandle::where('player_id', $player->id)->count();
    }

    public function test_activate_at_limit_flashes_existing_error(): void
    {
        $this->activate($this->alpha);

        $response = $this->toggle('bravo');

        $response->assertRedirect('/account');
        $response->assertSessionHas('error', 'You already have an active user, deactivate that user to activate another. The maximum amount of active players is 1');
        $this->assertEquals(0, $this->handleCount($this->bravo));
    }

    public function test_activate_below_limit_flashes_success_and_creates_handle(): void
    {
        $response = $this->toggle('alpha');

        $response->assertSessionHas('success', 'alpha is now active on the ladder. You can now play in Ranked Matches!');
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }

    public function test_deactivate_without_games_flashes_inactive(): void
    {
        $this->activate($this->alpha);

        $response = $this->toggle('alpha');

        $response->assertSessionHas('success', 'alpha is now inactive');
        $this->assertEquals(0, $this->handleCount($this->alpha));
    }

    public function test_deactivate_with_games_flashes_existing_error(): void
    {
        $this->activate($this->alpha);
        $this->makePlayedGame($this->alpha, $this->ladder);

        $response = $this->toggle('alpha');

        $response->assertSessionHas('error', 'Unable to deactive player alpha because alpha has played games this month already.');
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }

    public function test_ladder_without_rules_allows_first_activation(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->delete();

        $response = $this->toggle('alpha');

        $response->assertSessionHas('success', 'alpha is now active on the ladder. You can now play in Ranked Matches!');
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }
}
