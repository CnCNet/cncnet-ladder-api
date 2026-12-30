<?php

namespace App\Services\Account;

use App\Http\Services\QmQueueSessionService;
use App\Mail\AccountDeletionScheduledMail;
use App\Models\Player;
use App\Models\QmQueueEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Self-service account deletion: request, cancel and pending state.
 * The deletion state applies to the whole duplicate group of the user.
 */
class AccountDeletionService
{
    /**
     * Schedules the group for anonymization after the grace period.
     * Returns the scheduled date.
     */
    public function request(User $user): Carbon
    {
        $now = now();
        $scheduledFor = $now->copy()->addDays((int) config('account_deletion.grace_days'));

        $members = $this->activeMembers($user);

        DB::transaction(function () use ($members, $now, $scheduledFor)
        {
            User::whereIn('id', $members->pluck('id'))->update([
                'deletion_requested_at' => $now,
                'deletion_scheduled_for' => $scheduledFor,
            ]);

            $this->removeQueueEntries($members);
        });

        $user->forgetGroupDeletionMemo();

        try
        {
            Mail::to($user->email)->send(new AccountDeletionScheduledMail($scheduledFor));
        }
        catch (Throwable $e)
        {
            Log::error("Account deletion scheduled but notification email failed for user #{$user->id}");
        }

        return $scheduledFor;
    }

    public function cancel(User $user): void
    {
        $members = $this->activeMembers($user);

        DB::transaction(function () use ($members)
        {
            User::whereIn('id', $members->pluck('id'))->update([
                'deletion_requested_at' => null,
                'deletion_scheduled_for' => null,
            ]);
        });

        $user->forgetGroupDeletionMemo();
    }

    public function pendingUntil(User $user): ?Carbon
    {
        return $user->groupDeletionScheduledFor();
    }

    /**
     * Deletes the queue entries of every player owned by the given users.
     */
    public function removeQueueEntries(Collection $users): int
    {
        $playerIds = Player::whereIn('user_id', $users->pluck('id'))->pluck('id');

        $entries = QmQueueEntry::whereHas('qmPlayer', function ($q) use ($playerIds)
        {
            $q->whereIn('player_id', $playerIds);
        });

        $entryIds = (clone $entries)->pluck('id')->all();
        $deleted = $entries->delete();

        // Both callers run in a transaction, and a rollback must leave the sessions open.
        DB::afterCommit(fn () => app(QmQueueSessionService::class)->endRemoved($entryIds));

        return $deleted;
    }

    private function activeMembers(User $user): Collection
    {
        return $user->collectDuplicates(true)->filter(fn (User $u) => !$u->isAnonymized())->values();
    }
}
