<?php

namespace App\Models;

class AudioChapter extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['position' => 'integer', 'start_ms' => 'integer'];
}
