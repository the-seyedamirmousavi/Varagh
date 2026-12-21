<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('versions')->where('number', 2)->exists()) {
            throw new RuntimeException('Edition 2 must exist before registering revision 2.1.');
        }
        DB::table('app_settings')->insertOrIgnore([
            'key' => 'studio_cover_edition:2.1',
            'value' => json_encode([
                'name' => 'بازبینی جلد ۲.۱',
                'description' => 'نوسازی جلد و پوستر کتاب‌های ویرایش دوم. فایل PDF و شمارهٔ ویرایش پایه حفظ می‌شود.',
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
        if (! DB::table('app_settings')->where('key', 'studio_cover_edition:2.1')->exists()) {
            throw new RuntimeException('Could not register revision 2.1.');
        }
    }

    public function down(): void
    {
        // A pre-existing or subsequently edited edition definition belongs to the administrator.
    }
};
