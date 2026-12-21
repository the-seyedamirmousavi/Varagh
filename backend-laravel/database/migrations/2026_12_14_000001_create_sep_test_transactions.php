<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sep_test_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('reservation_hash', 64)->unique();
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('amount_irr');
            $table->string('status', 16)->default('CREATED');
            $table->json('token_request')->nullable();
            $table->json('token_response')->nullable();
            $table->json('callback_request')->nullable();
            $table->json('verify_request')->nullable();
            $table->json('verify_response')->nullable();
            $table->timestamps(6);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sep_test_transactions');
    }
};
