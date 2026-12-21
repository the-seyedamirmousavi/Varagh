<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('versions')->where('number', 3)->exists()) return;
        $stages = DB::table('versions')->where('number', 2)->value('completed_stages');
        if ($stages === null) {
            throw new RuntimeException('Edition 2 workflow must be registered before edition 3.');
        }

        $workflow = [];
        $hasCover = false;
        foreach (json_decode($stages, true, flags: JSON_THROW_ON_ERROR) as $stage) {
            if ($stage['code'] === 'BUILD_COVER') {
                $hasCover = true;
                $workflow[] = ['code' => 'BUILD_COVER_ART', 'name' => 'ساخت تصویر جلد'];
                $workflow[] = ['code' => 'APPLY_COVER_TEMPLATE', 'name' => 'اعمال قالب استاندارد جلد'];
            } else {
                $workflow[] = $stage;
            }
        }
        if (!$hasCover) {
            throw new RuntimeException('Edition 2 cover stage must be registered before edition 3.');
        }

        DB::table('versions')->insert([
            'number' => 3,
            'name' => 'استاندارد ذخیره‌سازی چندزبانهٔ ورق',
            'description' => 'فایل‌ها برای هر کتاب، ویرایش و زبان جدا ثبت می‌شوند. متن مبدأ، متن فارسی در صورت وجود، شناسنامه، تصویر خام جلد، جلد قالب‌بندی‌شده و کتاب نهایی با اندازه، قالب، هش و شناسهٔ منبع قابل ردیابی‌اند. مسیر فارسی گزارش کنترل کیفیت و پوستر را نیز ثبت می‌کند. نسخهٔ آمادهٔ سایر زبان‌ها با متن اصلی همان زبان ساخته و منتشر می‌شود.',
            'completed_stages' => json_encode($workflow, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function down(): void
    {
        if (DB::table('books')->where('edition_number', 3)->exists()
            || DB::table('studio_book_work')->where('target_edition', 3)->exists()
            || DB::table('studio_book_work')->where('completed_edition', 3)->exists()) {
            throw new RuntimeException('Edition 3 is in use.');
        }

        DB::table('versions')->where('number', 3)->delete();
    }
};

