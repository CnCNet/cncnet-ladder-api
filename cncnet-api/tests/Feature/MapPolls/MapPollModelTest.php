<?php

namespace Tests\Feature\MapPolls;

use App\Models\Ladder;
use App\Models\MapPoll;
use App\Models\MapPollBallot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollModelTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
    }

    private function makePoll(array $attributes = []): MapPoll
    {
        return MapPoll::create(array_merge([
            'ladder_id' => $this->ladder->id,
            'map_pool_id' => $this->ladder->map_pool_id,
            'title' => 'Map feedback',
            'closes_at' => now()->addDay(),
        ], $attributes));
    }

    public function test_a_poll_is_open_until_its_close_time_or_an_early_close(): void
    {
        $this->freezeSecond();
        $poll = $this->makePoll();

        $this->assertTrue($poll->isOpen());
        $this->assertNull($poll->endedAt());
        $this->assertSame($poll->id, MapPoll::openFor($this->ladder)?->id);

        $this->travel(2)->days();
        $this->assertFalse($poll->isOpen());
        $this->assertTrue($poll->endedAt()->equalTo($poll->closes_at));
        $this->assertNull(MapPoll::openFor($this->ladder));

        $this->travelBack();
        $poll->closed_at = now();
        $poll->save();
        $this->assertFalse($poll->isOpen());
        $this->assertTrue($poll->endedAt()->equalTo($poll->closed_at));
        $this->assertNull(MapPoll::openFor($this->ladder));
    }

    public function test_a_title_and_a_comment_with_emoji_read_back_unchanged(): void
    {
        $text = 'Best <script> maps 🗺️🔥';
        $poll = $this->makePoll(['title' => $text]);
        $ballot = MapPollBallot::create([
            'map_poll_id' => $poll->id,
            'user_id' => 1,
            'primary_user_id' => 1,
            'comment' => $text,
        ]);

        $this->assertSame($text, $poll->fresh()->title);
        $this->assertSame($text, $ballot->fresh()->comment);
    }

    public function test_ladders_with_clans_or_the_clan_match_type_are_clan_ladders(): void
    {
        $this->assertFalse($this->ladder->isClanLadder());

        DB::table('ladders')->where('id', $this->ladder->id)->update(['clans_allowed' => true]);
        $this->assertTrue($this->ladder->fresh()->isClanLadder());

        DB::table('ladders')->where('id', $this->ladder->id)
            ->update(['clans_allowed' => false, 'ladder_type' => Ladder::CLAN_MATCH]);
        $this->assertTrue($this->ladder->fresh()->isClanLadder());
    }
}
