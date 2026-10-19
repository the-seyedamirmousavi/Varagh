<?php

use App\Services\Analytics\AnalyticsReading;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * How long each installation reads, per day: one row per device and calendar day (in the analytics time zone),
 * kept up to date as reading sessions arrive. Sessions already in the event log are folded in here once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_reading_days', function (Blueprint $t) {
            $t->id();
            $t->uuid('install_id');
            $t->string('day', 10); // YYYY-MM-DD
            $t->integer('seconds')->default(0);
            $t->integer('sessions')->default(0);
            $t->integer('pages')->default(0);
            $t->dateTime('updated_at', 6);
            $t->unique(['install_id', 'day'], 'ux_reading_day');
            $t->index('day', 'ix_reading_day');
        });

        // Backfill from the events recorded before this table existed.
        foreach (DB::table('analytics_events')->where('name', 'reading_session')->orderBy('id')->cursor() as $e) {
            $props = $e->props === null ? [] : (json_decode($e->props, true) ?: []);
            AnalyticsReading::record($e->install_id, \Carbon\Carbon::parse($e->client_time, 'UTC'), $props);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_reading_days');
    }
};
