<?php

namespace App\Models;

class FeedEvent extends BaseModel
{
    public const UPDATED_AT = null;

    protected $casts = ['progress_percent' => 'float', 'created_at' => 'datetime'];
}
