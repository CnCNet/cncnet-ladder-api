<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('streams_on_youtube')
                ->default(false)
                ->after('youtube_profile')
                ->comment('Admin-set: user streams every QM game they play on YouTube');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('streams_on_youtube');
        });
    }
};
