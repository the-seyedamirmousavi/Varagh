<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('versions')->insert([
            'number' => 0,
            'name' => 'ویرایش صفر',
            'description' => 'رکورد خام منبع، بدون آماده‌سازی یا استاندارد ورق. در اپلیکیشن نمایش داده نمی‌شود.',
        ]);

        Schema::create('gutenberg_catalog', function (Blueprint $table) {
            $table->unsignedBigInteger('gutenberg_id')->primary();
            $table->text('title');
            $table->text('authors');
            $table->string('normalized_key', 520)->index();
            $table->json('metadata');
            $table->unsignedSmallInteger('edition_number')->default(0);
            $table->foreign('edition_number')->references('number')->on('versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gutenberg_catalog');
        DB::table('versions')->where('number', 0)->delete();
    }
};