<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_book_work', function (Blueprint $table) {
            $table->foreignUuid('book_id')->primary()->constrained('books')->cascadeOnDelete();
            $table->uuid('lease_id')->nullable();
            $table->uuid('token_id')->nullable();
            $table->unsignedInteger('target_edition')->default(0);
            $table->unsignedInteger('completed_edition')->default(0);
            $table->timestamp('lease_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_book_work');
    }
};
