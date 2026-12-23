<?php

namespace Tests\Feature\Api\Qm;

use App\Actions\User\AnonymizeUserAction;
use App\Jobs\Qm\FindOpponentJob;
use App\Models\ClanPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Services\Account\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class QueueSessionRemovalTest extends TestCase
{
    use RefreshDatabase;
    use QueueSessionTestHelpers;

    public function test_prune_command_ends_inactive_sessions_as_client_gone(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('gone');
        $this->qm($player);
        $this->after(300);
        $this->qm($player);

        $this->after(390);
        $this->artisan('clear_inactive_queue_entries')->assertSuccessful();

        $session = $this->sessionOf($player);
        $this->assertSame(['gave_up', 'client_gone', 300], [$session->outcome, $session->exit_type, $session->wait_seconds]);
        $this->assertSame(0, QmQueueEntry::count());
    }

    public function test_prune_command_closes_sessions_without_a_queue_entry(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('lost');
        $this->qm($player);
        QmQueueEntry::query()->delete();

        $this->artisan('clear_inactive_queue_entries')->assertSuccessful();

        $this->assertSame('removed', $this->sessionOf($player)->outcome);
    }

    public function test_clan_player_without_a_clan_is_removed(): void
    {
        $this->setUpQueueLadder(4, clan: true);
        [$player] = $this->joinClans();
        $this->qm($player);
        $entryId = QmQueueEntry::firstOrFail()->id;
        ClanPlayer::where('player_id', $player->id)->delete();

        (new FindOpponentJob($entryId, 3))->handle();

        $this->assertSame('removed', $this->sessionOf($player)->outcome);
        $this->assertSame(0, QmQueueEntry::count());
    }

    public function test_entry_without_a_qm_player_is_removed(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('ghost');
        $this->qm($player);
        $entryId = QmQueueEntry::firstOrFail()->id;
        DB::table('qm_match_players')->where('player_id', $player->id)->delete();

        (new FindOpponentJob($entryId, 0))->handle();

        $this->assertSame('removed', $this->sessionOf($player)->outcome);
    }

    public function test_account_deletion_request_ends_the_session_as_removed(): void
    {
        Mail::fake();
        $this->setUpQueueLadder();
        $player = $this->join('leaver');
        $this->qm($player);

        app(AccountDeletionService::class)->request(User::find($player->user_id));

        $this->assertSame('removed', $this->sessionOf($player)->outcome);
        $this->assertNotNull($this->sessionOf($player)->ended_at);
    }

    public function test_anonymization_ends_the_session_as_removed(): void
    {
        Mail::fake();
        $this->setUpQueueLadder();
        $player = $this->join('anon');
        $this->qm($player);

        app(AnonymizeUserAction::class)->execute(User::find($player->user_id));

        $this->assertSame('removed', $this->sessionOf($player)->outcome);
    }

    public function test_rolled_back_deletion_leaves_the_session_open(): void
    {
        $this->setUpQueueLadder();
        $player = $this->join('stays');
        $this->qm($player);

        try
        {
            DB::transaction(function () use ($player)
            {
                app(AccountDeletionService::class)->removeQueueEntries(collect([User::find($player->user_id)]));
                throw new \RuntimeException('roll back');
            });
        }
        catch (\RuntimeException)
        {
        }

        $this->assertNull($this->sessionOf($player)->ended_at);
        $this->assertSame(1, QmQueueEntry::count());
    }
}
