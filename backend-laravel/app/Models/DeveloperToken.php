<?php

namespace App\Models;

class DeveloperToken extends BaseModel
{
    protected $table = 'developer_tokens';

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime', 'expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
}
