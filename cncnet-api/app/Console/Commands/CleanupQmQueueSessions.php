<?php

namespace App\Console\Commands;

use App\Http\Services\QmQueueSessionService;
use Illuminate\Console\Command;

class CleanupQmQueueSessions extends Command
{
    protected $name = 'QmQueueSessions:prune';

    protected $description = 'Deletes queue sessions older than the retention period';

    public function handle(): void
    {
        app(QmQueueSessionService::class)->pruneOld();
    }
}
