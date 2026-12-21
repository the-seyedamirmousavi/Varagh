<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('books')->whereColumn('cover_version', '>', 'content_version')
            ->update(['content_version' => DB::raw('cover_version')]);

        Schema::table('books', fn (Blueprint $table) => $table->dropColumn('cover_version'));
    }

    public function down(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->integer('cover_version')->default(0));
        DB::table('books')->where('has_cover', true)
            ->update(['cover_version' => DB::raw('content_version')]);
    }
};
