<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_banner_preferences', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->json('weights');
            $table->timestamp('updated_at');
        });
        Schema::table('reading_sessions', function (Blueprint $table) {
            $table->index(['started_at', 'book_id'], 'ix_reading_sessions_banner_popularity');
        });
    }

    public function down(): void
    {
        Schema::table('reading_sessions', function (Blueprint $table) {
            $table->dropIndex('ix_reading_sessions_banner_popularity');
        });
        Schema::dropIfExists('user_banner_preferences');
    }
};
