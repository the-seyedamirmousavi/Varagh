<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('versions', fn (Blueprint $table) => $table->json('completed_stages')->nullable());
        $stages = [
            0 => [],
            1 => ['TRANSLATE'],
            2 => ['DOWNLOAD_GUTENBERG', 'TRANSLATE', 'BUILD_COLOPHON', 'BUILD_COVER',
                'QUALITY_CONTROL', 'BUILD_FINAL_BOOK', 'PUBLISH'],
        ];
        $names = [
            'DOWNLOAD_GUTENBERG' => 'دریافت متن از گوتنبرگ',
            'TRANSLATE' => 'ترجمه',
            'BUILD_COLOPHON' => 'ساخت شناسنامه',
            'BUILD_COVER' => 'ساخت جلد',
            'QUALITY_CONTROL' => 'کنترل کیفیت',
            'BUILD_FINAL_BOOK' => 'ساخت کتاب نهایی',
            'PUBLISH' => 'انتشار',
        ];
        foreach ($stages as $edition => $completed) {
            $operations = array_map(fn (string $code) => ['code' => $code, 'name' => $names[$code]], $completed);
            DB::table('versions')->where('number', $edition)->update([
                'completed_stages' => json_encode($operations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }
        DB::table('versions')->where('number', 1)->update([
            'description' => 'ترجمه انجام شده است. شناسنامه، جلد، کنترل کیفیت و ساخت نهایی هنوز طبق استاندارد ورق تکمیل نشده‌اند.',
        ]);
    }

    public function down(): void
    {
        Schema::table('versions', fn (Blueprint $table) => $table->dropColumn('completed_stages'));
    }
};