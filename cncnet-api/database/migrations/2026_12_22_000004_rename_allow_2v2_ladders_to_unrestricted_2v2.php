<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same meaning and default as before (true = no 2v2 restriction), so the values are kept as they are.
     */
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->renameColumn('allow_2v2_ladders', 'unrestricted_2v2');
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->renameColumn('unrestricted_2v2', 'allow_2v2_ladders');
        });
    }
};
