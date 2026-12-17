<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Ladder;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class Ranked2v2LockedMatchRequestTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private const LOCKED_MESSAGE = "Ranked 2v2 isn't unlocked for rookie yet. We recommend practicing in unranked 2v2 first. Once you've improved, ask an admin to review your access on Discord.";

    private $user;
    private $player;

    private function setUpLadder(string $type, int $playerCount, bool $team): void
    {
        $this->user = $this->makeUser('rookie');
        $ladder = $this->makeLadder($playerCount, $team);
        $ladder->ladder_type = $type;
        $ladder->save();
        $lh = $this->makeLadderHistory($ladder);
        $this->player = $this->makePlayerForLadder('rookie', $ladder, $this->user);
        $this->makePlayerHistory($this->player, $lh);
    }

    private function lockUser(User $user): void
    {
        UserSettings::where('user_id', $user->id)->update(['allow_2v2_ladders' => false]);
    }

    private function qm()
    {
        return $this->jwtAuth($this->user->fresh())->post('/api/v1/qm/tl/' . $this->player->username, [
            'version' => '1.83',
            'type' => 'match me up',
            'map_bitfield' => 234325324,
            'side' => 1,
            'map_sides' => [1, 1, 1, 1],
        ]);
    }

    public function test_locked_player_on_2v2_ladder_gets_unranked_practice_message(): void
    {
        $this->setUpLadder(Ladder::TWO_VS_TWO, 4, true);
        $this->lockUser($this->user);

        $this->qm()->assertExactJson(['type' => 'fatal', 'message' => self::LOCKED_MESSAGE]);
        $this->assertEquals(0, QmQueueEntry::count());
    }

    public function test_locked_message_has_no_old_wording_url_or_abbreviation(): void
    {
        $this->setUpLadder(Ladder::TWO_VS_TWO, 4, true);
        $this->lockUser($this->user);

        $body = $this->qm()->getContent();
        $message = json_decode($body, true)['message'];

        foreach (['speak with admins for assistance', 'is not allowed to play on 2v2 ladders', 'http', 'discord.gg', '<', '>'] as $bad)
        {
            $this->assertStringNotContainsString($bad, $message);
        }
        $this->assertStringEndsNotWith('tl', $message);
    }

    public function test_locked_player_on_1v1_ladder_is_not_blocked(): void
    {
        $this->setUpLadder(Ladder::ONE_VS_ONE, 2, false);
        $this->lockUser($this->user);

        $response = $this->qm();
        $this->assertStringNotContainsString("Ranked 2v2 isn't unlocked", $response->getContent());
        $this->assertNotEquals('fatal', $response->json('type'));
    }

    public function test_allowed_player_on_2v2_ladder_does_not_get_locked_message(): void
    {
        $this->setUpLadder(Ladder::TWO_VS_TWO, 4, true);

        $this->assertStringNotContainsString("Ranked 2v2 isn't unlocked", $this->qm()->getContent());
    }
}
