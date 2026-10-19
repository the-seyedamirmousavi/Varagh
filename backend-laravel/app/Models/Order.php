<?php

namespace App\Models;

class Order extends BaseModel
{
    protected $table = 'orders';

    protected $casts = [
        'amount' => 'integer', 'paid_at' => 'datetime', 'expires_at' => 'datetime',
        'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];
}
