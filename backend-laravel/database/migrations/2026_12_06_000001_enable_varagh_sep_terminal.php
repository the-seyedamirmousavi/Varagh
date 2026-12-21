<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        DB::table('app_settings')->updateOrInsert(['key' => 'sep'], [
            'value' => json_encode(['enabled' => true, 'terminal' => 15989992, 'expiry' => 20], JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Later changes to the merchant settings are managed in the admin panel.
    }
};
