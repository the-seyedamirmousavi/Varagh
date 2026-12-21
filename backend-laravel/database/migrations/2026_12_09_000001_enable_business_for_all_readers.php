<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('business_profiles')->update([
            'enabled' => true,
            'enabled_at' => DB::raw("coalesce(enabled_at, CURRENT_TIMESTAMP)"),
        ]);
    }

    public function down(): void
    {
        // Enabling creator tools is a one-way product change; do not disable readers on rollback.
    }
};
