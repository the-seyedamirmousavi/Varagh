<?php

namespace App\Services\Identity;

use App\Models\Book;
use App\Models\User;
use App\Services\Media\ContentSniffer;
use App\Services\Storage\StorageService;
use App\Services\Storage\TooLargeException;
use App\Support\ApiException;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;

class UserService
{
    public function __construct(private readonly StorageService $storage)
    {
    }

    public function toProfile(User $u): array
    {
        return [
            'id' => $u->id,
            'username' => $u->username,
            'displayName' => $u->display_name,
            'bio' => $u->bio,
            'avatarUrl' => $u->avatar_key === null ? null : PublicUrls::avatar($u->id),
            'isPublic' => (bool) $u->is_public,
            'currentlyReadingBookId' => $u->currently_reading_book_id,
        ];
    }

    public function me(string $userId): array
    {
        return $this->toProfile($this->require($userId));
    }

    /** Applies only the fields present in [$patch] (an explicit JSON null clears nullable fields). */
    public function patch(string $userId, mixed $patch): array
    {
        if (! is_array($patch) || ($patch !== [] && array_is_list($patch))) {
            throw ApiException::badRequest('BAD_REQUEST', 'Expected a JSON object');
        }
        $user = $this->require($userId);
        if (isset($patch['displayName']) && is_string($patch['displayName'])) {
            $v = trim($patch['displayName']);
            if (mb_strlen($v) > 40) {
                throw ApiException::invalid('DISPLAY_NAME_TOO_LONG', 'Display name is at most 40 characters');
            }
            $user->display_name = $v;
        }
        if (array_key_exists('bio', $patch) && ($patch['bio'] === null || is_string($patch['bio']))) {
            $v = trim($patch['bio'] ?? '');
            if (mb_strlen($v) > 160) {
                throw ApiException::invalid('BIO_TOO_LONG', 'Bio is at most 160 characters');
            }
            $user->bio = $v;
        }
        if (isset($patch['username']) && is_string($patch['username'])) {
            $v = $patch['username'];
            if (! preg_match('/^[a-z0-9_.]{3,20}$/', $v)) {
                throw ApiException::invalid('INVALID_USERNAME', '3-20 characters: a-z, 0-9, _ or .');
            }
            if (strcasecmp($v, $user->username) !== 0 && UserLookup::usernameExists($v)) {
                throw ApiException::conflict('USERNAME_TAKEN', 'This username is taken');
            }
            $user->username = $v;
        }
        // "isPublic" from older apps is ignored: every reader's page is public.
        $user->is_public = true;
        if (array_key_exists('currentlyReadingBookId', $patch)) {
            if ($patch['currentlyReadingBookId'] === null) {
                $user->currently_reading_book_id = null;
            } else {
                $bookId = Util::uuid((string) $patch['currentlyReadingBookId']);
                if (! Book::whereKey($bookId)->exists()) {
                    throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
                }
                $user->currently_reading_book_id = $bookId;
            }
        }
        $user->updated_at = Carbon::now();
        $user->save();

        return $this->toProfile($user);
    }

    public function saveAvatar(string $userId, ?UploadedFile $file): string
    {
        if ($file === null || ! $file->isValid() || $file->getSize() === 0) {
            throw ApiException::invalid('EMPTY_FILE', 'No file uploaded');
        }
        try {
            $staged = $this->storage->stage($file->getRealPath(), (int) config('varagh.storage.max_avatar_bytes'));
        } catch (TooLargeException) {
            throw new ApiException(413, 'FILE_TOO_LARGE', 'Avatar must be at most 2 MB');
        }
        $type = ContentSniffer::sniff($staged['head']);
        if (! in_array($type, ['JPEG', 'PNG'], true)) {
            $this->storage->discard($staged);
            throw ApiException::invalid('INVALID_IMAGE', 'Avatar must be a JPEG or PNG image');
        }
        $user = $this->require($userId);
        $old = $user->avatar_key;
        $user->avatar_key = $this->storage->commit($staged, 'avatar');
        $user->updated_at = Carbon::now();
        $user->save();
        if ($old !== null) {
            $this->storage->delete($old);
        }

        return PublicUrls::avatar($userId);
    }

    /** Avatars are served only for public profiles. @return array{path: string, lastModified: Carbon} */
    public function publicAvatar(string $userId): array
    {
        $user = User::find($userId);
        if ($user === null || ! $user->is_public || $user->avatar_key === null) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }

        return ['path' => $this->storage->path($user->avatar_key), 'lastModified' => $user->updated_at];
    }

    public function require(string $userId): User
    {
        return User::find($userId) ?? throw ApiException::unauthorized('UNAUTHORIZED', 'Account not found');
    }
}
