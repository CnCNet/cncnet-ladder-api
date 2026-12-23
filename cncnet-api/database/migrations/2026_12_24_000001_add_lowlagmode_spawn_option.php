<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\SpawnOption;
use App\Models\SpawnOptionType;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The game's low lag mode: "Yes" turns it on for a ladder (or one map), no value leaves it off.
        SpawnOption::makeOne(SpawnOptionType::SPAWN_INI, "Settings.LowLagMode", "Settings", "LowLagMode")->save();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
