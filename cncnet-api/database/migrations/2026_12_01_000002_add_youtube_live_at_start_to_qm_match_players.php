<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qm_match_players', function (Blueprint $table) {
            $table->boolean('youtube_live_at_start')
                ->default(false)
                ->after('twitch_live_at_start')
                ->comment('Player was flagged as streaming on YouTube when the row was created');
        });
    }

    public function down(): void
    {
        Schema::table('qm_match_players', function (Blueprint $table) {
            $table->dropColumn('youtube_live_at_start');
        });
    }
};
