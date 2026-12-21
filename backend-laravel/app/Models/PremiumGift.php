<?php

namespace App\Models;

/** A welcome-gift campaign: the first [max_installs] installations seen from [starts_at] get [days] of gold. */
class PremiumGift extends BaseModel
{
    protected $casts = [
        'days' => 'integer', 'max_installs' => 'integer', 'granted' => 'integer', 'active' => 'boolean',
        'starts_at' => 'datetime', 'ends_at' => 'datetime',
    ];
}
