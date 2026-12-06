<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off fix for player_caches rows whose player_name was left stale by admin renames.
 *
 * Sets player_caches.player_name to the current players.username wherever the two differ.
 * The comparison is binary because both columns use a case-insensitive collation.
 * Safe to run repeatedly; a run with nothing stale updates 0 rows.
 */
class SyncPlayerCacheNames extends Command
{
    protected $signature = 'player_cache:sync_names
                            {--dry-run : List the rows that would change without writing}';

    protected $description = 'Sets player_caches.player_name to the current players.username where they differ (fixes names left stale by admin renames)';

    public function handle(): int
    {
        $stale = fn ($q) => $q->join('players', 'players.id', '=', 'player_caches.player_id')
            ->whereRaw('CAST(player_caches.player_name AS BINARY) <> CAST(players.username AS BINARY)');

        if ($this->option('dry-run'))
        {
            $query = $stale(DB::table('player_caches'))
                ->select(
                    'player_caches.id',
                    'player_caches.ladder_history_id',
                    'player_caches.player_id',
                    'player_caches.player_name',
                    'players.username'
                );

            $count = (clone $query)->count();

            foreach ($query->lazyById(500, 'player_caches.id', 'id') as $row)
            {
                $this->line("cache {$row->id} history {$row->ladder_history_id} player {$row->player_id}: '{$row->player_name}' -> '{$row->username}'");
            }

            $this->info("Would update {$count} player cache row(s)");
            return self::SUCCESS;
        }

        $updated = $stale(DB::table('player_caches'))
            ->update(['player_caches.player_name' => DB::raw('players.username')]);

        $this->info("Updated {$updated} player cache row(s)");
        return self::SUCCESS;
    }
}
