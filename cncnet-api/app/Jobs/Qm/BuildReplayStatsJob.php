<?php

namespace App\Jobs\Qm;

use App\Http\Services\ChatFlagService;
use App\Http\Services\ReplayService;
use App\Models\GameReplay;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reads a freshly uploaded replay: its canonical seals and chat always, and the game's statistics
 * when this copy is the best one so far. Runs on the post-game queue so the upload request never waits on it.
 */
class BuildReplayStatsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;
    public $timeout = 120;

    private int $gameReplayId;

    public function __construct(int $gameReplayId)
    {
        $this->onQueue('saveladderresult');
        $this->gameReplayId = $gameReplayId;
    }

    public function handle(): void
    {
        $replay = GameReplay::find($this->gameReplayId);
        if ($replay === null)
        {
            return;
        }

        $service = new ReplayService();

        // Nothing to read for a game type whose replays the site has no parser for - this also covers
        // a job queued before the replay was replaced by one of those.
        if (!$service->canParse($replay->game))
        {
            return;
        }

        // Seals first: they say how far this copy reached, which decides whether it is the game's best.
        $service->storeSeals($replay);
        $service->storeChat($replay);
        $service->refreshStats($replay->game_id);

        // Each copy can add lines the others lacked.
        (new ChatFlagService())->refresh($replay->game_id);
    }
}
