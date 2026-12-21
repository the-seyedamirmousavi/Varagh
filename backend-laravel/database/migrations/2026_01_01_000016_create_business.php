<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business mode: a reader who wants to publish recordings switches it on in the app's settings and gets a fuller,
 * public profile (what they do, links, a bank account for payouts). With it come payout requests and the one-time
 * links that sign a creator in to their web dashboard from the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_profiles', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->boolean('enabled')->default(false);
            $t->string('kind', 12)->default('NARRATOR'); // NARRATOR, PODCASTER, AUTHOR, PUBLISHER, TEACHER, OTHER
            $t->string('brand_name', 60)->default('');
            $t->string('headline', 100)->default('');
            $t->text('about')->nullable();
            $t->string('categories', 200)->default(''); // voice category slugs, comma separated
            $t->string('city', 60)->default('');
            $t->string('website', 200)->default('');
            $t->string('instagram', 60)->default('');
            $t->string('telegram', 60)->default('');
            $t->string('youtube', 120)->default('');
            $t->string('contact_email', 254)->default('');
            $t->text('iban_encrypted')->nullable(); // Crypt::encryptString of the IBAN (Sheba)
            $t->string('iban_last4', 4)->nullable();
            $t->string('payout_name', 80)->default(''); // the account holder
            $t->boolean('verified')->default(false);
            $t->dateTime('enabled_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('payout_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->bigInteger('amount'); // rials
            $t->string('iban_last4', 4)->nullable();
            $t->string('status', 10); // PENDING, PAID, REJECTED, CANCELLED
            $t->string('note', 200)->nullable(); // the transfer's reference, or why it was rejected
            $t->uuid('entry_id')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->index(['status', 'created_at']);
        });

        Schema::create('dashboard_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('token_hash', 64)->unique();
            $t->dateTime('expires_at', 6);
            $t->dateTime('used_at', 6)->nullable();
            $t->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_tokens');
        Schema::dropIfExists('payout_requests');
        Schema::dropIfExists('business_profiles');
    }
};
