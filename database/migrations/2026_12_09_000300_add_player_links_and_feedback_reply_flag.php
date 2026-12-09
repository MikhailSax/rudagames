<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table): void {
            $table->foreignId('player_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('game_feedback', function (Blueprint $table): void {
            $table->boolean('needs_reply')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('game_feedback', function (Blueprint $table): void {
            $table->dropColumn('needs_reply');
        });

        Schema::table('participants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('player_id');
        });
    }
};
