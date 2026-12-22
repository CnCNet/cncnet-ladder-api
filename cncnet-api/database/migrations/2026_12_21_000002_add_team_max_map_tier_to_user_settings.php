<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('team_max_map_tier')->nullable()->default(null)
                ->comment('Team ladder map preference once unlocked: 1 = tier 1 only, 2 = tiers 1-2, NULL = all maps');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn('team_max_map_tier');
        });
    }
};
