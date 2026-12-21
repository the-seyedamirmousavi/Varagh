<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['book_assets', 'book_editions', 'book_posters'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('storage_key', 180)->change());
        }
        Schema::table('book_editions', fn (Blueprint $table) => $table->string('cover_storage_key', 180)->nullable()->change());
    }

    public function down(): void
    {
        // Keep the wider columns because media may already reference the new paths.
    }
};
