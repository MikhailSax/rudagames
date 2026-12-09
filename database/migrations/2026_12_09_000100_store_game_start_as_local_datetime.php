<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite already stores both timestamp and datetime as timezone-free values.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        // MariaDB converts TIMESTAMP using this connection's time zone, preserving
        // the local wall time the application reads on the same connection.
        Schema::table('games', function (Blueprint $table): void {
            $table->dateTime('played_at', precision: 0)->change();
        });
    }

    public function down(): void
    {
        // Keep local times even after rollback, including dates out of TIMESTAMP range.
    }
};
