<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Set qm_maps.ladder_id from the map pool each map belongs to.
     *
     * Cloning a map pool copied its maps without changing ladder_id, so most maps in the live pools
     * carry the ID of the ladder they were first created on, or 0 on rows older than the column.
     * A map pool belongs to exactly one ladder, so the pool's ladder_id is the correct value.
     *
     * Nothing depends on this for correctness any more (map pick checks go through the pool), but
     * the column should not lie. QmMap's saving hook keeps it in step from here on.
     *
     * Data only and idempotent; down() does nothing because the old values were wrong.
     */
    public function up(): void
    {
        DB::statement('
            UPDATE qm_maps
            JOIN map_pools ON map_pools.id = qm_maps.map_pool_id
            SET qm_maps.ladder_id = map_pools.ladder_id
            WHERE map_pools.ladder_id IS NOT NULL
              AND map_pools.ladder_id > 0
              AND NOT (qm_maps.ladder_id <=> map_pools.ladder_id)
        ');
    }

    public function down(): void
    {
        //
    }
};
