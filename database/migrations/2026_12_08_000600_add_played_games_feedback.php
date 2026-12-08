<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_membership_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->dateTime('joined_at');
            $table->dateTime('left_at')->nullable();
            $table->index(['team_id', 'participant_id', 'left_at'], 'membership_team_participant_end');
            $table->index(['participant_id', 'team_id'], 'membership_participant_team');
        });

        $now = now(config('games.timezone'))->toDateTimeString();
        $captains = DB::table('teams')->whereNull('archived_at')->whereNotNull('captain_participant_id')
            ->selectRaw('id as team_id, captain_participant_id as participant_id, ? as joined_at', [$now]);
        $members = DB::table('team_members')->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->whereNull('teams.archived_at')
            ->selectRaw('team_members.team_id, team_members.participant_id, ? as joined_at', [$now]);

        DB::table('team_membership_periods')->insertUsing(['team_id', 'participant_id', 'joined_at'], $captains->union($members));

        Schema::create('game_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->boolean('edited')->default(false);
            $table->timestamps();
            $table->unique(['game_id', 'team_id', 'participant_id']);
            $table->index('processed_at');
        });

        if (! DB::table('message_scenarios')->where('event', 'after_game')->exists()) {
            DB::table('message_scenarios')->insert([
                'name' => 'Благодарность и отзыв',
                'event' => 'after_game',
                'audience' => 'attended',
                'template' => "Спасибо за игру «{game}»! Поделитесь впечатлениями.\n{feedback_url}",
                'timing' => 'immediate',
                'offset' => 0,
                'default_key' => 'game_feedback',
                'enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('message_scenarios')->where('default_key', 'game_feedback')->delete();
        Schema::dropIfExists('game_feedback');
        Schema::dropIfExists('team_membership_periods');
    }
};
