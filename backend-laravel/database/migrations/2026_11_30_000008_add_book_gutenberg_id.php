<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->unsignedBigInteger('gutenberg_id')->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->dropUnique(['gutenberg_id']));
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn('gutenberg_id'));
    }
};