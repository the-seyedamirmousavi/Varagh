<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Discounts with conditions (which books, who, how many people, when), the record of who used them, and the
 * personal access tokens the developer uses to reach the MCP server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 200);
            $t->string('occasion', 120)->nullable();        // "شب یلدا", "نوروز" ...
            $t->text('description')->nullable();
            $t->integer('percent');                          // 1..100; 100 = free
            $t->string('scope', 12);                         // ALL | CATEGORIES | BOOKS
            $t->json('category_slugs')->nullable();
            $t->json('book_ids')->nullable();
            $t->string('audience', 16);                      // EVERYONE | FIRST_INSTALLS
            $t->integer('first_installs')->nullable();       // the first N installations from starts_at
            $t->integer('install_window_days')->nullable();  // ... for N days after each one's install
            $t->integer('max_redemptions')->nullable();      // the first N people who use it
            $t->dateTime('starts_at', 6);
            $t->dateTime('ends_at', 6)->nullable();
            $t->boolean('active')->default(true);
            $t->string('created_via', 8);                    // PANEL | MCP | API
            $t->uuid('created_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->index(['active', 'starts_at'], 'ix_discounts_active');
        });

        Schema::create('discount_redemptions', function (Blueprint $t) {
            $t->id();
            $t->uuid('discount_id');
            $t->string('subject', 80);                       // "install:<uuid>" or "user:<uuid>": one person
            $t->uuid('install_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->uuid('book_id');
            $t->uuid('order_id')->nullable();
            $t->bigInteger('amount_before');
            $t->bigInteger('amount_after');
            $t->dateTime('created_at', 6);
            $t->foreign('discount_id')->references('id')->on('discounts')->cascadeOnDelete();
            $t->unique(['discount_id', 'subject', 'book_id'], 'ux_redemption');
            $t->index(['discount_id', 'subject'], 'ix_redemption_subject');
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->uuid('discount_id')->nullable();
            $t->bigInteger('original_amount')->nullable();
        });

        Schema::create('developer_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('name', 100);
            $t->string('token_hash', 64)->unique('ux_developer_token');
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
        Schema::dropIfExists('developer_tokens');
        Schema::table('orders', function (Blueprint $t) {
            $t->dropColumn(['discount_id', 'original_amount']);
        });
        Schema::dropIfExists('discount_redemptions');
        Schema::dropIfExists('discounts');
    }
};
