<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a reader is, for what they see: readers in Iran get Persian and toman, everyone else English and US
 * dollars. The country of an account comes from the identity provider when it says, else the phone, else the IP
 * (App\Support\Region). Books may carry their own dollar price; without one it is converted from rials.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('country', 2)->nullable();
            $t->string('country_source', 10)->nullable(); // ACCOUNT, DEVICE, IP
        });
        Schema::table('books', function (Blueprint $t) {
            $t->bigInteger('price_usd_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['country', 'country_source']);
        });
        Schema::table('books', function (Blueprint $t) {
            $t->dropColumn('price_usd_cents');
        });
    }
};
