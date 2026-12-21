<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('creator_payout_receipts', function (Blueprint $table) {
            $table->foreignUuid('entry_id')->primary()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('reference', 120);
            $table->string('storage_key');
            $table->string('content_type', 80);
            $table->unique(['user_id', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_payout_receipts');
    }
};
