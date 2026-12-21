<?php

namespace App\Models;

/** An audiobook a reader recorded in the app (see the voices migration). */
class VoiceWork extends BaseModel
{
    protected $casts = [
        'cover_version' => 'integer', 'chapter_count' => 'integer', 'duration_ms' => 'integer',
        'listeners' => 'integer', 'completions' => 'integer', 'listened_ms' => 'integer',
        'rating_count' => 'integer', 'rating_sum' => 'integer', 'comment_count' => 'integer', 'open_reports' => 'integer',
        'published_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];

    public function isPublished(): bool
    {
        return $this->status === 'PUBLISHED';
    }

    /** For everyone; otherwise for gold members only (a creator's first gold recording plays for everyone until the admin accepts it). */
    public function isFree(): bool
    {
        return $this->access !== 'GOLD' || $this->gold_status === 'PENDING';
    }

    /** The average of its reviews' stars, or null without any. */
    public function rating(): ?float
    {
        return $this->rating_count > 0 ? round($this->rating_sum / $this->rating_count, 2) : null;
    }
}
