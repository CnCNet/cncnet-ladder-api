<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LAUNCH_LADDERS = ['ra2', 'ra2-2v2', 'yr', 'blitz', 'blitz-2v2'];

    public function up(): void
    {
        if (!Schema::hasColumn('ladders', 'match_reports_enabled'))
        {
            Schema::table('ladders', function (Blueprint $table)
            {
                $table->boolean('match_reports_enabled')->default(false);
            });
        }

        DB::table('ladders')
            ->whereIn('abbreviation', self::LAUNCH_LADDERS)
            ->update(['match_reports_enabled' => true]);
    }

    public function down(): void
    {
        Schema::table('ladders', function (Blueprint $table)
        {
            $table->dropColumn('match_reports_enabled');
        });
    }
};
