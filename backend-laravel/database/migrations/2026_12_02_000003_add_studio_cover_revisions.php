<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('studio_book_work', function (Blueprint $table): void {
            $table->unsignedSmallInteger('target_cover_revision')->default(0);
            $table->unsignedSmallInteger('completed_cover_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) =>
            $table->dropColumn(['target_cover_revision', 'completed_cover_revision']));
    }
};
