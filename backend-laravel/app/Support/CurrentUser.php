<?php

namespace App\Support;

/**
 * The only way controllers learn who is calling: the subject of the verified access token (set by the
 * jwt middleware). User ids are never taken from request bodies, paths or headers for authorization.
 */
final class CurrentUser
{
    public static function id(): ?string
    {
        $id = request()->attributes->get('auth_user_id');

        return is_string($id) ? $id : null;
    }

    public static function requireId(): string
    {
        return self::id() ?? throw ApiException::unauthorized('UNAUTHORIZED', 'Authentication required');
    }

    public static function isAdmin(): bool
    {
        return in_array('ADMIN', request()->attributes->get('auth_roles', []), true);
    }
}
