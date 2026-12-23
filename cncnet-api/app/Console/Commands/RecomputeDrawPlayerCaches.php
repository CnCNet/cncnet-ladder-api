<?php

namespace App\Console\Commands;

use App\Models\PlayerCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off backfill: washed (draw) games used to be counted in player_caches.games, showing as losses.
 * Recomputes games/wins (and nothing else) for every player cache whose player has a draw row on a valid
 * best report in that cache's ladder history.
 */
class RecomputeDrawPlayerCaches extends Command
{
    protected $signature = 'player_cache:recompute_draws
                            {--history=* : Ladder history id(s) to fix (default: all histories)}
                            {--chunk=500 : Caches per chunk}
                            {--dry-run : Report how many caches would change without writing}';

    protected $description = 'Recomputes games/wins of player caches that include washed (draw) games so they stop counting as losses';

    public function handle(): int
    {
        $historyIds = collect($this->option('history'))->filter()->map(fn($id) => (int) $id);
        $chunk = max(1, (int) $this->option('chunk'));
        $dryRun = (bool) $this->option('dry-run');

        $query = PlayerCache::query()
            ->whereExists(function ($q)
            {
                $q->select(DB::raw(1))
                    ->from('player_game_reports')
                    ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
                    ->join('games', 'games.id', '=', 'game_reports.game_id')
                    ->whereColumn('player_game_reports.player_id', 'player_caches.player_id')
                    ->whereColumn('games.ladder_history_id', 'player_caches.ladder_history_id')
                    ->where('game_reports.valid', true)
                    ->where('game_reports.best_report', true)
                    ->where('player_game_reports.draw', true)
                    ->where('player_game_reports.spectator', false);
            });

        if ($historyIds->isNotEmpty())
        {
            $query->whereIn('player_caches.ladder_history_id', $historyIds->all());
        }

        $checked = 0;
        $changed = 0;
        $skipped = 0;

        $query->with(['player', 'history'])->chunkById($chunk, function ($caches) use (&$checked, &$changed, &$skipped, $dryRun)
        {
            foreach ($caches as $cache)
            {
                $checked++;

                $player = $cache->player;
                $history = $cache->history;
                if ($player === null || $history === null)
                {
                    $skipped++;
                    continue;
                }

                $games = $player->gamesExcludingDraws($history);
                $wins = $player->wins($history);

                if ((int) $cache->games === $games && (int) $cache->wins === $wins)
                    continue;

                $changed++;
                if (!$dryRun)
                {
                    $cache->games = $games;
                    $cache->wins = $wins;
                    $cache->save();
                }
            }
        }, 'player_caches.id', 'id');

        $verb = $dryRun ? 'would change' : 'changed';
        $this->info("Checked {$checked} cache(s), {$verb} {$changed}" . ($skipped ? ", skipped {$skipped} without player/history" : ''));

        return self::SUCCESS;
    }
}
