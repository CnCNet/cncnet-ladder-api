<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Helpers\GameHelper;
use App\Http\Services\PlayerService;
use App\Models\Game;
use App\Models\MapPool;
use App\Models\QmMap;
use App\Models\QmMatch;
use App\Models\QmQueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

/** Map choice once a player is due for an AI match. When they are due is not covered here. */
class AiMatchMapTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $user;
    private $player;
    private $ladder;
    private bool $dueForAiMatch = false;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = $this->makeUser('aiplayer');
        $this->ladder = $this->makeLadder(2);
        $this->player = $this->makePlayerForLadder('aiplayer', $this->ladder, $this->user);
        $this->makePlayerHistory($this->player, $this->makeLadderHistory($this->ladder));

        $this->partialMock(PlayerService::class)
            ->shouldReceive('checkPlayerShouldMatchAI')
            ->andReturnUsing(fn() => $this->dueForAiMatch);
    }

    private function matchMeUp(array $mapSides)
    {
        return $this->jwtAuth($this->user->fresh())
            ->post("/api/v1/qm/{$this->ladder->abbreviation}/{$this->player->username}", [
                'version' => '1.83',
                'type' => 'match me up',
                'map_bitfield' => 15,
                'side' => 1,
                'map_sides' => $mapSides,
            ]);
    }

    /** Queue the player, then poll again once they are due for an AI match. */
    private function queueThenMatchAi(array $mapSides)
    {
        $this->matchMeUp($mapSides)->assertJson(['type' => 'please wait']);
        $this->assertSame(1, QmQueueEntry::count());

        $this->dueForAiMatch = true;
        return $this->matchMeUp($mapSides);
    }

    private function ladderMap(int $bitIdx): QmMap
    {
        return QmMap::where('map_pool_id', $this->ladder->map_pool_id)->where('bit_idx', $bitIdx)->first();
    }

    private function useBlitzWithAiMaps(int ...$bitIdxs): void
    {
        $this->ladder->update(['abbreviation' => GameHelper::$GAME_BLITZ]);
        MapPool::factory()->create(['id' => 63, 'ladder_id' => $this->ladder->id]);

        foreach ($bitIdxs as $position => $bitIdx)
        {
            // Same map file, different position than in the ladder's own pool
            $copy = $this->ladderMap($bitIdx)->replicate();
            $copy->map_pool_id = 63;
            $copy->bit_idx = $position;
            $copy->save();
        }
    }

    public function test_ai_match_respects_vetoes(): void
    {
        $this->queueThenMatchAi([-2, -2, 1, -2])->assertOk();

        $match = QmMatch::sole();
        $this->assertSame($this->ladderMap(2)->id, (int) $match->qm_map_id);
        $this->assertSame(Game::GAME_TYPE_1VS1_AI, (int) Game::find($match->game_id)->game_type);
        $this->assertSame(0, QmQueueEntry::count());
    }

    public function test_player_stays_in_queue_when_they_accept_no_map(): void
    {
        $this->queueThenMatchAi([-2, -2, -2, -2])->assertJson(['type' => 'please wait']);

        $this->assertSame(0, QmMatch::count());
        $this->assertSame(1, QmQueueEntry::count());
    }

    public function test_blitz_only_uses_ladder_maps_listed_in_the_ai_pool(): void
    {
        $this->useBlitzWithAiMaps(3, 1);

        // Accepts maps 0, 2 and 3; the AI works with 1 and 3
        $this->queueThenMatchAi([1, -2, 1, 1])->assertOk();

        $this->assertSame($this->ladderMap(3)->id, (int) QmMatch::sole()->qm_map_id);
    }

    public function test_blitz_without_a_usable_ai_map_keeps_the_player_in_queue(): void
    {
        $this->useBlitzWithAiMaps(1);

        $this->queueThenMatchAi([1, -2, 1, 1])->assertJson(['type' => 'please wait']);

        $this->assertSame(0, QmMatch::count());
        $this->assertSame(1, QmQueueEntry::count());
    }
}
