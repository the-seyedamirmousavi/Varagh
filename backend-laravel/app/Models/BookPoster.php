<?php

namespace App\Models;

/** A banner poster of a book in one language (see App\Support\Posters). */
class BookPoster extends BaseModel
{
    protected $casts = ['size_bytes' => 'integer', 'version' => 'integer'];
}
