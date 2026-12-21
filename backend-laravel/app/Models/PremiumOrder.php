<?php

namespace App\Models;

/** A purchase of a premium plan; the price and length are copied from the plan when it is made. */
class PremiumOrder extends BaseModel
{
    protected $casts = ['amount' => 'integer', 'days' => 'integer', 'paid_at' => 'datetime', 'created_at' => 'datetime'];
}
