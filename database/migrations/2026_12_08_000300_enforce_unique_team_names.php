<?php

use App\Models\Team;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', fn (Blueprint $table) => $table->char('unique_name_key', 64)->nullable()->unique());

        $seen = [];
        DB::table('teams')->select(['id', 'current_name'])->chunkById(250, function ($teams) use (&$seen): void {
            foreach ($teams as $team) {
                $key = Team::nameFingerprint($team->current_name);
                if (! isset($seen[$key])) {
                    DB::table('teams')->where('id', $team->id)->whereNull('unique_name_key')
                        ->where('current_name', $team->current_name)->update(['unique_name_key' => $key]);
                    $seen[$key] = true;
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropUnique(['unique_name_key']);
            $table->dropColumn('unique_name_key');
        });
    }
};
