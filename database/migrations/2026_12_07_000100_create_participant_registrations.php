<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->string('cancellation_reason', 32)->nullable();
        });

        Schema::create('participants', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 16);
            $subject = $table->string('provider_subject');
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $subject->charset('utf8mb4')->collation('utf8mb4_bin');
            }
            $table->string('name')->nullable();
            $table->string('messenger_id', 32)->nullable();
            $table->string('notification_status', 24)->default('unconfirmed');
            $table->timestamp('notification_status_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_subject']);
        });

        Schema::create('game_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->restrictOnDelete();
            $table->foreignId('participant_id')->index()->constrained()->restrictOnDelete();
            $table->string('team_name');
            $table->unsignedSmallInteger('players_count');
            $table->string('captain_name');
            $table->string('captain_phone', 11);
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['game_id', 'participant_id']);
        });

        Schema::create('registration_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->index()->constrained('game_registrations')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('event_key', 100)->unique();
            $table->string('status', 24)->default('pending');
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_deliveries');
        Schema::dropIfExists('game_registrations');
        Schema::dropIfExists('participants');

        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn('cancellation_reason');
        });
    }
};
