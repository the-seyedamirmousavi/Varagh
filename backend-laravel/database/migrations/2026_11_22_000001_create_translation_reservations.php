<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('translation_reservations', function (Blueprint $table) {
            $table->unsignedBigInteger('gutenberg_id')->primary();
            $table->uuid('queue_id');
            $table->text('title');
            $table->text('public_key');
            $table->string('model')->nullable();
            $table->text('system_info')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->text('signature')->nullable();
            $table->string('artifact_path')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_reservations');
    }
};
