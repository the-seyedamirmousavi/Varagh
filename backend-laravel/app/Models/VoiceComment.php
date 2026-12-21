<?php

namespace App\Models;

/** A review (with stars, top level) or a reply on a VoiceWork. */
class VoiceComment extends BaseModel
{
    protected $casts = ['stars' => 'integer', 'hidden' => 'boolean', 'open_reports' => 'integer', 'created_at' => 'datetime'];
}
