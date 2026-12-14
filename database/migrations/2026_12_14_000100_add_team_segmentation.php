<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_segmentation_rules', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedBigInteger('developing_games')->default(2);
            $table->unsignedBigInteger('regular_games')->default(5);
            $table->unsignedBigInteger('core_games')->default(15);
            $table->unsignedBigInteger('cooling_days')->default(30);
            $table->unsignedBigInteger('dormant_days')->default(90);
            $table->unsignedBigInteger('lost_days')->default(365);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at')->nullable();
        });
        DB::table('team_segmentation_rules')->insert(['id' => 1]);

        Schema::table('game_participations', function (Blueprint $table) {
            $table->boolean('legacy_attendance_verified')->default(false);
        });
        Schema::table('ruda_registrations', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ruda_registrations', fn (Blueprint $table) => $table->dropColumn('cancelled_at'));
        Schema::table('game_participations', fn (Blueprint $table) => $table->dropColumn('legacy_attendance_verified'));
        Schema::dropIfExists('team_segmentation_rules');
    }
};
