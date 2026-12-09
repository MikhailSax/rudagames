<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->decimal('manual_revenue', 12, 2)->nullable();
            $table->decimal('unverified_revenue', 12, 2)->nullable();
        });

        foreach (DB::table('games')->select('id', 'actual_revenue')->lazyById() as $game) {
            $tickets = DB::table('game_participations')->where('game_id', $game->id);
            $incomes = DB::table('incomes')->where('game_id', $game->id);
            $itemized = $tickets->exists() || $incomes->exists();
            $derived = $itemized ? round((float) $tickets->sum('revenue') + (float) $incomes->sum('amount'), 2) : null;
            $unverified = $game->actual_revenue !== null
                && (! $itemized || (float) $game->actual_revenue !== $derived);

            DB::table('games')->where('id', $game->id)->update([
                'actual_revenue' => $derived ?? $game->actual_revenue,
                'unverified_revenue' => $unverified ? $game->actual_revenue : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->dropColumn(['manual_revenue', 'unverified_revenue']);
        });
    }
};
