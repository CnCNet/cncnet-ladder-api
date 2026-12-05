<?php

namespace App\Console\Commands;

use App\Http\Services\QmCanceledMatchService;
use App\Models\Game;
use App\Models\QmCanceledMatch;
use Carbon\Carbon;
use Illuminate\Console\Command;

class DetectFailedGameLaunches extends Command
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $name = 'qm:detect-failed-launches';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Detect QM games that were created but never launched (no player game reports)';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * Finds games that:
     * 1. Have a qm_match_id (were created from Quick Match)
     * 2. Are between 20 minutes and 24 hours old (to avoid false positives for games in progress)
     * 3. Have no player_game_reports (game never launched or crashed during loading)
     * 4. Haven't already been logged in qm_canceled_matches
     *
     * Each match is classified from its qm_match_states as load_aborted, connection_failed or failed_launch.
     *
     * Note: False positives (long games) are auto-cleaned when reports arrive via saveLadderResult
     *
     * @return mixed
     */
    public function handle()
    {
        $service = app(QmCanceledMatchService::class);

        $timeThreshold = Carbon::now()->subMinutes(20);

        $failedGames = Game::whereNotNull('qm_match_id')
            ->where('created_at', '<', $timeThreshold)
            ->where('created_at', '>', Carbon::now()->subHours(24))
            ->whereDoesntHave('player_game_reports') // No reports submitted
            ->with(['qmMatch.map.map', 'qmMatch.players.player']) // Eager load for performance
            ->get();

        // Batch check for already-logged matches (any reason) to avoid N+1 queries
        $loggedMatchIds = QmCanceledMatch::whereIn('qm_match_id', $failedGames->pluck('qm_match_id'))
            ->pluck('qm_match_id')
            ->toArray();

        $games = $failedGames
            ->filter(fn($game) => $game->qmMatch && !in_array($game->qm_match_id, $loggedMatchIds))
            ->values();

        $states = $service->loadStates($games->pluck('qm_match_id')->all());

        $recoveredIds = [];
        foreach ($games as $game)
        {
            $matchStates = $states->get($game->qm_match_id, collect());
            $recoveredIds = array_merge($recoveredIds, $service->recoveredPlayerIds($game->qmMatch, $matchStates));
        }
        $usernames = $service->loadUsernames(array_values(array_unique($recoveredIds)));

        $counts = [
            QmCanceledMatch::REASON_LOAD_ABORTED => 0,
            QmCanceledMatch::REASON_CONNECTION_FAILED => 0,
            QmCanceledMatch::REASON_FAILED_LAUNCH => 0,
        ];

        foreach ($games as $game)
        {
            $row = $service->recordDetectedFailure(
                $game->qmMatch,
                $states->get($game->qm_match_id, collect()),
                $usernames
            );

            if ($row)
            {
                $counts[$row->reason]++;
            }
        }

        $total = array_sum($counts);
        $this->info("Detected and logged {$total} failed game launches ({$counts['load_aborted']} load aborted, {$counts['connection_failed']} connection failed, {$counts['failed_launch']} unknown)");

        return 0;
    }
}
