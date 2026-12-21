<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('coreading_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignUuid('group_id')->constrained('coreading_groups')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_id');
            $table->unsignedBigInteger('reply_to')->nullable();
            $table->text('body');
            $table->boolean('spoiler')->default(false);
            $table->timestamp('created_at');
            $table->unique(['group_id', 'user_id', 'client_id'], 'coreading_message_retry');
            $table->index(['group_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coreading_messages');
    }
};
