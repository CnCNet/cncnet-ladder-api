<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE qm_canceled_matches MODIFY reason ENUM('player_canceled','failed_launch','connection_failed','load_aborted') NOT NULL DEFAULT 'player_canceled'");
    }

    public function down(): void
    {
        DB::statement("UPDATE qm_canceled_matches SET reason = 'failed_launch' WHERE reason IN ('connection_failed','load_aborted')");
        DB::statement("ALTER TABLE qm_canceled_matches MODIFY reason ENUM('player_canceled','failed_launch') NOT NULL DEFAULT 'player_canceled'");
    }
};
