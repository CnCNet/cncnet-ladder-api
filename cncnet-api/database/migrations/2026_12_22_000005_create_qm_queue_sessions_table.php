<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Quick Match queue session and how it ended. No foreign keys: the monthly prunes delete
 * qm_match_players and qm_matches rows that sessions still point to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qm_queue_sessions', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedInteger('ladder_id');
            $table->unsignedInteger('player_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('qm_queue_entry_id')->nullable()->comment('Null for refused attempts');
            $table->unsignedBigInteger('qm_match_player_id')->nullable();
            $table->unsignedBigInteger('qm_match_id')->nullable();
            $table->integer('rating')->nullable();
            $table->integer('points')->nullable();
            $table->boolean('is_observer')->default(false);
            $table->boolean('is_restricted')->default(false)->comment('Restricted 2v2 access when the session started');
            // dateTime, not timestamp: MariaDB may give a first timestamp column ON UPDATE CURRENT_TIMESTAMP
            $table->dateTime('joined_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('wait_seconds')->nullable();
            $table->string('outcome', 20)->nullable()->comment('Null while in the queue');
            $table->string('exit_type', 20)->nullable();
            $table->string('last_no_match_reason', 30)->nullable();

            $table->index(['ladder_id', 'ended_at']);
            $table->index('ended_at'); // open sessions across all ladders
            $table->index('qm_queue_entry_id');
            $table->index('qm_match_player_id');
            $table->index('qm_match_id');
            $table->index(['user_id', 'ended_at']);
            $table->index('joined_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qm_queue_sessions');
    }
};
