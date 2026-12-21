<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Addresses the shield turned away (App\Services\Security\ShieldService), for the panel; the ban itself lives in the cache. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shield_bans', function (Blueprint $t) {
            $t->string('ip', 64)->primary();
            $t->dateTime('until', 6)->index();
            $t->integer('hits')->default(0);
            $t->string('reason', 16); // AUTO or MANUAL
            $t->uuid('banned_by')->nullable();
            $t->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shield_bans');
    }
};
