<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('public_highlight_likes', function (Blueprint $table) {
            $table->uuid('highlight_id');
            $table->uuid('user_id');
            $table->primary(['highlight_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_highlight_likes');
    }
};
