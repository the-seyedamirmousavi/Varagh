<?php

namespace App\Models;

/** A VaraghStudio token (see App\Services\Developer\StudioTokenService): only the hash is kept. */
class StudioToken extends BaseModel
{
    protected $table = 'studio_tokens';

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime', 'expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
}
