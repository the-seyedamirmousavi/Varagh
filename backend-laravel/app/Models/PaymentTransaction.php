<?php

namespace App\Models;

class PaymentTransaction extends BaseModel
{
    protected $casts = [
        'amount' => 'integer', 'verified_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];
}
