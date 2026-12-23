<?php

namespace Tests\Feature\Api\Qm;

use App\Models\Ladder;
use App\Models\QmMatch;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Services\Account\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Queueing has to work exactly as before while recording fails, e.g. before the migration has run. */
class QueueSessionFailureTest extends TestCase
{
    use RefreshDatabase;
    use QueueSessionTestHelpers;

    private function breakRecording(): void
    {
        Log::spy();
        DB::connection()->beforeExecuting(function (string $query)
        {
            if (str_contains($query, 'qm_queue_sessions'))
            {
                throw new \RuntimeException('qm_queue_sessions is missing');
            }
        });
    }

    private function assertRecordingFailureLogged(string $action): void
    {
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, "queue session {$action} failed"))->atLeast()->once();
    }

    private function assertMatchMade(array $players, int $lastJoinStatus = 200): void
    {
        $statuses = array_map(fn ($player) => $this->qm($player)->status(), $players);
        $this->assertSame([...array_fill(0, count($players) - 1, 200), $lastJoinStatus], $statuses);

        foreach ($players as $player)
        {
            $this->qm($player)->assertOk()->assertJson(['type' => 'spawn']);
        }
        $this->assertSame(1, QmMatch::count());
    }

    public function test_1v1_match_is_made_when_recording_fails(): void
    {
        $this->setUpQueueLadder();
        $players = [$this->join('a'), $this->join('b')];
        $this->breakRecording();

        $this->assertMatchMade($players);
        $this->assertRecordingFailureLogged('start');
        $this->assertRecordingFailureLogged('record no match reason');
        $this->assertRecordingFailureLogged('mark matched');
    }

    public function test_2v2_match_is_made_when_recording_fails(): void
    {
        $this->setUpQueueLadder(4);
        $players = array_map(fn ($name) => $this->join($name), ['a', 'b', 'c', 'd']);
        $this->breakRecording();

        $this->assertMatchMade($players);
        $this->assertRecordingFailureLogged('mark matched');
    }

    public function test_clan_match_is_made_when_recording_fails(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        $players = $this->joinClans();
        $this->breakRecording();

        // Clan matches already fail team validation after the match is saved, recording or not.
        $this->assertMatchMade($players, 500);
        $this->assertRecordingFailureLogged('mark matched');
    }

    public function test_ai_match_is_given_when_recording_fails(): void
    {
        $this->setUpQueueLadder();
        $this->giveAiMatchToQueuedPlayers();
        $player = $this->join('solo');
        $this->breakRecording();

        $this->qm($player)->assertJson(['type' => 'please wait']);
        $this->qm($player)->assertOk()->assertJson(['type' => 'spawn']);

        $this->assertRecordingFailureLogged('mark AI match');
    }

    public function test_quit_refusal_and_prune_work_when_recording_fails(): void
    {
        $this->setUpQueueLadder(4, Ladder::TWO_VS_TWO);
        [$quitter, $idle] = [$this->join('quitter'), $this->join('idle')];
        $locked = $this->join('locked', ['unrestricted_2v2' => false]);
        $this->breakRecording();

        $this->qm($quitter)->assertOk();
        $this->qm($idle)->assertOk();
        $this->qm($quitter, 'quit')->assertExactJson(['type' => 'quit']);
        $this->qm($locked)->assertOk()->assertJson(['type' => 'fatal']);
        $this->after(120);
        $this->artisan('clear_inactive_queue_entries')->assertSuccessful();

        $this->assertSame(0, QmQueueEntry::count());
        foreach (['end by quit', 'record refused', 'end inactive', 'close orphaned'] as $action)
        {
            $this->assertRecordingFailureLogged($action);
        }
    }

    public function test_account_deletion_works_when_recording_fails(): void
    {
        Mail::fake();
        $this->setUpQueueLadder();
        $player = $this->join('leaver');
        $this->qm($player);
        $this->breakRecording();

        app(AccountDeletionService::class)->request(User::find($player->user_id));

        $this->assertSame(0, QmQueueEntry::count());
        $this->assertNotNull(User::find($player->user_id)->deletion_requested_at);
        $this->assertRecordingFailureLogged('end removed');
    }
}
