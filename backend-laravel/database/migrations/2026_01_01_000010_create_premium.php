<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The gold membership ("اشتراک طلایی"): while it runs, every book of the store is free for that reader and the
 * profile shows they are a member. A reader is an installation of the app (no accounts in this version) or an
 * account. It comes from buying a plan (bank card or crypto), from an admin, or as a welcome gift to the first installs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('premium_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->integer('days')->nullable(); // null: for ever
            $t->bigInteger('price_amount');
            $t->string('price_currency', 3)->default('IRR');
            $t->bigInteger('price_usd_cents')->nullable(); // paying in crypto; null: card only
            $t->boolean('active')->default(true);
            $t->integer('sort')->default(0);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });

        // welcome gifts: "the first 100 installs get 6 months" (see PremiumGiftService)
        Schema::create('premium_gifts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->integer('days');
            $t->integer('max_installs');
            $t->integer('granted')->default(0);
            $t->dateTime('starts_at', 6);
            $t->dateTime('ends_at', 6)->nullable();
            $t->boolean('active')->default(true);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });

        Schema::create('premium_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('install_id')->nullable()->index();
            $t->uuid('user_id')->nullable()->index();
            $t->uuid('plan_id');
            $t->string('plan_name', 80);
            $t->integer('days')->nullable();
            $t->bigInteger('amount');
            $t->string('currency', 3);
            $t->string('status', 12); // PENDING, PAID, CANCELLED, FAILED
            $t->string('provider', 20)->nullable();
            $t->string('provider_reference', 120)->nullable()->unique();
            $t->string('payment_id', 120)->nullable();
            $t->dateTime('paid_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });

        Schema::create('premium_subscriptions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('install_id')->nullable()->index();
            $t->uuid('user_id')->nullable()->index();
            $t->string('source', 12); // ADMIN, PURCHASE, GIFT
            $t->uuid('order_id')->nullable()->unique();
            $t->uuid('gift_id')->nullable();
            $t->dateTime('starts_at', 6);
            $t->dateTime('ends_at', 6)->nullable(); // null: for ever
            $t->dateTime('revoked_at', 6)->nullable();
            $t->string('note', 200)->nullable();
            $t->uuid('created_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['gift_id', 'install_id'], 'ux_premium_gift_install'); // one gift per installation
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('premium_subscriptions');
        Schema::dropIfExists('premium_orders');
        Schema::dropIfExists('premium_gifts');
        Schema::dropIfExists('premium_plans');
    }
};
