<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_editions', function (Blueprint $table) {
            $table->string('storage_key', 180)->nullable()->change();
            $table->string('content_type', 80)->nullable()->change();
            $table->bigInteger('size_bytes')->nullable()->change();
            $table->string('sha256', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('book_editions')->whereNull('storage_key')->exists()) {
            throw new RuntimeException('Localized cover-only editions exist.');
        }
        Schema::table('book_editions', function (Blueprint $table) {
            $table->string('storage_key', 180)->nullable(false)->change();
            $table->string('content_type', 80)->nullable(false)->change();
            $table->bigInteger('size_bytes')->nullable(false)->change();
            $table->string('sha256', 64)->nullable(false)->change();
        });
    }
};
