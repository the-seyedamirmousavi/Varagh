<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «مدل درآمد»: what the money rules of the panel need in the tables.
 *  - settlement_shares: a share from the common fund or from Varagh's support belongs to no one member.
 *  - voice_works.gold_status: PENDING while the admin reviews a creator's first gold recording (it plays for everyone
 *    meanwhile), APPROVED once accepted; null for recordings that never needed it.
 *  - referrals.welcome_subscription_id: the invited friend's welcome gold, given once.
 *  - referral_rewards.days: how much gold each reward gave (the lifetime limit adds them up).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlement_shares', function (Blueprint $t) {
            $t->uuid('subscription_id')->nullable()->change();
        });
        Schema::table('voice_works', function (Blueprint $t) {
            $t->string('gold_status', 10)->nullable();
        });
        Schema::table('referrals', function (Blueprint $t) {
            $t->uuid('welcome_subscription_id')->nullable();
        });
        Schema::table('referral_rewards', function (Blueprint $t) {
            $t->integer('days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('referral_rewards', fn (Blueprint $t) => $t->dropColumn('days'));
        Schema::table('referrals', fn (Blueprint $t) => $t->dropColumn('welcome_subscription_id'));
        Schema::table('voice_works', fn (Blueprint $t) => $t->dropColumn('gold_status'));
    }
};
