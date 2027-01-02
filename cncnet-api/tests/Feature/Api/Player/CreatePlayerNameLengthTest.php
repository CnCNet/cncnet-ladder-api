<?php

namespace Tests\Feature\Api\Player;

use App\Models\Player;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class CreatePlayerNameLengthTest extends TestCase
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
        $this->makeLadderHistory($this->ladder);
    }

    private function create(array $payload)
    {
        return $this->jwtAuth($this->user)->postJson('/api/v1/player/create', $payload);
    }

    private function createNamed(string $username)
    {
        return $this->create(['username' => $username, 'ladderAbbrev' => 'tl']);
    }

    public function test_gamemd_ladder_saves_a_19_character_nickname_in_full(): void
    {
        $name = str_repeat('a', 19);

        $response = $this->createNamed($name);

        $response->assertStatus(200);
        $this->assertEquals('Successfully created', $response->json('message'));
        $this->assertSame($name, Player::where('user_id', $this->user->id)->value('username'));
    }

    public function test_gamemd_ladder_rejects_a_20_character_nickname(): void
    {
        $response = $this->createNamed(str_repeat('a', 20));

        $response->assertStatus(400);
        $this->assertEquals('The username may not be greater than 19 characters.', $response->json('message'));
        $this->assertSame(0, Player::count());
    }

    public function test_non_gamemd_ladder_accepts_an_11_character_nickname(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $this->createNamed(str_repeat('a', 11))->assertStatus(200);

        $this->assertSame(1, Player::count());
    }

    public function test_non_gamemd_ladder_rejects_a_12_character_nickname(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $response = $this->createNamed(str_repeat('a', 12));

        $response->assertStatus(400);
        $this->assertEquals('The username may not be greater than 11 characters.', $response->json('message'));
        $this->assertSame(0, Player::count());
    }

    public function test_missing_ladder_abbreviation_returns_a_validation_message(): void
    {
        $response = $this->create(['username' => 'alpha']);

        $response->assertStatus(400);
        $this->assertStringContainsString('ladder abbrev', $response->json('message'));
    }

    public function test_array_ladder_abbreviation_returns_a_validation_message(): void
    {
        $response = $this->create(['username' => 'alpha', 'ladderAbbrev' => ['tl']]);

        $response->assertStatus(400);
        $this->assertStringContainsString('ladder abbrev', $response->json('message'));
    }

    public function test_2_character_nickname_is_still_rejected(): void
    {
        $this->createNamed('ab')->assertStatus(400);

        $this->assertSame(0, Player::count());
    }
}
