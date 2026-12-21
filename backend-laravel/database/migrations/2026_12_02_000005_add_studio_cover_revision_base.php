<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) =>
            $table->unsignedSmallInteger('completed_cover_base')->default(1));
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) => $table->dropColumn('completed_cover_base'));
    }
};
