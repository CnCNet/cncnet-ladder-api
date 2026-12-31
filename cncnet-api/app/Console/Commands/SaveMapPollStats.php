<?php

namespace App\Console\Commands;

use App\Models\MapPoll;
use App\Services\MapPolls\MapPollResults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SaveMapPollStats extends Command
{
    protected $signature = 'map-polls:save-stats';

    protected $description = 'Save the games and veto figures of closed map polls before Quick Match data is pruned';

    public function handle(MapPollResults $results): int
    {
        // Deploys do not run migrations.
        if (!Schema::hasTable('map_polls'))
        {
            return self::SUCCESS;
        }

        $polls = MapPoll::with('maps')
            ->whereNull('stats_saved_at')
            ->where(fn ($q) => $q->whereNotNull('closed_at')->orWhere('closes_at', '<=', now()))
            ->get();

        foreach ($polls as $poll)
        {
            $results->saveStats($poll);
            $this->info("Saved the figures of map poll {$poll->id}");
        }

        return self::SUCCESS;
    }
}
