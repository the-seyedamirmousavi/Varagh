<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('versions')->insertOrIgnore([
            'number' => 4,
            'name' => 'ویرایش ۴ ورق',
            'description' => 'ساخت و انتشار کتاب کامل با فرمان اختصاصی استودیو.',
        ]);
    }

    public function down(): void
    {
        // Keep the registered edition because books and saved commands can reference it.
    }
};
