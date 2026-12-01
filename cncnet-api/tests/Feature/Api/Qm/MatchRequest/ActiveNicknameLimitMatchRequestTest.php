<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Ladder;
use App\Models\PlayerActiveHandle;
use App\Models\QmLadderRules;
use App\Models\QmMatchPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class ActiveNicknameLimitMatchRequestTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $user;
    private $ladder;
    private $alpha;
    private $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('owner');
        $this->ladder = $this->makeLadder(2);
        $lh = $this->makeLadderHistory($this->ladder);
        $this->alpha = $this->makePlayerForLadder('alpha', $this->ladder, $this->user);
        $this->bravo = $this->makePlayerForLadder('bravo', $this->ladder, $this->user);
        $this->makePlayerHistory($this->alpha, $lh);
        $this->makePlayerHistory($this->bravo, $lh);
    }

    private function qm(string $name, string $type = 'match me up')
    {
        return $this->jwtAuth($this->user)->post('/api/v1/qm/tl/' . $name, [
            'version' => '1.83',
            'type' => $type,
            'map_bitfield' => 234325324,
            'side' => 1,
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

    public function test_inactive_nickname_at_limit_is_rejected_with_active_nicknames(): void
    {
        $this->activate($this->alpha);

        $json = $this->qm('bravo')->json();

        $this->assertEquals('fatal', $json['type']);
        $this->assertEquals(
            'bravo is not an active nickname this month. Active nickname(s) on tl: alpha. The maximum number of active nicknames is 1.',
            $json['message']
        );
        $this->assertEquals(0, $this->handleCount($this->bravo));
        $this->assertEquals(0, QmMatchPlayer::where('player_id', $this->bravo->id)->count());
    }

    public function test_inactive_nickname_at_limit_is_rejected_on_quit(): void
    {
        $this->activate($this->alpha);

        $json = $this->qm('bravo', 'quit')->json();

        $this->assertEquals('fatal', $json['type']);
        $this->assertEquals(0, $this->handleCount($this->bravo));
    }

    public function test_fatal_message_lists_all_active_nicknames(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->update(['max_active_players' => 2]);
        $charlie = $this->makePlayerForLadder('charlie', $this->ladder, $this->user);
        $delta = $this->makePlayerForLadder('delta', $this->ladder, $this->user);
        $this->activate($this->alpha);
        $this->activate($charlie);

        $json = $this->qm('delta')->json();

        $this->assertEquals('fatal', $json['type']);
        $this->assertStringContainsString('alpha', $json['message']);
        $this->assertStringContainsString('charlie', $json['message']);
        $this->assertEquals(0, $this->handleCount($delta));
    }

    public function test_inactive_nickname_below_limit_is_activated_and_queued(): void
    {
        $json = $this->qm('alpha')->json();

        $this->assertEquals('please wait', $json['type']);
        $this->assertEquals(1, $this->handleCount($this->alpha));
    }

    public function test_already_active_nickname_proceeds_even_when_over_limit(): void
    {
        $this->activate($this->alpha);
        $this->activate($this->bravo);

        $json = $this->qm('alpha')->json();

        $this->assertNotEquals('fatal', $json['type']);
        $this->assertEquals(
            2,
            PlayerActiveHandle::where('user_id', $this->user->id)->where('ladder_id', $this->ladder->id)->count()
        );
    }

    public function test_handles_on_other_ladders_or_previous_months_do_not_count(): void
    {
        $other = Ladder::factory()->create(['abbreviation' => 'tl2']);
        QmLadderRules::factory()->create(['ladder_id' => $other->id]);
        $otherPlayer = $this->makePlayerForLadder('other', $other, $this->user);
        $this->activate($otherPlayer);
        DB::table('player_active_handles')->where('player_id', $otherPlayer->id)->update(['ladder_id' => $other->id]);

        $old = PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $this->alpha->id, $this->user->id);
        $old->created_at = now()->startOfMonth()->subDay();
        $old->save();

        $json = $this->qm('bravo')->json();

        $this->assertNotEquals('fatal', $json['type']);
        $this->assertEquals(1, $this->handleCount($this->bravo));
    }

    public function test_already_active_nickname_adds_no_queries(): void
    {
        $this->activate($this->alpha);

        DB::enableQueryLog();
        $this->qm('alpha');
        $sqls = array_column(DB::getQueryLog(), 'query');

        foreach ($sqls as $sql)
        {
            $this->assertStringNotContainsString('for update', $sql);
            $this->assertFalse(
                str_contains($sql, 'player_active_handles') && str_contains($sql, 'join `players`'),
                'unexpected active-nickname query: ' . $sql
            );
        }
    }

    public function test_inactive_nickname_activation_query_budget(): void
    {
        DB::enableQueryLog();
        $this->qm('alpha');
        $sqls = array_column(DB::getQueryLog(), 'query');

        $joins = array_filter($sqls, fn($q) => str_contains($q, 'from `player_active_handles`') && str_contains($q, 'join `players`'));
        $locks = array_filter($sqls, fn($q) => str_contains($q, 'for update'));
        $inserts = array_filter($sqls, fn($q) => str_starts_with($q, 'insert into `player_active_handles`'));

        $this->assertCount(1, $joins);
        $this->assertCount(1, $locks);
        $this->assertCount(1, $inserts);
    }
}
