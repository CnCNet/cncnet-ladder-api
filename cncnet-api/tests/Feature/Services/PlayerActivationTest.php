<?php

namespace Tests\Feature\Services;

use App\DataTransferObjects\PlayerActivationResult;
use App\Http\Services\PlayerService;
use App\Models\Ladder;
use App\Models\PlayerActiveHandle;
use App\Models\QmLadderRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Player\PlayedGameHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class PlayerActivationTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use PlayedGameHelper;

    private $user;
    private $ladder;
    private $alpha;
    private $bravo;
    private PlayerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('owner');
        $this->ladder = $this->makeLadder(2);
        $this->alpha = $this->makePlayerForLadder('alpha', $this->ladder, $this->user);
        $this->bravo = $this->makePlayerForLadder('bravo', $this->ladder, $this->user);
        $this->service = new PlayerService();
    }

    private function monthBounds(): array
    {
        return [Carbon::now()->startOfMonth()->toDateTimeString(), Carbon::now()->endOfMonth()->toDateTimeString()];
    }

    private function activeCount(): int
    {
        return PlayerActiveHandle::where('user_id', $this->user->id)->where('ladder_id', $this->ladder->id)->count();
    }

    public function test_active_handles_on_ladder_ignore_other_ladders_and_previous_months(): void
    {
        $other = Ladder::factory()->create(['abbreviation' => 'tl2']);
        QmLadderRules::factory()->create(['ladder_id' => $other->id]);
        $otherPlayer = $this->makePlayerForLadder('other', $other, $this->user);
        PlayerActiveHandle::setPlayerActiveHandle($other->id, $otherPlayer->id, $this->user->id);

        $old = PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $this->bravo->id, $this->user->id);
        $old->created_at = Carbon::now()->startOfMonth()->subDay();
        $old->save();

        PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $this->alpha->id, $this->user->id);

        [$start, $end] = $this->monthBounds();
        $rows = PlayerActiveHandle::getUserActiveHandlesOnLadder($this->user->id, $this->ladder->id, $start, $end)->get();

        $this->assertCount(1, $rows);
        $this->assertEquals($this->alpha->id, $rows[0]->player_id);
        $this->assertEquals('alpha', $rows[0]->username);
    }

    public function test_activate_below_limit_creates_handle(): void
    {
        $result = $this->service->activatePlayer($this->alpha, $this->ladder);

        $this->assertEquals(PlayerActivationResult::ACTIVATED, $result->status);
        $this->assertEquals(1, $this->activeCount());
    }

    public function test_activate_at_limit_returns_limit_reached_with_active_usernames(): void
    {
        PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $this->alpha->id, $this->user->id);

        $result = $this->service->activatePlayer($this->bravo, $this->ladder);

        $this->assertEquals(PlayerActivationResult::LIMIT_REACHED, $result->status);
        $this->assertEquals(['alpha'], $result->activeUsernames);
        $this->assertEquals(1, $result->limit);
        $this->assertEquals(1, $this->activeCount());
    }

    public function test_second_activation_after_first_wins_is_rejected(): void
    {
        $first = $this->service->activatePlayer($this->alpha, $this->ladder);
        $second = $this->service->activatePlayer($this->bravo, $this->ladder);

        $this->assertEquals(PlayerActivationResult::ACTIVATED, $first->status);
        $this->assertEquals(PlayerActivationResult::LIMIT_REACHED, $second->status);
        $this->assertEquals(1, $this->activeCount());
    }

    public function test_activating_same_nickname_twice_creates_one_handle(): void
    {
        $first = $this->service->activatePlayer($this->alpha, $this->ladder);
        $second = $this->service->activatePlayer($this->alpha, $this->ladder);

        $this->assertEquals(PlayerActivationResult::ACTIVATED, $first->status);
        $this->assertEquals(PlayerActivationResult::ALREADY_ACTIVE, $second->status);
        $this->assertEquals(1, $this->activeCount());
    }

    public function test_activation_locks_user_row_before_insert_inside_transaction(): void
    {
        $levelBefore = DB::transactionLevel();
        $insertLevel = null;
        DB::listen(function ($query) use (&$insertLevel)
        {
            if (str_starts_with($query->sql, 'insert into `player_active_handles`'))
            {
                $insertLevel = DB::transactionLevel();
            }
        });
        DB::enableQueryLog();

        $this->service->activatePlayer($this->alpha, $this->ladder);

        $sqls = array_column(DB::getQueryLog(), 'query');
        $lockIdx = null;
        $insertIdx = null;
        foreach ($sqls as $i => $sql)
        {
            if ($lockIdx === null && str_contains($sql, 'from `users`') && str_contains($sql, 'for update'))
            {
                $lockIdx = $i;
                $this->assertEquals($this->user->id, DB::getQueryLog()[$i]['bindings'][0]);
            }
            if ($insertIdx === null && str_starts_with($sql, 'insert into `player_active_handles`'))
            {
                $insertIdx = $i;
            }
        }

        $this->assertNotNull($lockIdx, 'user row lock query missing');
        $this->assertNotNull($insertIdx, 'insert missing');
        $this->assertLessThan($insertIdx, $lockIdx);
        $this->assertGreaterThan($levelBefore, $insertLevel);
    }

    public function test_limit_defaults_to_one_without_ladder_rules(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->delete();
        $ladder = Ladder::find($this->ladder->id);

        $this->assertEquals(1, $this->service->maxActivePlayersFor($ladder));
        $this->assertEquals(PlayerActivationResult::ACTIVATED, $this->service->activatePlayer($this->alpha, $ladder)->status);
        $this->assertEquals(PlayerActivationResult::LIMIT_REACHED, $this->service->activatePlayer($this->bravo, $ladder)->status);
    }

    public function test_toggle_deactivates_handle_without_games_and_refuses_with_games(): void
    {
        $this->service->activatePlayer($this->alpha, $this->ladder);

        $result = $this->service->toggleActiveHandle($this->alpha, $this->ladder);
        $this->assertEquals(PlayerActivationResult::DEACTIVATED, $result->status);
        $this->assertEquals(0, $this->activeCount());

        $this->service->activatePlayer($this->alpha, $this->ladder);
        $this->makePlayedGame($this->alpha, $this->ladder);

        $result = $this->service->toggleActiveHandle($this->alpha, $this->ladder);
        $this->assertEquals(PlayerActivationResult::HAS_GAMES, $result->status);
        $this->assertEquals(1, $this->activeCount());
    }

    public function test_set_active_username_already_active_takes_no_lock(): void
    {
        PlayerActiveHandle::setPlayerActiveHandle($this->ladder->id, $this->alpha->id, $this->user->id);

        DB::enableQueryLog();
        $result = $this->service->setActiveUsername($this->alpha, $this->ladder);
        $sqls = array_column(DB::getQueryLog(), 'query');

        $this->assertEquals(PlayerActivationResult::ALREADY_ACTIVE, $result->status);
        foreach ($sqls as $sql)
        {
            $this->assertStringNotContainsString('for update', $sql);
            $this->assertStringNotContainsString('join `players`', $sql);
        }
    }
}
