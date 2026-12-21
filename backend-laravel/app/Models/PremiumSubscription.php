<?php

namespace App\Models;

use Carbon\Carbon;

/** One stretch of premium membership for an installation or an account. */
class PremiumSubscription extends BaseModel
{
    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime', 'created_at' => 'datetime'];

    public function isActive(?Carbon $at = null): bool
    {
        $at ??= Carbon::now();

        return $this->revoked_at === null && ! $this->starts_at->isAfter($at) && ($this->ends_at === null || $this->ends_at->isAfter($at));
    }
}
