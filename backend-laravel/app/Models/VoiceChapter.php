<?php

namespace App\Models;

/** One recorded chapter of a VoiceWork. */
class VoiceChapter extends BaseModel
{
    protected $casts = ['position' => 'integer', 'size_bytes' => 'integer', 'duration_ms' => 'integer'];
}
