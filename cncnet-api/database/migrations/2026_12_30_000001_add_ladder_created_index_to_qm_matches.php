<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * qm_matches is filtered by ladder and a recent time window (active matches, 24 hour match counts).
 * Without this index each of those requests scanned the whole table and checked the states of every match.
 */
return new class extends Migration
{
    private const INDEX = 'qm_matches_ladder_id_created_at_index';

    public function up(): void
    {
        // Production indexes have been added by hand before, possibly under another name.
        $exists = collect(Schema::getIndexes('qm_matches'))->contains(
            fn ($index) => array_slice($index['columns'], 0, 2) === ['ladder_id', 'created_at']
        );

        if (!$exists)
        {
            Schema::table('qm_matches', function (Blueprint $table)
            {
                $table->index(['ladder_id', 'created_at'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('qm_matches', self::INDEX))
        {
            Schema::table('qm_matches', function (Blueprint $table)
            {
                $table->dropIndex(self::INDEX);
            });
        }
    }
};
