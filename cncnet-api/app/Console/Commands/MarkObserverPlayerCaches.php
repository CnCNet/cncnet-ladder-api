<?php

namespace App\Console\Commands;

use App\Models\LadderHistory;
use App\Models\PlayerCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off backfill: observed games used to be counted in player_caches.games (showing as losses).
 * Marks the cache of every player who observed a game in the selected ladder histories so the next
 * update_player_cache run recomputes their games/wins without spectator reports.
 */
class MarkObserverPlayerCaches extends Command
{
    protected $signature = 'player_cache:mark_observers
                            {--history=* : Ladder history id(s) to fix (default: histories for the current month)}';

    protected $description = 'Marks player caches of observers for recompute so observed games stop counting as losses';

    public function handle(): int
    {
        $historyIds = collect($this->option('history'))->filter()->map(fn($id) => (int) $id);

        if ($historyIds->isEmpty())
        {
            $historyIds = LadderHistory::where('starts', '<=', now())
                ->where('ends', '>=', now())
                ->pluck('id');
        }

        $caches = PlayerCache::whereIn('ladder_history_id', $historyIds)
            ->whereExists(function ($q)
            {
                $q->select(DB::raw(1))
                    ->from('player_game_reports')
                    ->join('games', 'games.id', '=', 'player_game_reports.game_id')
                    ->whereColumn('player_game_reports.player_id', 'player_caches.player_id')
                    ->whereColumn('games.ladder_history_id', 'player_caches.ladder_history_id')
                    ->where('player_game_reports.spectator', true);
            })
            ->get();

        foreach ($caches as $cache)
        {
            $cache->mark();
        }

        $this->info("Marked {$caches->count()} player cache(s) across " . $historyIds->count() . " ladder history(s). Run update_player_cache to recompute.");

        return self::SUCCESS;
    }
}
