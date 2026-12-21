<?php

namespace App\Models;

/** How far a reader has listened to a VoiceWork (one row per reader and work). */
class VoiceListen extends BaseModel
{
    protected $casts = ['position_ms' => 'integer', 'listened_ms' => 'integer', 'completed' => 'boolean', 'updated_at' => 'datetime'];
}
