<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_map_tier_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->comment('Primary account');
            $table->unsignedInteger('ladder_id');
            $table->timestamp('locked_alerted_at')->nullable();
            $table->timestamp('unlocked_at')->nullable()->comment('First seen at or above the unlock threshold');
            $table->timestamp('unlocked_alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'ladder_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_map_tier_notices');
    }
};
