<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A category of recorded audiobooks (seeded by the voices migration). */
class VoiceCategory extends Model
{
    protected $primaryKey = 'slug';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
