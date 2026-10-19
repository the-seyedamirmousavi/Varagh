<?php

namespace App\Services\Storage;

use RuntimeException;

/** Thrown by StorageService::stage when the stream is larger than allowed. */
class TooLargeException extends RuntimeException
{
    public function __construct(public readonly int $maxBytes)
    {
        parent::__construct("Upload exceeds {$maxBytes} bytes");
    }
}
