<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venues', function (Blueprint $table) {
            $table->id();
            $table->string('name')->index();
            $table->string('address')->nullable();
            $table->timestamps();
        });

        Schema::table('games', function (Blueprint $table) {
            $table->foreignId('venue_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
        });

        DB::transaction(function (): void {
            $venueIds = [];
            $timestamp = now();

            DB::table('games')->select('id', 'venue')->whereNotNull('venue')->chunkById(500, function ($games) use (&$venueIds, $timestamp): void {
                foreach ($games as $game) {
                    $name = trim($game->venue);

                    if ($name === '') {
                        continue;
                    }

                    $venueIds[$name] ??= DB::table('venues')->insertGetId([
                        'name' => $name,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);

                    DB::table('games')->where('id', $game->id)->update(['venue_id' => $venueIds[$name]]);
                }
            });
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropForeign(['venue_id']);
            $table->dropIndex(['venue_id']);
            $table->dropColumn(['venue_id', 'cancelled_at']);
        });

        Schema::dropIfExists('venues');
    }
};
