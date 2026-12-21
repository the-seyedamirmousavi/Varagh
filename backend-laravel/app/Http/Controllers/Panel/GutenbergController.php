<?php

namespace App\Http\Controllers\Panel;

use App\Services\Catalog\GutenbergManager;


final class GutenbergController
{
    public function show(): string
    {
        $token = csrf_token();

        return <<<HTML
<!doctype html>
<html lang="fa" dir="rtl">
<meta charset="utf-8">
<title>ورود کاتالوگ گوتنبرگ</title>
<h1>ورود کاتالوگ گوتنبرگ</h1>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="_token" value="{$token}">
<p>کاتالوگ رسمی گوتنبرگ دانلود می‌شود و آثار تازه به ورق اضافه می‌شوند.</p>
<button>افزودن کتاب‌های تازه</button>
</form>
</html>
HTML;
    }

    public function step(GutenbergManager $manager)
    {
        request()->validate(['catalog' => ['nullable', 'file', 'max:40960']]);
        $upload = request()->file('catalog');
        $stage = 'checkpoint';
        try {
            $cache = \Illuminate\Support\Facades\Cache::store('file');
            $file = storage_path('app/gutenberg-import.csv');
            $progress = $cache->lock('gutenberg-catalog-import', 120)->get(function () use ($cache, $file, $manager, $upload, &$stage) {
            $state = $cache->get('gutenberg-import-state', ['offset' => 0, 'added' => 0, 'done' => false]);
            if ($upload !== null) {
                $stream = fopen($upload->getPathname(), 'rb');
                abort_if($stream === false, 422, 'خواندن CSV ممکن نیست.');
                try {
                    $columns = fgetcsv($stream, 0, ',', '"', '');
                    abort_unless(is_array($columns) && array_diff(['Text#', 'Title', 'Authors', 'Type'], $columns) === [], 422, 'فایل، CSV معتبر گوتنبرگ نیست.');
                } finally {
                    fclose($stream);
                }

                $upload->move(dirname($file), basename($file).'.upload');
                if (! rename($file.'.upload', $file)) {
                    abort(503, 'ذخیرهٔ کاتالوگ ممکن نیست.');
                }
                $state = ['offset' => 0, 'added' => 0, 'done' => false];
                $cache->forever('gutenberg-import-state', $state);
            }
            if ($state['done'] && ! request()->boolean('start')) {
                return $state;
            }
            if ($state['done'] || ! is_file($file)) {
                $state = ['offset' => 0, 'added' => 0, 'done' => false];
                $stage = 'download';
                    $partial = $file.'.part';
                    try {
                        $this->downloadCatalog($partial);
                        if (! rename($partial, $file)) {
                            abort(503, 'ذخیرهٔ کاتالوگ ممکن نیست.');
                        }
                        $cache->forever('gutenberg-import-state', $state);
                    } catch (\Illuminate\Http\Client\HttpClientException) {
                        abort(502, 'دانلود کاتالوگ گوتنبرگ ناموفق بود.');
                    } finally {
                        if (is_file($partial)) {
                            unlink($partial);
                        }
                    }
                }

                $stage = 'import';
                $size = filesize($file);
                $stream = fopen($file, 'rb');
                abort_if($stream === false || ! $size, 422, 'فایل کاتالوگ قابل خواندن نیست.');
                try {
                    $state['added'] += $manager->import($stream, $state['offset'], 600);
                    $state['offset'] = ftell($stream);
                    $state['percent'] = min(100, (int) floor(100 * $state['offset'] / $size));
                    $state['done'] = $state['offset'] >= $size;
                    $cache->forever('gutenberg-import-state', $state);
                } finally {
                    fclose($stream);
                }

                return $state;
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            return response()->json(['code' => $stage, 'message' => $error->getMessage()], $error->getStatusCode());
        } catch (\Throwable $error) {
            $reference = (string) \Illuminate\Support\Str::uuid();
            $kind = match (true) {
                $error instanceof \Illuminate\Database\QueryException => 'database',
                $error instanceof \JsonException => 'encoding',
                $error instanceof \RuntimeException && str_starts_with($error->getMessage(), 'Unexpected Gutenberg catalog header') => 'csv_header',
                $error instanceof \RuntimeException && str_starts_with($error->getMessage(), 'Invalid Gutenberg catalog') => 'csv_data',
                default => $stage,
            };
            \Illuminate\Support\Facades\Log::error('Gutenberg import failed', [
                'reference' => $reference, 'stage' => $stage, 'kind' => $kind, 'exception' => $error,
            ]);

            return response()->json(['code' => $kind, 'reference' => $reference], 500);
        }
        abort_if($progress === false, 409, 'واردسازی دیگری در حال اجراست.');

        return response()->json($progress);
    }

    private function downloadCatalog(string $path): void
    {
        foreach (['gutenberg.pglaf.org', 'www.gutenberg.org'] as $host) {
            try {
                \Illuminate\Support\Facades\Http::connectTimeout(6)->timeout(20)
                    ->sink($path)->get("https://{$host}/cache/epub/feeds/pg_catalog.csv")->throw();
                $file = fopen($path, 'rb');
                if ($file !== false) {
                    try {
                        $columns = fgetcsv($file, 0, ',', '"', '');
                        if (is_array($columns) && array_diff(['Text#', 'Title', 'Authors', 'Type'], $columns) === []) {
                            return;
                        }
                    } finally {
                        fclose($file);
                    }
                }
            } catch (\Illuminate\Http\Client\HttpClientException $error) {
                \Illuminate\Support\Facades\Log::warning('Gutenberg source unavailable', [
                    'host' => $host, 'status' => $error instanceof \Illuminate\Http\Client\RequestException ? $error->response->status() : null,
                ]);
            }
        }

        abort(502, 'دانلود CSV معتبر از منابع گوتنبرگ ناموفق بود.');
    }

    public function store(GutenbergManager $manager)
    {
        $count = \Illuminate\Support\Facades\Cache::store('file')->lock('gutenberg-catalog-import', 300)->get(function () use ($manager) {
            $file = tempnam(storage_path('app'), 'gutenberg-');
            abort_if($file === false, 503, 'ساخت فایل موقت ممکن نیست.');
            try {
                try {
                    \Illuminate\Support\Facades\Http::connectTimeout(10)->timeout(45)
                        ->sink($file)->get('https://www.gutenberg.org/cache/epub/feeds/pg_catalog.csv')->throw();
                } catch (\Illuminate\Http\Client\HttpClientException) {
                    abort(502, 'دانلود کاتالوگ گوتنبرگ ناموفق بود. دوباره امتحان کنید.');
                }

                $stream = fopen($file, 'rb');
                abort_if($stream === false, 503, 'خواندن فایل ممکن نیست.');
                try {
                    return $manager->import($stream);
                } finally {
                    fclose($stream);
                }
            } finally {
                unlink($file);
            }
        });
        abort_if($count === false, 409, 'واردسازی دیگری در حال اجراست.');

        if (request()->boolean('from_books')) {
            return redirect()->route('panel.books')->with('ok', "واردسازی گوتنبرگ انجام شد. رکوردهای بررسی‌شده برای ورود: {$count}");
        }

        return response("تعداد رکوردهای بررسی‌شده برای ورود: {$count}", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}