<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tokens for VaraghStudio (the desktop program that publishes books): made in the admin panel, shown once, stored as
 * a SHA-256 hash. They open only /v1/studio, never the MCP server or the rest of the API (those use developer_tokens).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id'); // the administrator who made it; studio actions are recorded under this account
            $t->string('name', 100);
            $t->string('token_hash', 64)->unique('ux_studio_token');
            $t->string('prefix', 12);
            $t->dateTime('created_at', 6);
            $t->dateTime('expires_at', 6)->nullable();
            $t->dateTime('last_used_at', 6)->nullable();
            $t->dateTime('revoked_at', 6)->nullable();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_tokens');
    }
};
