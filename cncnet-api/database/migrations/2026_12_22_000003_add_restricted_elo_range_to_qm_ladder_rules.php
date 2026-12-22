<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qm_ladder_rules', function (Blueprint $table)
        {
            $table->unsignedInteger('restricted_elo_range')->default(0)->after('points_per_second');
            $table->unsignedInteger('restricted_assumed_elo')->default(1100)->after('restricted_elo_range');
        });
    }

    public function down(): void
    {
        Schema::table('qm_ladder_rules', function (Blueprint $table)
        {
            $table->dropColumn(['restricted_elo_range', 'restricted_assumed_elo']);
        });
    }
};
