<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_members', function (Blueprint $table) {
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->primary(['team_id', 'participant_id']);
            $table->timestamps();
        });

        Schema::create('team_access_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('team_name');
            $table->char('name_key', 64);
            $table->string('explanation', 500)->nullable();
            $table->string('decision', 12)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_captain')->nullable()->constrained('participants')->nullOnDelete();
            $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['kind', 'decision', 'team_id']);
            $table->index(['participant_id', 'kind', 'name_key', 'decision'], 'team_access_applicant_index');
        });

        Schema::table('game_registrations', function (Blueprint $table) {
            $table->index(['game_id', 'team_id', 'cancelled_at'], 'game_team_registration_index');
        });
        Schema::table('registration_deliveries', function (Blueprint $table) {
            $table->foreignId('recipient_id')->nullable()->constrained('participants')->cascadeOnDelete();
        });
        DB::table('registration_deliveries')->update([
            'recipient_id' => DB::table('game_registrations')->select('participant_id')
                ->whereColumn('game_registrations.id', 'registration_deliveries.registration_id'),
        ]);
        DB::table('message_scenarios')->whereIn('event', ['confirmation', 'reminder'])->update(['audience' => 'team']);
    }

    public function down(): void
    {
        DB::table('message_scenarios')->where('event', 'confirmation')->update(['audience' => 'captain']);
        DB::table('message_scenarios')->where('event', 'reminder')->update(['audience' => 'registered']);
        Schema::table('registration_deliveries', fn (Blueprint $table) => $table->dropConstrainedForeignId('recipient_id'));
        Schema::table('game_registrations', fn (Blueprint $table) => $table->dropIndex('game_team_registration_index'));
        Schema::dropIfExists('team_access_requests');
        Schema::dropIfExists('team_members');
    }
};
