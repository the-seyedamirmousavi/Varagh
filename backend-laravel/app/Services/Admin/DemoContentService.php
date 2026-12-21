<?php

namespace App\Services\Admin;

use App\Models\Book;
use App\Models\BookPoster;
use App\Support\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sample books for trying the app: books in several languages with covers and English audio, shipped in
 * resources/demo (built by deploy/demo/build_demo.py). One click in the panel installs them through the same
 * services as a real upload; they carry the tag "varagh-demo", so one more click removes them all.
 */
class DemoContentService
{
    public const TAG = 'varagh-demo';

    public function __construct(
        private readonly AdminBookService $books,
        private readonly AdminMediaService $media,
    ) {
    }

    /** @return list<string> ids of the installed sample books */
    public function installedIds(): array
    {
        return DB::table('book_tags')->where('tag', self::TAG)->pluck('book_id')->all();
    }

    public function available(): bool
    {
        return is_file($this->path('demo.json'));
    }

    /** The installed sample books lack something this package's pack has (posters, added after the first version). */
    public function outdated(): bool
    {
        $ids = $this->installedIds();
        if ($ids === [] || ! $this->available()) {
            return false;
        }
        $manifest = json_decode((string) file_get_contents($this->path('demo.json')), true);
        $expected = array_sum(array_map(fn ($b) => count($b['posters'] ?? []), $manifest['books'] ?? []));

        return BookPoster::whereIn('book_id', $ids)->count() < $expected;
    }

    /**
     * Installs every sample book that is not there yet, and gives the ones installed before posters existed theirs.
     *
     * @return array{books: int, posters: int} how many books were added, and posters added to books already there
     */
    public function install(string $adminId): array
    {
        if (! $this->available()) {
            throw ApiException::notFound('DEMO_NOT_FOUND', 'The sample pack is not part of this server package');
        }
        $manifest = json_decode((string) file_get_contents($this->path('demo.json')), true);
        $existing = Book::whereIn('id', $this->installedIds())->pluck('id', 'title')->all();
        $added = 0;
        $posters = 0;
        foreach ($manifest['books'] ?? [] as $b) {
            if (isset($existing[$b['title']])) {
                $posters += $this->addPosters($adminId, $existing[$b['title']], $b, missingOnly: true);

                continue;
            }
            $id = null;
            try {
                $id = $this->books->create($adminId, [
                    'title' => $b['title'], 'author' => $b['author'] ?? null, 'description' => $b['description'] ?? null,
                    'language' => $b['language'] ?? 'fa', 'pageCount' => $b['pageCount'] ?? null,
                    'access' => ($b['price'] ?? 0) > 0 ? 'GOLD' : 'FREE', 'featured' => (bool) ($b['featured'] ?? false),
                    'categories' => [], 'tags' => [self::TAG],
                ])['id'];
                $this->media->uploadPdf($adminId, $id, $this->file($b['pdf']));
                $this->media->uploadCover($adminId, $id, $this->file($b['cover']));
                foreach ($b['editions'] ?? [] as $e) {
                    $this->media->uploadEdition($adminId, $id, $e['language'], $e['title'] ?? null, $this->file($e['file']));
                }
                $this->addPosters($adminId, $id, $b, missingOnly: false);
                foreach ($b['tracks'] ?? [] as $t) {
                    $chapters = array_map(fn ($c) => ['title' => (string) $c['title'], 'startMs' => (int) $c['startMs']], $t['chapters'] ?? []);
                    $this->media->addTrack($adminId, $id, $this->file($t['file']), $t['title'], (int) $t['durationMs'], null, $chapters);
                }
                if (($b['tracks'] ?? []) !== []) {
                    $this->books->setAudiobookEnabled($adminId, $id, true);
                }
                $this->books->publish($adminId, $id);
                $added++;
            } catch (Throwable $e) {
                Log::error('Sample book could not be installed: '.$e->getMessage(), ['title' => $b['title']]);
                if ($id !== null) {
                    rescue(fn () => $this->books->delete($adminId, $id), report: false); // no half-made sample books
                }
                throw $e;
            }
        }

        return ['books' => $added, 'posters' => $posters];
    }

    /** Uploads the book's banner posters (with [$missingOnly], only languages it has none in); returns how many. */
    private function addPosters(string $adminId, string $bookId, array $b, bool $missingOnly): int
    {
        $have = $missingOnly ? BookPoster::where('book_id', $bookId)->pluck('language')->all() : [];
        $count = 0;
        foreach ($b['posters'] ?? [] as $p) {
            if (! in_array($p['language'], $have, true)) {
                $this->media->uploadPoster($adminId, $bookId, $p['language'], $this->file($p['file']));
                $count++;
            }
        }

        return $count;
    }

    /** Removes every sample book (and its files); returns how many. */
    public function remove(string $adminId): int
    {
        $removed = 0;
        foreach ($this->installedIds() as $id) {
            try {
                $this->books->delete($adminId, $id);
            } catch (ApiException) {
                $this->books->archive($adminId, $id); // someone "bought" it: keep the record, hide the book
            }
            $removed++;
        }

        return $removed;
    }

    private function path(string $relative): string
    {
        return resource_path('demo/'.ltrim($relative, '/'));
    }

    /** A file of the pack as an upload ("test" mode: it is a local file, not something PHP received). */
    private function file(string $relative): UploadedFile
    {
        $path = $this->path($relative);
        if (! is_file($path)) {
            throw ApiException::notFound('DEMO_FILE_MISSING', "Missing sample file: {$relative}");
        }

        return new UploadedFile($path, basename($path), null, UPLOAD_ERR_OK, true);
    }
}
