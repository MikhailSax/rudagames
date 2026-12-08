<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->string('phone', 11)->nullable();
            $table->timestamp('marketing_consent_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable()->index();
            $table->timestamp('chat_allowed_at')->nullable();
            $table->timestamp('chat_revoked_at')->nullable();
            $table->foreignId('support_game_id')->nullable()->constrained('games')->nullOnDelete();
            $table->timestamp('support_requested_at')->nullable();
            $table->index(['provider', 'messenger_id']);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->foreignId('captain_participant_id')->nullable()->constrained('participants')->nullOnDelete();
        });

        Schema::table('game_registrations', function (Blueprint $table) {
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('registered_at')->nullable();
        });

        Schema::table('games', function (Blueprint $table) {
            $table->timestamp('report_ready_at')->nullable();
        });

        Schema::table('game_participations', function (Blueprint $table) {
            $table->timestamp('report_confirmed_at')->nullable();
            $table->foreignId('website_registration_id')->nullable()->unique()->constrained('game_registrations')->nullOnDelete();
            $table->timestamp('registration_matched_at')->nullable();
            $table->boolean('registration_match_manual')->default(false);
        });

        Schema::create('message_scenarios', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('event', 24);
            $table->string('audience', 24);
            $table->text('template');
            $table->string('timing', 24);
            $table->integer('offset')->default(0);
            $table->string('local_time', 5)->nullable();
            $table->string('default_key', 24)->nullable()->unique();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        DB::table('message_scenarios')->insert([
            [
                'name' => 'Подтверждение записи', 'event' => 'confirmation', 'audience' => 'captain',
                'template' => "Команда «{team}» записана на «{game}». Игроков: {players}.\n{date} в {time}, {venue}.\n{url}",
                'timing' => 'immediate', 'offset' => 0, 'local_time' => null, 'default_key' => 'confirmation',
                'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'name' => 'Напоминание накануне', 'event' => 'reminder', 'audience' => 'registered',
                'template' => "Завтра играем в «{game}». Ждём команду «{team}».\n{date} в {time}, {venue}.\n{url}",
                'timing' => 'calendar', 'offset' => -1, 'local_time' => '12:00', 'default_key' => 'reminder',
                'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        Schema::table('registration_deliveries', function (Blueprint $table) {
            $table->foreignId('scenario_id')->nullable()->constrained('message_scenarios')->nullOnDelete();
            $table->unsignedInteger('registration_revision')->default(1);
            $table->timestamp('scheduled_for')->nullable();
            $table->text('message_text')->nullable();
        });

        foreach (DB::table('message_scenarios')->whereNotNull('default_key')->get() as $scenario) {
            DB::table('registration_deliveries')->where('type', $scenario->event)->update(['scenario_id' => $scenario->id]);
        }

        Schema::create('client_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('participation_id')->nullable()->constrained('game_participations')->nullOnDelete();
            $table->foreignId('scenario_id')->nullable()->constrained('message_scenarios')->nullOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 24);
            $table->string('event_key', 150)->unique();
            $table->text('body')->nullable();
            $table->json('photos')->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('last_error', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->boolean('manual')->default(false);
            $table->timestamp('occurred_at');
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['participant_id', 'occurred_at']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_messages');
        Schema::table('registration_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scenario_id');
            $table->dropColumn(['registration_revision', 'scheduled_for', 'message_text']);
        });
        Schema::dropIfExists('message_scenarios');
        Schema::table('game_participations', function (Blueprint $table) {
            $table->dropForeign(['website_registration_id']);
            $table->dropUnique(['website_registration_id']);
            $table->dropColumn(['website_registration_id', 'report_confirmed_at', 'registration_matched_at', 'registration_match_manual']);
        });
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn('report_ready_at'));
        Schema::table('game_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('team_id');
            $table->dropColumn(['revision', 'registered_at']);
        });
        Schema::table('teams', fn (Blueprint $table) => $table->dropConstrainedForeignId('captain_participant_id'));
        Schema::table('participants', function (Blueprint $table) {
            $table->dropIndex(['provider', 'messenger_id']);
            $table->dropIndex(['last_inbound_at']);
            $table->dropConstrainedForeignId('support_game_id');
            $table->dropColumn(['phone', 'marketing_consent_at', 'last_inbound_at', 'chat_allowed_at', 'chat_revoked_at', 'support_requested_at']);
        });
    }
};
