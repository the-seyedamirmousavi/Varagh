<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class AudioTrack extends BaseModel
{
    public const UPDATED_AT = null;

    protected $casts = ['position' => 'integer', 'size_bytes' => 'integer', 'duration_ms' => 'integer'];

    public function chapters(): HasMany
    {
        return $this->hasMany(AudioChapter::class, 'track_id')->orderBy('position');
    }
}
