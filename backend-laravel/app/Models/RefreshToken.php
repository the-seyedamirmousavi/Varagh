<?php

namespace App\Models;

class RefreshToken extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'used_at' => 'datetime', 'revoked_at' => 'datetime'];
}
