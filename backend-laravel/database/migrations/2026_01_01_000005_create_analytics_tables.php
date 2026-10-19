<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Usage analytics: one row per installed app (anonymous random id made on the phone) and one row per
 * thing the reader did. Deliberately no foreign key to users: an install exists before anybody signs in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_installs', function (Blueprint $t) {
            $t->uuid('install_id')->primary();
            $t->dateTime('first_seen_at', 6);
            $t->dateTime('last_seen_at', 6);
            $t->integer('open_count')->default(0);
            $t->string('platform', 16)->nullable();
            $t->string('os_version', 32)->nullable();
            $t->string('app_version', 32)->nullable();
            $t->string('device_model', 64)->nullable();
            $t->string('locale', 16)->nullable();
            $t->uuid('user_id')->nullable();
            $t->index('last_seen_at', 'ix_analytics_installs_last_seen');
            $t->index('first_seen_at', 'ix_analytics_installs_first_seen');
        });

        Schema::create('analytics_events', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id');
            $t->uuid('install_id');
            $t->uuid('session_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->string('name', 48);
            $t->string('screen', 48)->nullable();
            $t->jsonb('props')->nullable();
            // which launch of the app this happened in: 1 is the very first time the app was opened
            $t->integer('open_index')->nullable();
            $t->dateTime('client_time', 6);
            $t->dateTime('received_at', 6);
            $t->unique(['install_id', 'event_id'], 'ux_analytics_event');
            $t->index(['name', 'received_at'], 'ix_analytics_events_name_time');
            $t->index(['install_id', 'client_time'], 'ix_analytics_events_install_time');
            $t->index('received_at', 'ix_analytics_events_received');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_events');
        Schema::dropIfExists('analytics_installs');
    }
};
