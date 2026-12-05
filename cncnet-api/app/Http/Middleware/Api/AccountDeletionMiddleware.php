<?php

namespace App\Http\Middleware\Api;

use App\Http\Services\QuickMatchService;
use App\Services\Account\AccountDeletionService;
use Closure;

/**
 * Refuses Quick Match requests while the user's account is scheduled for deletion.
 */
class AccountDeletionMiddleware
{
    public function __construct(
        private QuickMatchService $qmService,
        private AccountDeletionService $deletionService,
    ) {
    }

    public function handle($request, Closure $next)
    {
        $scheduledFor = $this->deletionService->pendingUntil($request->user());

        if ($scheduledFor)
        {
            return $this->qmService->onFatalError(
                'Your account is scheduled for deletion on ' . $scheduledFor->copy()->utc()->format('Y-m-d H:i') . ' UTC.' . PHP_EOL .
                'Log in at https://ladder.cncnet.org to cancel the deletion.'
            );
        }

        return $next($request);
    }
}
