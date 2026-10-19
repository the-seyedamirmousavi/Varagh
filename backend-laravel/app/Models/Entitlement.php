<?php

namespace App\Models;

class Entitlement extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['granted_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }
}
