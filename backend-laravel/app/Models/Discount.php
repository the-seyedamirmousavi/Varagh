<?php

namespace App\Models;

class Discount extends BaseModel
{
    protected $table = 'discounts';

    protected $casts = [
        'percent' => 'integer', 'category_slugs' => 'array', 'book_ids' => 'array', 'first_installs' => 'integer',
        'install_window_days' => 'integer', 'max_redemptions' => 'integer', 'active' => 'boolean',
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];
}
