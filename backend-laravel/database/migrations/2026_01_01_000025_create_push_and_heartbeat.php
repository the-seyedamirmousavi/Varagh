<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Notifications from the panel and the app's daily check-in.
 *  - analytics_installs.last_ping_at: the newest daily check-in of the app (from 1.3 on). The app checks in by itself in
 *    the background, opened or not, so an installation whose check-ins stop has most likely been removed.
 *  - push_messages: what the panel sent and to whom; push_deliveries: one row per phone it is meant for, with when the
 *    phone picked it up and when the reader tapped it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('analytics_installs', 'last_ping_at')) {
            Schema::table('analytics_installs', function (Blueprint $t) {
                $t->dateTime('last_ping_at', 6)->nullable();
                $t->index('last_ping_at', 'ix_analytics_installs_last_ping');
            });
        }

        Schema::create('push_messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title', 80);
            $t->string('body', 400);
            $t->uuid('book_id')->nullable(); // tapping opens this store book; null opens the app
            $t->string('audience', 32); // ALL, ACTIVE_7D, INACTIVE_7D, SIGNED_IN, GOLD, INSTALL, USER
            $t->string('audience_detail', 120)->nullable(); // the install or user for INSTALL / USER
            $t->integer('recipients')->default(0);
            $t->uuid('created_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('expires_at', 6);
            $t->index('created_at', 'ix_push_messages_created');
        });

        Schema::create('push_deliveries', function (Blueprint $t) {
            $t->id();
            $t->uuid('message_id');
            $t->uuid('install_id');
            $t->dateTime('delivered_at', 6)->nullable();
            $t->dateTime('opened_at', 6)->nullable();
            $t->unique(['message_id', 'install_id'], 'ux_push_delivery');
            $t->index(['install_id', 'delivered_at'], 'ix_push_deliveries_install');
            $t->foreign('message_id')->references('id')->on('push_messages')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_messages');
        if (Schema::hasColumn('analytics_installs', 'last_ping_at')) {
            Schema::table('analytics_installs', function (Blueprint $t) {
                $t->dropIndex('ix_analytics_installs_last_ping');
                $t->dropColumn('last_ping_at');
            });
        }
    }
};
