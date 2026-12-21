<?php

namespace App\Models;

/** One more language of a book: its own PDF and, optionally, the title in that language. */
class BookEdition extends BaseModel
{
    protected $casts = ['size_bytes' => 'integer', 'page_count' => 'integer', 'version' => 'integer'];
}
