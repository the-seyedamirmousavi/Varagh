<?php

namespace App\Models;

class LibraryEntry extends BaseModel
{
    protected $casts = [
        'rating' => 'integer', 'progress_percent' => 'float', 'current_page' => 'integer',
        'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];
}
