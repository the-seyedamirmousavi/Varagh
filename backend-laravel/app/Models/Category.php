<?php

namespace App\Models;

class Category extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['sort_order' => 'integer'];
}
