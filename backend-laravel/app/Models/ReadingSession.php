<?php

namespace App\Models;

class ReadingSession extends BaseModel
{
    public $timestamps = false;

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime', 'pages_read' => 'integer'];
}
