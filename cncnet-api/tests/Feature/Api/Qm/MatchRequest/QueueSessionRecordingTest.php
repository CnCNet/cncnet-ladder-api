<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Ladder;
use App\Models\QmMatch;
use App\Models\QmQueueSession;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\QueueSessionTestHelpers;
use Tests\TestCase;

class QueueSessionRecordingTest extends TestCase
{
    use RefreshDatabase;
    use QueueSessionTestHelpers;

    public function test_joining_the_queue_starts_one_session_and_polling_does_not_add_another(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['restricted_elo_range' => 200]);
        $player = $this->join('rookie', ['unrestricted_2v2' => false]);

        $this->qm($player)->assertJson(['type' => 'please wait']);
        $this->after(20);
        $this->qm($player)->assertJson(['type' => 'please wait']);

        $this->assertSame(1, QmQueueSession::count());
        $session = $this->sessionOf($player);
        $this->assertSame([$this->ladder->id, $player->user_id], [$session->ladder_id, $session->user_id]);
        $this->assertTrue($session->is_restricted);
        $this->assertFalse($session->is_observer);
        $this->assertTrue($session->joined_at->equalTo($this->date));
        $this->assertNull($session->ended_at);
        $this->assertNull($session->outcome);
    }

    public function test_session_keeps_the_restricted_status_from_when_it_started(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO, rules: ['restricted_elo_range' => 200]);
        $player = $this->join('rookie', ['unrestricted_2v2' => false]);
        $this->qm($player);

        UserSettings::where('user_id', $player->user_id)->update(['unrestricted_2v2' => true]);
        $this->after(20);
        $this->qm($player);

        $this->assertTrue($this->sessionOf($player)->is_restricted);
    }

    public function test_returning_after_a_crash_starts_a_session_with_a_new_join_time(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('crash');
        $this->qm($player);

        $this->after(3 * 3600);
        $this->artisan('clear_inactive_queue_entries')->assertSuccessful();
        $this->qm($player)->assertJson(['type' => 'please wait']);

        $this->assertSame(2, QmQueueSession::count());
        $this->assertTrue($this->sessionOf($player)->joined_at->equalTo($this->date->copy()->addHours(3)));
    }

    public function test_quitting_ends_the_session(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('quitter');
        $this->qm($player);

        $this->after(30);
        $this->qm($player, 'quit')->assertExactJson(['type' => 'quit']);

        $session = $this->sessionOf($player);
        $this->assertSame(['gave_up', 'quit', 30], [$session->outcome, $session->exit_type, $session->wait_seconds]);
    }

    public function test_quitting_after_being_matched_keeps_the_match(): void
    {
        $this->setUpQueueLadder();
        [$a, $b] = [$this->join('a'), $this->join('b')];
        $this->qm($a);
        $this->after(40);
        $this->qm($b);

        $this->qm($a, 'quit')->assertExactJson(['type' => 'quit']);

        $this->assertSame(['matched', null], [$this->sessionOf($a)->outcome, $this->sessionOf($a)->exit_type]);
    }

    public function test_refused_attempts_are_recorded_once_per_hour(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO);
        $player = $this->join('locked', ['unrestricted_2v2' => false]);
        $expected = $this->qm($player)->assertJson(['type' => 'fatal'])->json();

        foreach ([300, 600] as $seconds)
        {
            $this->after($seconds);
            $this->qm($player)->assertExactJson($expected);
        }
        $this->assertSame(1, QmQueueSession::count());
        $session = $this->sessionOf($player);
        $this->assertSame(['refused', 0, true], [$session->outcome, $session->wait_seconds, $session->is_restricted]);
        $this->assertNotNull($session->ended_at);

        $this->after(3660);
        $this->qm($player)->assertExactJson($expected);
        $this->assertSame(2, QmQueueSession::count());
    }

    public function test_quit_and_update_from_a_locked_out_player_record_nothing(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO);
        $player = $this->join('locked', ['unrestricted_2v2' => false]);

        $this->qm($player, 'quit')->assertJson(['type' => 'fatal']);
        $this->qm($player, 'update')->assertJson(['type' => 'fatal']);

        $this->assertSame(0, QmQueueSession::count());
    }

    public function test_1v1_match_ends_both_sessions_with_their_own_waits(): void
    {
        $this->setUpQueueLadder();
        [$a, $b] = [$this->join('a'), $this->join('b')];
        $this->qm($a);
        $this->after(40);
        $this->qm($b);

        $match = QmMatch::firstOrFail();
        foreach ([[$a, 40], [$b, 0]] as [$player, $wait])
        {
            $session = $this->sessionOf($player);
            $this->assertSame(['matched', $match->id, $wait], [$session->outcome, $session->qm_match_id, $session->wait_seconds]);
        }
    }

    public function test_2v2_match_ends_all_four_sessions(): void
    {
        $this->setUpQueueLadder(4);
        $players = array_map(fn ($name) => $this->join($name), ['a', 'b', 'c', 'd']);
        foreach ($players as $player)
        {
            $this->qm($player);
        }

        $match = QmMatch::firstOrFail();
        $this->assertSame(4, QmQueueSession::where('outcome', 'matched')->where('qm_match_id', $match->id)->count());
    }

    public function test_clan_match_ends_all_four_sessions(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        $players = $this->joinClans();
        foreach ($players as $player)
        {
            $this->qm($player);
        }

        $match = QmMatch::firstOrFail();
        $this->assertSame(4, QmQueueSession::where('outcome', 'matched')->where('qm_match_id', $match->id)->count());
    }

    public function test_observer_in_a_match_is_matched_as_an_observer(): void
    {
        // 1v1 with an observe-only admin
        $this->setUpQueueLadder();
        $admin = $this->makeUser('caster');
        $admin->group = User::Admin;
        $admin->save();
        $observer = $this->join('caster', ['observer_mode' => UserSettings::OBSERVER_MODE_OBSERVE_ONLY], $admin);
        [$a, $b] = [$this->join('a'), $this->join('b')];
        $this->qm($observer);
        $this->qm($a);
        $this->qm($b);

        $session = $this->sessionOf($observer);
        $this->assertSame(['matched', true], [$session->outcome, $session->is_observer]);
        $this->assertSame(QmMatch::firstOrFail()->id, $session->qm_match_id);
        $this->assertFalse($this->sessionOf($a)->is_observer);
    }

    public function test_play_and_observe_player_left_out_of_a_2v2_match_is_matched_as_an_observer(): void
    {
        $this->setUpQueueLadder(4);
        $admin = $this->makeUser('flex');
        $admin->group = User::Admin;
        $admin->save();
        $flex = $this->join('flex', ['observer_mode' => UserSettings::OBSERVER_MODE_PLAY_AND_OBSERVE], $admin);
        $players = array_map(fn ($name) => $this->join($name), ['a', 'b', 'c', 'd']);

        $this->qm($flex);
        $this->assertFalse($this->sessionOf($flex)->is_observer);
        $this->entryPoints($flex, 100000);
        foreach ($players as $player)
        {
            $this->qm($player);
        }

        $session = $this->sessionOf($flex);
        $this->assertSame(['matched', true], [$session->outcome, $session->is_observer]);
        $this->assertSame(QmMatch::firstOrFail()->id, $session->qm_match_id);
        $this->assertSame(5, QmQueueSession::where('outcome', 'matched')->count());
    }

    public function test_ai_match_ends_the_session_as_an_ai_match(): void
    {
        $this->setUpQueueLadder();
        $this->giveAiMatchToQueuedPlayers();
        $player = $this->join('solo');
        $this->qm($player)->assertJson(['type' => 'please wait']);

        $this->after(61);
        $this->qm($player)->assertJson(['type' => 'spawn']);

        $session = $this->sessionOf($player);
        $this->assertSame(['ai_match', QmMatch::firstOrFail()->id, 61], [$session->outcome, $session->qm_match_id, $session->wait_seconds]);
    }

    public function test_match_that_fails_validation_still_counts_as_matched(): void
    {
        $this->setUpQueueLadder();
        // both players get the same spawn location, which validation rejects
        DB::table('qm_maps')->where('ladder_id', $this->ladder->id)->update(['spawn_order' => '1,1']);
        [$a, $b] = [$this->join('a'), $this->join('b')];
        $this->qm($a);
        $this->qm($b)->assertStatus(500);

        $this->assertSame(['matched', 'matched'], [$this->sessionOf($a)->outcome, $this->sessionOf($b)->outcome]);
    }
}
