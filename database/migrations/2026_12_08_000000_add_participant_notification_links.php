<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->string('notification_link_hash', 64)->nullable()->unique();
            $table->timestamp('notification_link_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropUnique(['notification_link_hash']);
            $table->dropColumn(['notification_link_hash', 'notification_link_expires_at']);
        });
    }
};
