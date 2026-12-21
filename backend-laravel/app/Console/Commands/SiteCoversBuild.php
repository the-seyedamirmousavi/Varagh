<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Services\Catalog\CatalogService;
use App\Services\Media\ContentService;
use App\Support\PublicUrls;
use App\Support\SiteCovers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final class SiteCoversBuild extends Command
{
    protected $signature = 'varagh:site-covers {--limit=100}';
    protected $description = 'Build missing responsive covers for public books';

    public function handle(CatalogService $catalog, ContentService $content): int
    {
        if (!function_exists('imagewebp')) {
            $this->error('GD with WebP support required');
            return self::FAILURE;
        }
        File::ensureDirectoryExists(public_path('media/covers'));
        $remaining = max(1, (int)$this->option('limit'));
        $failures = 0;
        $catalog->storeVisible(Book::query())->select(['id','has_cover','content_version'])
            ->chunkById(200, function ($books) use ($content, &$remaining, &$failures) {
                $editions = DB::table('book_editions')->whereIn('book_id',$books->pluck('id'))
                    ->whereNotNull('storage_key')->whereNotNull('cover_sha256')->orderBy('language')
                    ->get(['book_id','language','cover_sha256'])->groupBy('book_id');
                foreach ($books as $book) {
                    $rows = $editions->get($book->id,collect());
                    $edition = $rows->firstWhere('language','fa') ?? $rows->first();
                    if (!$book->has_cover && !$edition) continue;
                    $url = $book->has_cover ? PublicUrls::cover($book->id,$book->content_version)
                        : PublicUrls::editionCover($book->id,$edition->language,$edition->cover_sha256);
                    $prefix = public_path(SiteCovers::prefix($url));
                    if (is_file($prefix.'.done')) {
                        $maxWidth = (int)file_get_contents($prefix.'.done');
                        $missing = array_filter(SiteCovers::WIDTHS, fn ($w) => $w <= $maxWidth && !is_file("$prefix-$w.webp"));
                        if (!$missing && $maxWidth > 0) continue;
                    }
                    try {
                        $source = $content->cover($book->id,$book->has_cover ? null : $edition->language);
                        if ($source['private']) continue;
                        $width = $this->resize($source['path'],$prefix);
                        file_put_contents($prefix.'.done',(string)$width,LOCK_EX);
                        if (--$remaining === 0) return false;
                    } catch (\Throwable $error) {
                        $failures++;
                        $this->warn($book->id.' '.$error->getMessage());
                    }
                }
            });
        return $failures ? self::FAILURE : self::SUCCESS;
    }

    private function resize(string $path, string $prefix): int
    {
        [$width,$height] = getimagesize($path);
        if (!$width || !$height || $width*$height > 24000000) throw new \RuntimeException('Invalid dimensions');
        $image = imagecreatefromstring(file_get_contents($path));
        foreach (SiteCovers::WIDTHS as $size) {
            $file = "$prefix-$size.webp";
            if ($size > $width || is_file($file)) continue;
            $scaled = imagescale($image,$size,-1,IMG_BICUBIC_FIXED);
            $tmp = $file.'.'.bin2hex(random_bytes(6)).'.tmp';
            try {
                if (!imagewebp($scaled,$tmp,86) || !filesize($tmp)) throw new \RuntimeException('WebP encoding failed');
                rename($tmp,$file);
            } finally {
                if (is_file($tmp)) unlink($tmp);
            }
        }
        return $width;
    }
}
