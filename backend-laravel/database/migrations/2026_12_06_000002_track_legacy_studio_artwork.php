<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_book_work', function (Blueprint $table) {
            $table->timestamp('legacy_artwork_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) => $table->dropColumn('legacy_artwork_completed_at'));
    }
};
