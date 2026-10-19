<?php

namespace App\Models;

class BookAsset extends BaseModel
{
    public const UPDATED_AT = null;

    protected $casts = ['active' => 'boolean', 'size_bytes' => 'integer', 'version' => 'integer'];
}
