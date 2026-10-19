<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use App\Support\Sql;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Orders, payment transactions and purchase entitlements. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->string('status', 20);
            $t->bigInteger('amount');
            $t->string('currency', 3);
            $t->string('idempotency_key', 80)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->dateTime('paid_at', 6)->nullable();
            $t->dateTime('expires_at', 6);
            $t->bigInteger('version')->default(0);
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->restrictOnDelete();
            $t->index(['user_id', 'created_at'], 'ix_orders_user');
            $t->index('book_id', 'ix_orders_book');
        });
        Sql::mysql()
            ? DB::statement('create unique index ux_orders_user_idempotency on orders (user_id, idempotency_key)')
            : DB::statement('create unique index ux_orders_user_idempotency on orders (user_id, idempotency_key) where idempotency_key is not null');
        // A reader has at most one open order per book; repeated "buy" taps reuse it.
        Sql::uniqueWhere('orders', 'ux_orders_one_open', ['user_id', 'book_id'], "status = 'PENDING'");

        Schema::create('payment_transactions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('order_id');
            $t->string('provider', 30);
            $t->string('status', 20);
            $t->string('provider_reference', 120);
            $t->string('provider_payment_id', 120)->nullable();
            $t->bigInteger('amount');
            $t->string('currency', 3);
            $t->string('failure_reason', 200)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->dateTime('verified_at', 6)->nullable();
            $t->bigInteger('version')->default(0);
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            // The gateway reference identifies exactly one transaction.
            $t->unique(['provider', 'provider_reference'], 'ux_payment_provider_reference');
            $t->index('order_id', 'ix_payment_order');
        });
        // One gateway payment can fund only one order.
        Sql::mysql()
            ? DB::statement('create unique index ux_payment_provider_payment_id on payment_transactions (provider, provider_payment_id)')
            : DB::statement('create unique index ux_payment_provider_payment_id on payment_transactions (provider, provider_payment_id) where provider_payment_id is not null');

        Schema::create('entitlements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->uuid('order_id')->nullable();
            $t->string('source', 20);
            $t->string('status', 10);
            $t->dateTime('granted_at', 6);
            $t->dateTime('revoked_at', 6)->nullable();
            $t->string('revoke_reason', 200)->nullable();
            $t->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->restrictOnDelete();
            $t->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $t->unique(['user_id', 'book_id'], 'ux_entitlements_user_book');
            $t->index(['user_id', 'status'], 'ix_entitlements_user');
        });
    }

    public function down(): void
    {
        foreach (['entitlements', 'payment_transactions', 'orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
