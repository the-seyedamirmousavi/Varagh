<?php

namespace App\Services\Admin;

use App\Models\BookAsset;
use App\Support\ApiException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Creates books from PDF files the admin already has: one draft per PDF, with title, author and page count
 * read from the file (or taken from the file name), an optional cover found next to it, and a price. Meant for
 * the "automatic" side of adding books; the form in the panel is the manual side. Files already in the catalog
 * (same SHA-256) are skipped, so running an import twice is harmless.
 */
class BookImporter
{
    public function __construct(
        private readonly AdminBookService $books,
        private readonly AdminMediaService $media,
    ) {
    }

    /**
     * @param  array{price?: int, currency?: ?string, publish?: bool, categories?: list<string>, author?: ?string, tags?: list<string>}  $options
     * @return array{status: 'created'|'skipped'|'failed', title: string, bookId: ?string, message: ?string}
     */
    public function importFile(string $adminId, string $path, string $originalName, array $options = [], ?string $coverPath = null): array
    {
        $fallbackTitle = self::titleFromFileName($originalName);
        try {
            if (! is_file($path) || filesize($path) === 0) {
                throw ApiException::invalid('EMPTY_FILE', 'The file is empty');
            }
            $sha = hash_file('sha256', $path);
            $existing = BookAsset::where('kind', 'PDF')->where('active', true)->where('sha256', $sha)->value('book_id');
            if ($existing !== null) {
                return ['status' => 'skipped', 'title' => $fallbackTitle, 'bookId' => $existing, 'message' => 'This PDF is already in the catalog'];
            }
            $info = PdfInfo::read($path);
            $title = $info['title'] ?? $fallbackTitle;
            $book = $this->books->create($adminId, [
                'title' => mb_substr($title, 0, 300),
                'author' => $options['author'] ?? $info['author'],
                'pageCount' => $info['pages'],
                'priceAmount' => (int) ($options['price'] ?? 0),
                'priceCurrency' => $options['currency'] ?? null,
                'categories' => $options['categories'] ?? [],
                'tags' => $options['tags'] ?? ['import'],
            ]);
            $id = $book['id'];
            try {
                $this->media->uploadPdf($adminId, $id, new UploadedFile($path, $originalName, 'application/pdf', null, true));
                if ($coverPath !== null && is_file($coverPath)) {
                    try {
                        $this->media->uploadCover($adminId, $id, new UploadedFile($coverPath, basename($coverPath), null, null, true));
                    } catch (ApiException) {
                        // a bad cover must not lose the book
                    }
                }
                $this->media->ensureCover($adminId, $id);
                if (! empty($options['publish'])) {
                    $this->books->publish($adminId, $id);
                }
            } catch (\Throwable $e) {
                $this->books->delete($adminId, $id); // never leave a half-made draft behind
                throw $e;
            }

            return ['status' => 'created', 'title' => $title, 'bookId' => $id, 'message' => null];
        } catch (ApiException $e) {
            return ['status' => 'failed', 'title' => $fallbackTitle, 'bookId' => null, 'message' => $e->getMessage()];
        }
    }

    /**
     * Imports every PDF under [$directory] (two levels deep). A cover is the image named like the PDF, or
     * cover.jpg/png (also in an assets/ folder) beside it.
     *
     * @return list<array{file: string, status: string, title: string, bookId: ?string, message: ?string}>
     */
    public function importDirectory(string $adminId, string $directory, array $options = []): array
    {
        $directory = rtrim($directory, '\\/');
        if (! is_dir($directory)) {
            throw ApiException::invalid('DIRECTORY_NOT_FOUND', 'That folder does not exist on the server');
        }
        $results = [];
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($directory) + 1);
            if (strtolower($file->getExtension()) === 'pdf' && substr_count(str_replace('\\', '/', $relative), '/') <= 2) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        foreach ($files as $path) {
            $result = $this->importFile($adminId, $path, basename($path), $options, $this->coverNear($path));
            $results[] = ['file' => substr($path, strlen($directory) + 1)] + $result;
        }

        return $results;
    }

    private function coverNear(string $pdf): ?string
    {
        $dir = dirname($pdf);
        $stem = pathinfo($pdf, PATHINFO_FILENAME);
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            foreach (["$dir/$stem.$ext", "$dir/cover.$ext", "$dir/assets/cover.$ext"] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /** "05_Poor_Folk-by_x.pdf" becomes "Poor Folk by x". */
    public static function titleFromFileName(string $name): string
    {
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $stem = preg_replace('/^\d{1,3}[_\-. ]+/', '', $stem) ?? $stem;
        $title = trim(preg_replace('/[_\s]+/u', ' ', str_replace('-', ' ', $stem)) ?? '');

        return $title === '' ? 'Untitled' : Str::limit($title, 300, '');
    }
}
