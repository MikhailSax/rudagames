<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', fn (Blueprint $table) => $table->json('notice_draft')->nullable());
        Schema::table('client_messages', fn (Blueprint $table) => $table->uuid('game_notice_revision')->nullable());
    }

    public function down(): void
    {
        Schema::table('client_messages', fn (Blueprint $table) => $table->dropColumn('game_notice_revision'));
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn('notice_draft'));
    }
};
