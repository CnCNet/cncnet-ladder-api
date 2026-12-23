<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qm_ladder_rules', function (Blueprint $table) {
            $table->unsignedInteger('team_map_unlock_games')->default(0)
                ->comment('Team ladders: lifetime valid games before maps above tier 1 unlock; 0 = off');
        });
    }

    public function down(): void
    {
        Schema::table('qm_ladder_rules', function (Blueprint $table) {
            $table->dropColumn('team_map_unlock_games');
        });
    }
};
