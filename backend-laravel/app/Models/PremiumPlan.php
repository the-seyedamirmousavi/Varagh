<?php

namespace App\Models;

/** What a reader can buy: a gold membership for [days] (null: for ever), in rials by card and optionally in dollars by crypto. */
class PremiumPlan extends BaseModel
{
    protected $casts = ['days' => 'integer', 'price_amount' => 'integer', 'price_usd_cents' => 'integer', 'active' => 'boolean', 'sort' => 'integer'];
}
