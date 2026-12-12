<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_registrations', function (Blueprint $table) {
            $table->dropForeign(['participant_id']);
            $table->foreignId('participant_id')->nullable()->change();
            $table->foreign('participant_id')->references('id')->on('participants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('game_registrations')->whereNull('participant_id')->exists()) {
            throw new RuntimeException('Cannot require a participant for registrations whose account was deleted.');
        }

        Schema::table('game_registrations', function (Blueprint $table) {
            $table->dropForeign(['participant_id']);
            $table->foreignId('participant_id')->nullable(false)->change();
            $table->foreign('participant_id')->references('id')->on('participants')->restrictOnDelete();
        });
    }
};
