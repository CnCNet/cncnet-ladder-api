<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Polls on the maps of a ladder's pool. The maps are copied, so later pool edits do not change a poll.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('map_polls', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedInteger('ladder_id');
            $table->unsignedInteger('map_pool_id')->comment('Pool when opened; pools can be deleted');
            $table->text('title')->comment('JSON');
            // dateTime, not timestamp: MariaDB may give a first timestamp column ON UPDATE CURRENT_TIMESTAMP
            $table->dateTime('closes_at');
            $table->dateTime('closed_at')->nullable()->comment('Set only when closed early');
            $table->dateTime('stats_from')->nullable();
            $table->unsignedInteger('stats_entries')->nullable();
            $table->dateTime('stats_saved_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->foreign('ladder_id')->references('id')->on('ladders')->cascadeOnDelete();
            $table->index(['ladder_id', 'closes_at']);
        });

        Schema::create('map_poll_maps', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('map_poll_id')->constrained('map_polls')->cascadeOnDelete();
            $table->unsignedInteger('qm_map_id');
            $table->unsignedInteger('bit_idx')->comment('Position when opened');
            $table->string('name');
            $table->string('image_path')->nullable();
            $table->unsignedInteger('games_played')->nullable();
            $table->unsignedInteger('vetoes')->nullable();

            $table->unique(['map_poll_id', 'qm_map_id']);
        });

        Schema::create('map_poll_ballots', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('map_poll_id')->constrained('map_polls')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->index()->comment('Account that saved it last');
            $table->unsignedInteger('primary_user_id')->index()->comment('Primary account at that save');
            $table->text('comment')->nullable()->comment('JSON');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['map_poll_id', 'primary_user_id']);
        });

        Schema::create('map_poll_votes', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('map_poll_ballot_id')->constrained('map_poll_ballots')->cascadeOnDelete();
            $table->foreignId('map_poll_map_id')->constrained('map_poll_maps')->cascadeOnDelete();
            $table->boolean('is_like');

            $table->unique(['map_poll_ballot_id', 'map_poll_map_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_poll_votes');
        Schema::dropIfExists('map_poll_ballots');
        Schema::dropIfExists('map_poll_maps');
        Schema::dropIfExists('map_polls');
    }
};
