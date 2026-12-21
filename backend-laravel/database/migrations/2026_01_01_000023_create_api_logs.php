<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per API request: what was asked, how it ended and why (never tokens, passwords or bodies). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_logs', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->index();
            $t->string('method', 8);
            $t->string('path', 255);
            $t->unsignedSmallInteger('status')->index();
            $t->unsignedInteger('duration_ms');
            $t->uuid('user_id')->nullable();
            $t->string('install_id', 36)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('client', 120)->nullable(); // the app and its version (User-Agent)
            $t->string('error_code', 64)->nullable();
            $t->string('error_message', 300)->nullable();
            $t->text('detail')->nullable(); // JSON: upload files and PHP limits, content type and length, query keys
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_logs');
    }
};
