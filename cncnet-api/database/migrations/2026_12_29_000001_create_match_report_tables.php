<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Player reports about matches. The message table is also the Discord delivery queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_report_threads', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedInteger('game_id')->unique();
            $table->string('discord_thread_id', 32)->nullable();
            // dateTime, not timestamp: MariaDB may give a first timestamp column ON UPDATE CURRENT_TIMESTAMP
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->foreign('game_id')->references('id')->on('games')->cascadeOnDelete();
        });

        Schema::create('match_reports', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedInteger('game_id');
            $table->unsignedInteger('user_id')->comment('Account that submitted');
            $table->unsignedInteger('primary_user_id')->comment('Primary account at submission');
            $table->unsignedInteger('reported_player_id')->nullable()->comment('Null when not applicable');
            $table->string('tag', 30);
            $table->boolean('is_anonymous');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->foreign('game_id')->references('id')->on('games')->cascadeOnDelete();
            $table->unique(['game_id', 'primary_user_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('match_report_messages', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('match_report_thread_id')->constrained('match_report_threads')->cascadeOnDelete();
            $table->foreignId('match_report_id')->nullable()->comment('Null for a wash note')
                ->constrained('match_reports')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->text('body')->nullable()->comment('JSON; null once erased');
            $table->text('evidence_links')->nullable()->comment('JSON list');
            $table->dateTime('posted_at')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index(['posted_at', 'failed_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_report_messages');
        Schema::dropIfExists('match_reports');
        Schema::dropIfExists('match_report_threads');
    }
};
