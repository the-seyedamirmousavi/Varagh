<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What readers do, what Varagh earns, and who brought whom.
 *
 *  - listening_minutes: every reader's listening and reading, per day and title (the "views" of gold content).
 *  - journal_entries / journal_lines: double-entry accounts in rials (dollar payments converted at the day's rate,
 *    the original amount kept beside). Money from gold memberships waits in DEFERRED_PREMIUM and is earned month by
 *    month; closing a month moves each paying member's share to Varagh and to the creators they listened to.
 *  - settlements / settlement_shares: each closed month, and how every member's money was split.
 *  - referral_codes / referrals / referral_rewards: invitations; every 10 friends who start reading or listening give
 *    the inviter three months of gold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listening_minutes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('day', 10);   // Y-m-d, Tehran
            $t->string('month', 7);  // Y-m
            $t->string('reader', 40); // u:<user id> or i:<installation id>
            $t->uuid('user_id')->nullable()->index();
            $t->uuid('install_id')->nullable()->index();
            $t->string('kind', 8);         // LISTEN, READ
            $t->string('target_type', 8);  // VOICE (a reader's recording), BOOK (the store)
            $t->uuid('target_id');
            $t->uuid('creator_id')->nullable()->index(); // a recording's creator
            $t->boolean('gold')->default(false);  // the reader was a gold member
            $t->boolean('paid')->default(false);  // counts in the gold members' split (gold work or store audiobook, gold listener)
            $t->bigInteger('ms')->default(0);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['day', 'reader', 'kind', 'target_type', 'target_id', 'gold'], 'ux_minutes_day');
            $t->index(['month', 'paid']);
            $t->index(['target_type', 'target_id']);
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->dateTime('occurred_at', 6)->index();
            $t->string('month', 7)->index();
            $t->string('kind', 20); // PREMIUM_SALE, BOOK_SALE, BOOK_REFUND, MONTH_CLOSE, PAYOUT, ADJUSTMENT
            $t->string('memo', 300);
            $t->string('ref_type', 30)->nullable();
            $t->string('ref_id', 80)->nullable();
            $t->string('currency', 3)->default('IRR'); // what was paid
            $t->bigInteger('original_amount')->nullable(); // in that currency's minor unit (rials, cents)
            $t->bigInteger('irr_per_usd')->nullable();      // the rate used for a dollar amount
            $t->uuid('created_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['kind', 'ref_type', 'ref_id'], 'ux_journal_once');
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('entry_id')->index();
            $t->string('account', 24); // CASH_IRR, CASH_USD, DEFERRED_PREMIUM, REVENUE_PREMIUM, REVENUE_BOOKS, CREATOR_PAYABLE
            $t->uuid('party_id')->nullable(); // the creator, on CREATOR_PAYABLE
            $t->bigInteger('debit')->default(0);  // rials
            $t->bigInteger('credit')->default(0); // rials
            $t->foreign('entry_id')->references('id')->on('journal_entries')->cascadeOnDelete();
            $t->index(['account', 'party_id']);
        });

        Schema::create('settlements', function (Blueprint $t) {
            $t->string('month', 7)->primary();
            $t->integer('members');          // paying gold members with a share of this month
            $t->bigInteger('recognized');    // their money earned this month (rials)
            $t->bigInteger('creators_total');
            $t->bigInteger('varagh_total');
            $t->bigInteger('paid_minutes');
            $t->uuid('entry_id')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->dateTime('closed_at', 6);
        });

        Schema::create('settlement_shares', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('month', 7)->index();
            $t->uuid('subscription_id');
            $t->uuid('creator_id')->nullable(); // null: Varagh
            $t->uuid('work_id')->nullable();    // the recording the minutes were on
            $t->bigInteger('minutes_ms');
            $t->bigInteger('amount'); // rials
            $t->index(['creator_id', 'month']);
        });

        Schema::create('referral_codes', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->string('code', 12)->unique();
            $t->dateTime('created_at', 6);
        });

        Schema::create('referrals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('inviter_id')->index();
            $t->uuid('invitee_id')->unique(); // an account is invited once
            $t->uuid('install_id')->nullable()->index();
            $t->string('status', 10); // PENDING, QUALIFIED, REJECTED
            $t->string('reject_reason', 20)->nullable();
            $t->dateTime('qualified_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });

        Schema::create('referral_rewards', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('inviter_id');
            $t->integer('batch'); // the 1st, 2nd ... ten qualified friends
            $t->uuid('subscription_id');
            $t->dateTime('created_at', 6);
            $t->unique(['inviter_id', 'batch'], 'ux_referral_reward');
        });
    }

    public function down(): void
    {
        foreach (['referral_rewards', 'referrals', 'referral_codes', 'settlement_shares', 'settlements', 'journal_lines', 'journal_entries', 'listening_minutes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
