<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly leagues («لیگ ورق»). Readers earn XP for listening, reading, recording and for what others give their
 * recordings; each week they compete in a group of about 30 at their tier (paper ... diamond). At the end of the week
 * the top of each group moves up, the bottom moves down. A daily streak adds a bonus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('xp_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('kind', 16);
            $t->integer('points');
            $t->string('ref', 120)->nullable();
            $t->string('week', 10);   // the Saturday the week starts on (Tehran), Y-m-d
            $t->string('day', 10);    // Y-m-d (Tehran)
            $t->dateTime('created_at', 6);
            $t->unique(['user_id', 'kind', 'ref'], 'ux_xp_once');
            $t->index(['user_id', 'day', 'kind']);
        });

        Schema::create('league_profiles', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->integer('tier')->default(1);
            $t->integer('best_tier')->default(1);
            $t->integer('streak_days')->default(0);
            $t->integer('best_streak')->default(0);
            $t->string('last_active_day', 10)->nullable();
            $t->bigInteger('total_xp')->default(0);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });

        Schema::create('league_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('week', 10);
            $t->uuid('user_id');
            $t->integer('tier');
            $t->integer('group_no');
            $t->integer('xp')->default(0);
            $t->integer('final_rank')->nullable();
            $t->string('outcome', 10)->nullable(); // PROMOTED, STAYED, DEMOTED
            $t->boolean('result_seen')->default(false);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['week', 'user_id'], 'ux_league_member');
            $t->index(['week', 'tier', 'group_no']);
        });

        Schema::create('league_weeks', function (Blueprint $t) {
            $t->string('week', 10)->primary();
            $t->dateTime('finalized_at', 6);
        });
    }

    public function down(): void
    {
        foreach (['league_weeks', 'league_members', 'league_profiles', 'xp_events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
