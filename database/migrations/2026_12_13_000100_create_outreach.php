<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->uuid('draft_key')->unique();
            $t->unsignedBigInteger('author');
            $t->string('title');
            $t->string('audience');
            $t->string('channel');
            $t->string('status')->index();
            $t->unsignedInteger('revision');
            $t->longText('form');
            $t->longText('summary')->nullable();
            $t->text('reason')->nullable();
            $t->dateTime('starts_at')->nullable()->index();
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('outreach_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->string('event_key')->unique();
            $t->string('series');
            $t->string('person');
            $t->unsignedBigInteger('participant_id');
            $t->unsignedBigInteger('team_id')->nullable();
            $t->string('address');
            $t->string('channel');
            $t->text('label');
            $t->unsignedInteger('position');
            $t->longText('payload');
            $t->string('status');
            $t->string('reason')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('due')->nullable();
            $t->timestamps();
            $t->index(['campaign_id', 'status', 'due']);
            $t->index(['campaign_id', 'series', 'position']);
        });
        Schema::create('outreach_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->unsignedBigInteger('item_id')->nullable()->index();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('event');
            $t->string('detail')->nullable();
            $t->dateTime('created_at');
        });
        Schema::create('outreach_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('outreach_items')->cascadeOnDelete();
            $t->string('token', 64)->unique();
            $t->string('slot');
            $t->text('url');
            $t->unsignedBigInteger('hits')->default(0);
        });
        Schema::table('client_messages', fn (Blueprint $t) => $t->unsignedBigInteger('outreach_item_id')->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('client_messages', function (Blueprint $t) {
            $t->dropUnique(['outreach_item_id']);
            $t->dropColumn('outreach_item_id');
        });
        foreach (['outreach_links', 'outreach_events', 'outreach_items', 'campaigns'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
