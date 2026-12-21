<?php

namespace App\Models;

/** A reader reported a work or a comment (copyright, inappropriate, spam...). */
class ContentReport extends BaseModel
{
    protected $casts = ['created_at' => 'datetime', 'decided_at' => 'datetime'];
}
