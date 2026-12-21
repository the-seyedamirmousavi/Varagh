<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Books are no longer sold: each one is free for everyone (FREE) or for gold members only (GOLD). A book that had a
 * price becomes a gold one. The price columns stay for the history of old orders but nothing reads them any more.
 * A block remembers what it covered (entitlements.blocked_from), so lifting it brings back exactly that: a gift
 * taken back stays taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->string('access', 6)->default('FREE'); // FREE, GOLD
        });
        DB::table('books')->where('price_amount', '>', 0)->update(['access' => 'GOLD']);
        Schema::table('entitlements', function (Blueprint $t) {
            $t->string('blocked_from', 10)->nullable(); // the status a block replaced: ACTIVE or REVOKED
        });
    }

    public function down(): void
    {
        foreach (['books' => 'access', 'entitlements' => 'blocked_from'] as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
