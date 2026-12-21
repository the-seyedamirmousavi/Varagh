<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_editions', function (Blueprint $table): void {
            $table->string('author', 200)->nullable();
            $table->text('description')->nullable();
            $table->string('cover_storage_key', 120)->nullable();
            $table->string('cover_content_type', 80)->nullable();
            $table->string('cover_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('book_editions', fn (Blueprint $table) =>
            $table->dropColumn(['author', 'description', 'cover_storage_key', 'cover_content_type', 'cover_sha256']));
    }
};
