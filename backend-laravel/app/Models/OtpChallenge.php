<?php

namespace App\Models;

class OtpChallenge extends BaseModel
{
    public const UPDATED_AT = null;

    protected $casts = [
        'created_at' => 'datetime', 'expires_at' => 'datetime', 'consumed_at' => 'datetime', 'attempts' => 'integer',
    ];
}
