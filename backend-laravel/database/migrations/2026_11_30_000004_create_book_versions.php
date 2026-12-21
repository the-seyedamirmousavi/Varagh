<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versions', function (Blueprint $table) {
            $table->unsignedSmallInteger('number')->primary();
            $table->string('name', 80);
            $table->text('description');
        });

        DB::table('versions')->insert([
            ['number' => 1, 'name' => 'ویرایش اول', 'description' => 'ساده‌ترین حالت کتاب، بدون استاندارد و ساختار ثابت. کتاب ممکن است شکل‌ها و فونت‌های مختلف داشته باشد.'],
            ['number' => 2, 'name' => 'ویرایش دوم', 'description' => 'کتاب ساختار مشخص دارد و فونت، اندازهٔ متن، ظاهر جلد و شناسنامهٔ کتاب استاندارد شده‌اند.'],
        ]);

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE books ADD COLUMN edition_number INTEGER NOT NULL DEFAULT 1');
        } else {
            Schema::table('books', function (Blueprint $table) {
                $table->unsignedSmallInteger('edition_number')->default(1);
                $table->foreign('edition_number')->references('number')->on('versions')->restrictOnDelete();
            });
        }

        DB::table('books')->update(['edition_number' => 1]);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('books', fn (Blueprint $table) => $table->dropForeign(['edition_number']));
        }
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn('edition_number'));
        Schema::dropIfExists('versions');
    }
};
