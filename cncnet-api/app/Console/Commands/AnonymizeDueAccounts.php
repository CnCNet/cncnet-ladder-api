<?php

namespace App\Console\Commands;

use App\Actions\User\AnonymizeUserAction;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnonymizeDueAccounts extends Command
{
    protected $signature = 'accounts:anonymize-due';

    protected $description = 'Anonymize accounts whose self-service deletion grace period has ended';

    public function handle(AnonymizeUserAction $action): int
    {
        $due = User::whereNull('anonymized_at')
            ->whereNotNull('deletion_scheduled_for')
            ->where('deletion_scheduled_for', '<=', now())
            ->orderBy('id')
            ->get();

        $done = [];
        $count = 0;

        foreach ($due as $user)
        {
            // An earlier user in the same group may already have anonymized this one.
            if (in_array($user->id, $done, true))
            {
                continue;
            }

            try
            {
                $result = $action->execute($user, true);
                $done = array_merge($done, $result->userIds);
                $count += $result->count();
            }
            catch (Throwable $e)
            {
                Log::error("Scheduled anonymization failed for user #{$user->id}: " . get_class($e));
            }
        }

        $this->info("Anonymized {$count} account(s).");

        return self::SUCCESS;
    }
}
