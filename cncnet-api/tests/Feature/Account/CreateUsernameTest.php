<?php

namespace Tests\Feature\Account;

use App\Models\Player;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class CreateUsernameTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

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
        return $this->actingAs($this->user)
            ->from('/account')
            ->post("/account/{$ladder}/username", ['username' => $username]);
    }

    public function test_gamemd_ladder_saves_a_19_character_nickname_in_full(): void
    {
        $name = str_repeat('a', 19);

        $this->create($name)
            ->assertRedirect('/account')
            ->assertSessionHas('success', 'Username created!');

        $this->assertSame($name, Player::where('user_id', $this->user->id)->value('username'));
    }

    public function test_gamemd_ladder_rejects_a_20_character_nickname(): void
    {
        $this->create(str_repeat('a', 20))
            ->assertRedirect('/account')
            ->assertSessionHasErrors(['username' => 'The username may not be greater than 19 characters.']);

        $this->assertSame(0, Player::count());
    }

    public function test_non_gamemd_ladder_accepts_an_11_character_nickname(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $this->create(str_repeat('a', 11))->assertSessionHas('success', 'Username created!');

        $this->assertSame(1, Player::count());
    }

    public function test_non_gamemd_ladder_rejects_a_12_character_nickname(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $this->create(str_repeat('a', 12))
            ->assertSessionHasErrors(['username' => 'The username may not be greater than 11 characters.']);

        $this->assertSame(0, Player::count());
    }

    public function test_unknown_ladder_redirects_back_with_an_error(): void
    {
        $this->create('alpha', 'nope')
            ->assertRedirect('/account')
            ->assertSessionHas('error', 'Ladder Not Found.');

        $this->assertSame(0, Player::count());
    }

    public function test_account_rename_still_rejects_a_12_character_name(): void
    {
        $this->actingAs($this->user)
            ->from('/account')
            ->post('/account/rename', ['id' => $this->user->id, 'name' => str_repeat('a', 12)])
            ->assertSessionHasErrors('name');

        $this->assertSame('owner', $this->user->fresh()->name);
    }
}
