<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Choices the admin makes in the panel that the app follows (how readers sign in, which ways of paying are offered).
 * A missing row keeps the server's own configuration (.env).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $t) {
            $t->string('key', 60)->primary();
            $t->text('value');
            $t->dateTime('updated_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
