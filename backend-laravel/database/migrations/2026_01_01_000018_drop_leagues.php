<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** «لیگ ورق» is gone: its points, groups and weeks are dropped. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['league_weeks', 'league_members', 'league_profiles', 'xp_events'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        // not restored: the league does not come back with a rollback
    }
};
