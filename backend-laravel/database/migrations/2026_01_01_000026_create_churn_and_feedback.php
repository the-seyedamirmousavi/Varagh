<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Why readers leave, and what they say.
 *  - install_churn: one row per installation that went away (removed, or an old version not seen for a week), written
 *    when it is noticed: its last session (screens and actions), the errors it met (app and server) and the probable
 *    cause. Kept here because the request log itself is only kept for a couple of weeks.
 *  - feedback: what readers sent from the in-app survey or from Settings: a rating, a category and their words.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('install_churn', function (Blueprint $t) {
            $t->uuid('install_id')->primary();
            $t->string('kind', 12); // REMOVED (stopped checking in) or LEFT (an old version, not seen for a week)
            $t->dateTime('last_alive_at', 6); // its last sign of life: the day it is counted on
            $t->dateTime('detected_at', 6);
            $t->dateTime('returned_at', 6)->nullable(); // it showed up again: no longer counted
            $t->integer('open_count')->default(0);
            $t->integer('days_used')->default(0); // from the first open to the last sign of life
            $t->string('cause', 24);
            $t->string('cause_detail', 200)->nullable();
            $t->string('last_screen', 48)->nullable();
            $t->string('app_version', 32)->nullable();
            $t->string('device_model', 64)->nullable();
            $t->uuid('user_id')->nullable();
            $t->text('journey')->nullable(); // JSON: the last session, step by step
            $t->text('errors')->nullable(); // JSON: app and server errors of the last session
            $t->index('last_alive_at', 'ix_install_churn_alive');
            $t->index('cause', 'ix_install_churn_cause');
        });

        Schema::create('feedback', function (Blueprint $t) {
            $t->id();
            $t->uuid('install_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->unsignedTinyInteger('rating')->nullable(); // 1..5
            $t->string('category', 16)->nullable(); // SUGGESTION, CRITICISM, BUG, PRAISE, OTHER
            $t->text('message')->nullable();
            $t->string('trigger', 16)->default('settings'); // periodic (the survey dialog) or settings
            $t->string('app_version', 32)->nullable();
            $t->string('device_model', 64)->nullable();
            $t->string('screen', 48)->nullable();
            $t->boolean('read')->default(false);
            $t->dateTime('created_at', 6);
            $t->index('created_at', 'ix_feedback_created');
            $t->index('install_id', 'ix_feedback_install');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback');
        Schema::dropIfExists('install_churn');
    }
};
