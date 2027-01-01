<?php

namespace Tests\Feature\MapPolls;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

trait HidesMapPollTables
{
    /**
     * Runs the callback as if the poll migration had not been run. Renaming commits the test's
     * transaction, so the next test starts from a fresh database.
     */
    private function withoutPollTables(Closure $callback): void
    {
        $tables = ['map_poll_votes', 'map_poll_ballots', 'map_poll_maps', 'map_polls'];
        RefreshDatabaseState::$migrated = false;
        Schema::disableForeignKeyConstraints();

        try
        {
            foreach ($tables as $table)
            {
                Schema::rename($table, "hidden_{$table}");
            }

            $callback();
        }
        finally
        {
            foreach ($tables as $table)
            {
                if (Schema::hasTable("hidden_{$table}"))
                {
                    Schema::rename("hidden_{$table}", $table);
                }
            }
            Schema::enableForeignKeyConstraints();
        }
    }
}
