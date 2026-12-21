<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The gold plans: one month 300,000 toman, three months 600,000 toman, one year 1,000,000 toman (stored in rials).
 * A plan of the same length is updated in place; any other active plan is switched off (kept for its history).
 */
return new class extends Migration
{
    private const PLANS = [
        ['name' => 'یک‌ماهه', 'days' => 30, 'price' => 3_000_000, 'sort' => 1],
        ['name' => 'سه‌ماهه', 'days' => 90, 'price' => 6_000_000, 'sort' => 2],
        ['name' => 'یک‌ساله', 'days' => 365, 'price' => 10_000_000, 'sort' => 3],
    ];

    public function up(): void
    {
        $now = Carbon::now()->format('Y-m-d H:i:s.u');
        $keep = [];
        foreach (self::PLANS as $p) {
            $id = DB::table('premium_plans')->where('days', $p['days'])->orderByDesc('active')->value('id');
            $row = ['name' => $p['name'], 'price_amount' => $p['price'], 'price_currency' => 'IRR', 'active' => true, 'sort' => $p['sort'], 'updated_at' => $now];
            if ($id === null) {
                $id = (string) Str::uuid();
                DB::table('premium_plans')->insert($row + ['id' => $id, 'days' => $p['days'], 'price_usd_cents' => null, 'created_at' => $now]);
            } else {
                DB::table('premium_plans')->where('id', $id)->update($row);
            }
            $keep[] = $id;
        }
        DB::table('premium_plans')->whereNotIn('id', $keep)->update(['active' => false, 'updated_at' => $now]);
    }

    public function down(): void
    {
    }
};
