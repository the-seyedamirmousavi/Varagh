<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sep_payment_receipts', function (Blueprint $table) {
            $table->string('reference_hash', 64)->primary();
            $table->uuid('order_id')->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sep_payment_receipts');
    }
};
