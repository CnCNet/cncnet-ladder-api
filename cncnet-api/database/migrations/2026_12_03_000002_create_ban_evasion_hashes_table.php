<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ban_evasion_hashes', function (Blueprint $table) {
            $table->increments('id');
            $table->enum('type', ['email', 'ip', 'qm_user_id']);
            $table->char('hash', 64);
            $table->unsignedInteger('source_user_id')->nullable();
            $table->timestamps();

            $table->index(['type', 'hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ban_evasion_hashes');
    }
};
