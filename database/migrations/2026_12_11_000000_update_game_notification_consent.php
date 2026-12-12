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
            $table->timestamp('marketing_declined_at')->nullable();
            $table->timestamp('marketing_revoked_at')->nullable();
        });

        DB::table('message_scenarios')->where('default_key', 'reminder')->update(['timing' => 'calendar', 'offset' => -1, 'local_time' => '19:00']);
        DB::table('message_scenarios')->insert([
            'name' => 'Напоминание в день игры',
            'event' => 'reminder',
            'audience' => 'team',
            'template' => "Сегодня играем в «{game}». Ждём команду «{team}».\n{date} в {time}, {venue}.\n{url}",
            'timing' => 'calendar',
            'offset' => 0,
            'local_time' => '12:00',
            'default_key' => 'reminder_today',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('message_scenarios')->where('default_key', 'reminder_today')->delete();
        DB::table('message_scenarios')->where('default_key', 'reminder')->update(['local_time' => '12:00']);
        Schema::table('participants', fn (Blueprint $table) => $table->dropColumn(['marketing_declined_at', 'marketing_revoked_at']));
    }
};
