<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per upset game announced in Discord. It is also the delivery queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upset_alerts', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedInteger('game_id')->unique();
            $table->string('discord_message_id', 32)->nullable();
            // dateTime, not timestamp: MariaDB may give a first timestamp column ON UPDATE CURRENT_TIMESTAMP
            $table->dateTime('posted_at')->nullable()->index();
            $table->dateTime('message_deleted_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->string('last_error')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->foreign('game_id')->references('id')->on('games')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upset_alerts');
    }
};
