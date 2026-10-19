<?php

namespace App\Support;

use RuntimeException;

/** A failure with a stable machine-readable code and a message that is safe to show to the client. */
class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(string $code, string $message): self
    {
        return new self(404, $code, $message);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self(409, $code, $message);
    }

    /** 422: well-formed request, but the values are not acceptable. */
    public static function invalid(string $code, string $message): self
    {
        return new self(422, $code, $message);
    }

    public static function badRequest(string $code, string $message): self
    {
        return new self(400, $code, $message);
    }

    public static function forbidden(string $code, string $message): self
    {
        return new self(403, $code, $message);
    }

    public static function unauthorized(string $code, string $message): self
    {
        return new self(401, $code, $message);
    }

    public static function tooMany(string $code, string $message): self
    {
        return new self(429, $code, $message);
    }
}
