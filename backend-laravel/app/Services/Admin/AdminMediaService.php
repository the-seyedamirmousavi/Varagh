<?php

namespace App\Services\Admin;

use App\Models\AudioChapter;
use App\Models\AudioTrack;
use App\Models\Book;
use App\Models\BookAsset;
use App\Services\AuditService;
use App\Services\Media\ContentSniffer;
use App\Services\Storage\StorageService;
use App\Services\Storage\TooLargeException;
use App\Support\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Manages the files of a book: the PDF, the cover and the audio tracks. Uploads are streamed to temporary
 * storage (never fully into memory), identified by their magic bytes, size-limited, and only then
 * committed under a random storage key. Old blobs are deleted after the database commit.
 */
class AdminMediaService
{
    private const MAX_TRACK_DURATION_MS = 2 * 24 * 3600 * 1000;

    public function __construct(
        private readonly AdminBookService $adminBooks,
        private readonly StorageService $storage,
        private readonly AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- PDF and cover

    public function uploadPdf(string $adminId, string $bookId, ?UploadedFile $file): array
    {
        $book = $this->adminBooks->require($bookId);
        $staged = $this->stage($file, (int) config('varagh.storage.max_pdf_bytes'), 'PDF');
        $type = $this->sniffOrReject($staged, ['PDF'], 'a PDF document');

        return $this->withBlob($staged, 'pdf', function (string $key) use ($adminId, $book, $staged, $type, $bookId) {
            $old = [];
            DB::transaction(function () use ($adminId, $book, $staged, $type, $key, $bookId, &$old) {
                $version = $book->content_version + 1;
                $old = $this->replaceAsset($book, 'PDF', $key, $staged, $type, $version);
                $book->content_version = $version;
                $book->has_pdf = true;
                $this->adminBooks->touch($book);
                $this->audit->admin($adminId, 'BOOK_PDF_UPLOADED', 'Book', $bookId,
                    "version={$version} size={$staged['sizeBytes']} sha256={$staged['sha256']}");
            });
            array_map($this->storage->delete(...), $old);

            return $this->adminBooks->view($book);
        });
    }

    public function removePdf(string $adminId, string $bookId): array
    {
        $old = [];
        $book = DB::transaction(function () use ($adminId, $bookId, &$old) {
            $book = $this->adminBooks->require($bookId);
            if ($book->status === 'PUBLISHED' && ! $book->audiobookAvailable()) {
                throw ApiException::conflict('BOOK_WOULD_HAVE_NO_CONTENT',
                    'A published book needs a PDF or an available audiobook; unpublish it first');
            }
            foreach (BookAsset::where('book_id', $bookId)->where('kind', 'PDF')->where('active', true)->get() as $a) {
                $a->active = false;
                $a->save();
                $old[] = $a->storage_key;
            }
            $book->has_pdf = false;
            $this->adminBooks->touch($book);
            $this->audit->admin($adminId, 'BOOK_PDF_REMOVED', 'Book', $bookId);

            return $book;
        });
        array_map($this->storage->delete(...), $old);

        return $this->adminBooks->view($book);
    }

    public function uploadCover(string $adminId, string $bookId, ?UploadedFile $file): array
    {
        $book = $this->adminBooks->require($bookId);
        $staged = $this->stage($file, (int) config('varagh.storage.max_cover_bytes'), 'Cover');
        $type = $this->sniffOrReject($staged, ContentSniffer::IMAGE, 'a JPEG, PNG or WebP image');

        return $this->withBlob($staged, 'cover', function (string $key) use ($adminId, $book, $staged, $type, $bookId) {
            $old = [];
            DB::transaction(function () use ($adminId, $book, $staged, $type, $key, $bookId, &$old) {
                $version = $book->cover_version + 1;
                $old = $this->replaceAsset($book, 'COVER', $key, $staged, $type, $version);
                $book->cover_version = $version;
                $book->has_cover = true;
                $this->adminBooks->touch($book);
                $this->audit->admin($adminId, 'BOOK_COVER_UPLOADED', 'Book', $bookId, "version={$version}");
            });
            array_map($this->storage->delete(...), $old);

            return $this->adminBooks->view($book);
        });
    }

    /**
     * Gives the book a generated cover (gradient with soft circles, see [CoverGenerator]). Without [$replace] a book
     * that has a cover is left alone; with it, a new random picture replaces the current cover.
     */
    public function generateCover(string $adminId, string $bookId, bool $replace = false): array
    {
        $book = $this->adminBooks->require($bookId);
        if ($book->has_cover && ! $replace) {
            return $this->adminBooks->view($book);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cov');
        try {
            file_put_contents($tmp, CoverGenerator::png($replace ? $bookId.microtime() : $bookId));

            return $this->uploadCover($adminId, $bookId, new UploadedFile($tmp, 'cover.png', 'image/png', null, true));
        } finally {
            @unlink($tmp);
        }
    }

    /** Best effort: a missing generated cover must never fail the action that asked for it (add a book, publish it). */
    public function ensureCover(string $adminId, string $bookId): void
    {
        if (! config('varagh.storage.auto_cover')) {
            return;
        }
        try {
            $this->generateCover($adminId, $bookId);
        } catch (Throwable $e) {
            Log::warning('Could not generate a cover: '.$e->getMessage());
        }
    }

    /** @return list<string> storage keys of the replaced blobs, to delete after the commit */
    private function replaceAsset(Book $book, string $kind, string $key, array $staged, string $type, int $version): array
    {
        $old = [];
        foreach (BookAsset::where('book_id', $book->id)->where('kind', $kind)->where('active', true)->get() as $previous) {
            $previous->active = false; // the partial unique index allows one active asset per kind
            $previous->save();
            $old[] = $previous->storage_key;
        }
        BookAsset::create([
            'book_id' => $book->id, 'kind' => $kind, 'storage_key' => $key, 'content_type' => ContentSniffer::MIME[$type],
            'size_bytes' => $staged['sizeBytes'], 'sha256' => $staged['sha256'], 'version' => $version, 'active' => true,
        ]);

        return $old;
    }

    /** Commits the staged file, runs [$work]; if it fails the new blob is removed again. */
    private function withBlob(array $staged, string $namespace, callable $work): array
    {
        try {
            $key = $this->storage->commit($staged, $namespace);
        } catch (Throwable) {
            $this->storage->discard($staged);
            throw new ApiException(500, 'UPLOAD_FAILED', 'Could not store the file');
        }
        try {
            return $work($key);
        } catch (Throwable $e) {
            $this->storage->delete($key);
            throw $e;
        }
    }

    // ---------------------------------------------------------------- audio

    /** @param  list<array{title: string, startMs: int}>  $chapters */
    public function addTrack(string $adminId, string $bookId, ?UploadedFile $file, string $title, int $durationMs, ?int $position, array $chapters): array
    {
        $book = $this->adminBooks->require($bookId);
        $this->validateDuration($durationMs);
        $cleanTitle = $this->requireTitle($title);
        $count = AudioTrack::where('book_id', $bookId)->count();
        $insertAt = $position ?? $count + 1;
        if ($insertAt < 1 || $insertAt > $count + 1) {
            throw ApiException::invalid('INVALID_POSITION', 'position must be between 1 and '.($count + 1));
        }
        $staged = $this->stage($file, (int) config('varagh.storage.max_audio_bytes'), 'Audio');
        $type = $this->sniffOrReject($staged, ContentSniffer::AUDIO, 'an MP3, M4A/AAC, OGG, FLAC or WAV file');
        try {
            $this->validateChapters($chapters, $durationMs);
        } catch (ApiException $e) {
            $this->storage->discard($staged);
            throw $e;
        }

        return $this->withBlob($staged, 'audio', function (string $key) use ($adminId, $book, $bookId, $cleanTitle, $durationMs, $insertAt, $chapters, $staged, $type) {
            DB::transaction(function () use ($adminId, $book, $bookId, $cleanTitle, $durationMs, $insertAt, $chapters, $staged, $type, $key) {
                AudioTrack::where('book_id', $bookId)->where('position', '>=', $insertAt)->increment('position');
                $track = AudioTrack::create([
                    'book_id' => $bookId, 'position' => $insertAt, 'title' => $cleanTitle, 'storage_key' => $key,
                    'content_type' => ContentSniffer::MIME[$type], 'size_bytes' => $staged['sizeBytes'],
                    'sha256' => $staged['sha256'], 'duration_ms' => $durationMs,
                ]);
                $this->writeChapters($track, $chapters);
                $this->recalcAudio($book);
                $this->audit->admin($adminId, 'AUDIO_TRACK_ADDED', 'Book', $bookId, "track={$track->id} size={$track->size_bytes}");
            });

            return $this->adminBooks->view($book);
        });
    }

    /** @param  array{title?: ?string, durationMs?: ?int, chapters?: ?array}  $update */
    public function updateTrack(string $adminId, string $bookId, string $trackId, array $update): array
    {
        return DB::transaction(function () use ($adminId, $bookId, $trackId, $update) {
            $book = $this->adminBooks->require($bookId);
            $track = $this->track($bookId, $trackId);
            if (isset($update['title'])) {
                $track->title = $this->requireTitle($update['title']);
            }
            if (isset($update['durationMs'])) {
                $this->validateDuration($update['durationMs']);
                $track->duration_ms = $update['durationMs'];
            }
            if (isset($update['chapters'])) {
                $this->validateChapters($update['chapters'], (int) $track->duration_ms);
                $track->save();
                $this->writeChapters($track, $update['chapters']);
            } elseif (isset($update['durationMs'])) {
                if (AudioChapter::where('track_id', $track->id)->where('start_ms', '>=', $track->duration_ms)->exists()) {
                    throw ApiException::invalid('CHAPTER_OUT_OF_RANGE', 'A chapter starts after the new duration');
                }
            }
            $track->save();
            $this->recalcAudio($book);
            $this->audit->admin($adminId, 'AUDIO_TRACK_UPDATED', 'Book', $bookId, "track={$trackId}");

            return $this->adminBooks->view($book);
        });
    }

    /** @param  list<string>  $orderedIds */
    public function reorderTracks(string $adminId, string $bookId, array $orderedIds): array
    {
        return DB::transaction(function () use ($adminId, $bookId, $orderedIds) {
            $book = $this->adminBooks->require($bookId);
            $existing = AudioTrack::where('book_id', $bookId)->get();
            $known = $existing->pluck('id')->sort()->values()->all();
            $given = collect($orderedIds)->sort()->values()->all();
            if (count($orderedIds) !== $existing->count() || $known !== $given) {
                throw ApiException::invalid('INVALID_TRACK_ORDER', 'trackIds must list every track of the book exactly once');
            }
            foreach ($existing as $t) {
                $t->position = array_search($t->id, $orderedIds, true) + 1;
                $t->save();
            }
            $this->audit->admin($adminId, 'AUDIO_TRACKS_REORDERED', 'Book', $bookId);

            return $this->adminBooks->view($book);
        });
    }

    public function deleteTrack(string $adminId, string $bookId, string $trackId): array
    {
        $key = null;
        $book = DB::transaction(function () use ($adminId, $bookId, $trackId, &$key) {
            $book = $this->adminBooks->require($bookId);
            $track = $this->track($bookId, $trackId);
            $lastTrack = AudioTrack::where('book_id', $bookId)->count() === 1;
            if ($lastTrack && $book->status === 'PUBLISHED' && $book->audiobook_enabled && ! $book->has_pdf) {
                throw ApiException::conflict('BOOK_WOULD_HAVE_NO_CONTENT',
                    'A published book needs a PDF or an available audiobook; unpublish it first');
            }
            $key = $track->storage_key;
            $track->delete();
            $position = 1;
            foreach (AudioTrack::where('book_id', $bookId)->orderBy('position')->get() as $t) {
                if ($t->position !== $position) {
                    $t->position = $position;
                    $t->save();
                }
                $position++;
            }
            $this->recalcAudio($book);
            $this->audit->admin($adminId, 'AUDIO_TRACK_DELETED', 'Book', $bookId, "track={$trackId}");

            return $book;
        });
        $this->storage->delete($key);

        return $this->adminBooks->view($book);
    }

    private function track(string $bookId, string $trackId): AudioTrack
    {
        return (Str::isUuid($trackId) ? AudioTrack::where('id', $trackId)->where('book_id', $bookId)->first() : null)
            ?? throw ApiException::notFound('TRACK_NOT_FOUND', 'Track not found');
    }

    private function recalcAudio(Book $book): void
    {
        $tracks = AudioTrack::where('book_id', $book->id)->get();
        $book->audio_track_count = $tracks->count();
        $book->audio_total_duration_ms = (int) $tracks->sum('duration_ms');
        $this->adminBooks->touch($book);
    }

    /** @param  list<array{title: string, startMs: int}>  $chapters */
    private function writeChapters(AudioTrack $track, array $chapters): void
    {
        AudioChapter::where('track_id', $track->id)->delete();
        $position = 1;
        foreach ($chapters as $c) {
            AudioChapter::create(['track_id' => $track->id, 'position' => $position++, 'title' => trim($c['title']), 'start_ms' => $c['startMs']]);
        }
    }

    // ---------------------------------------------------------------- validation helpers

    /** @return array{file: string, sizeBytes: int, sha256: string, head: string} */
    private function stage(?UploadedFile $file, int $maxBytes, string $label): array
    {
        if ($file === null) {
            throw ApiException::badRequest('BAD_REQUEST', 'Malformed request');
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            // PHP itself refused the upload (upload_max_filesize / post_max_size in php.ini)
            throw new ApiException(413, 'FILE_TOO_LARGE', $label.' file exceeds the limit of this server ('.ini_get('upload_max_filesize').')');
        }
        if (! $file->isValid() || $file->getSize() === 0) {
            throw ApiException::invalid('EMPTY_FILE', 'No file uploaded');
        }
        try {
            return $this->storage->stage($file->getRealPath(), $maxBytes);
        } catch (TooLargeException) {
            throw new ApiException(413, 'FILE_TOO_LARGE', $label.' file exceeds the limit of '.intdiv($maxBytes, 1024 * 1024).' MB');
        }
    }

    /** @param  list<string>  $allowed */
    private function sniffOrReject(array $staged, array $allowed, string $expected): string
    {
        $type = ContentSniffer::sniff($staged['head']);
        if ($type === null || ! in_array($type, $allowed, true)) {
            $this->storage->discard($staged);
            throw ApiException::invalid('INVALID_FILE_TYPE', "The file is not {$expected}");
        }

        return $type;
    }

    private function validateDuration(int $durationMs): void
    {
        if ($durationMs < 1 || $durationMs > self::MAX_TRACK_DURATION_MS) {
            throw ApiException::invalid('INVALID_DURATION', 'durationMs must be between 1 and '.self::MAX_TRACK_DURATION_MS);
        }
    }

    private function requireTitle(?string $title): string
    {
        if ($title === null || trim($title) === '' || mb_strlen($title) > 200) {
            throw ApiException::invalid('INVALID_TITLE', 'title is required (max 200 characters)');
        }

        return trim($title);
    }

    /** @param  list<array{title?: mixed, startMs?: mixed}>  $chapters */
    private function validateChapters(array $chapters, int $durationMs): void
    {
        $previous = -1;
        foreach ($chapters as $c) {
            $title = $c['title'] ?? null;
            if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 200) {
                throw ApiException::invalid('INVALID_CHAPTER', 'Every chapter needs a title (max 200 characters)');
            }
            $start = $c['startMs'] ?? null;
            if (! is_int($start) || $start < 0 || $start >= $durationMs || $start <= $previous) {
                throw ApiException::invalid('INVALID_CHAPTER', 'Chapters must start inside the track and be strictly increasing');
            }
            $previous = $start;
        }
    }
}
