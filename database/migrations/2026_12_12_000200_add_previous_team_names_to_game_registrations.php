<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_registrations', function (Blueprint $table) {
            $table->json('previous_team_names')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_registrations', function (Blueprint $table) {
            $table->dropColumn('previous_team_names');
        });
    }
};
