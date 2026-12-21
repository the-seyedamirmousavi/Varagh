<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('studio_book_work', function (Blueprint $table) {
            $table->string('preparation_language', 16)->nullable();
            $table->string('preparation_stage', 32)->nullable();
        });
        Schema::create('book_preparation_requests', function (Blueprint $table) {
            $table->foreignUuid('entry_id')->constrained('library_entries')->cascadeOnDelete();
            $table->string('language', 16);
            $table->unsignedInteger('target_edition');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->index(['completed_at', 'notified_at']);
            $table->timestamps();
            $table->primary(['entry_id', 'language', 'target_edition']);
        });
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) => $table->dropColumn(['preparation_language', 'preparation_stage']));
        Schema::dropIfExists('book_preparation_requests');
    }
};
