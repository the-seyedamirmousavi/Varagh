<?php

namespace App\Services\Storage;

use App\Support\Languages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class StudioMediaMigration
{
    public function __construct(private readonly StorageService $media) {}

    public function run(): int
    {
        $moved = 0;
        foreach ([
            ['book_assets', 'storage_key', 'sha256', 'content_type'],
            ['book_editions', 'storage_key', 'sha256', 'content_type'],
            ['book_editions', 'cover_storage_key', 'cover_sha256', 'cover_content_type'],
            ['book_posters', 'storage_key', 'sha256', 'content_type'],
        ] as [$table, $key, $hash, $mime]) {
            $query = DB::table($table.' as m')->join('books as b', 'b.id', '=', 'm.book_id')
                ->where('b.origin', 'CATALOG')->whereNotNull('m.'.$key)
                ->where('m.'.$key, 'not like', 'studio-files/%');
            if ($table === 'book_assets') {
                $query->whereIn('m.kind', ['PDF', 'COVER'])->where('m.active', true);
            }
            $rows = $query->orderBy('m.id')->limit(15)->get([
                'm.id', 'm.book_id', 'b.edition_number', "m.$key as old_key",
                "m.$hash as digest", "m.$mime as mime",
                ($table === 'book_assets' ? 'b.language' : 'm.language').' as language',
                ...($table === 'book_assets' ? ['m.kind'] : []),
            ]);
            foreach ($rows as $row) {
                try {
                    $moved += $this->move($table, $key, $row);
                } catch (\Exception $error) {
                    Log::warning('Studio media migration failed', ['asset' => $row->id, 'error' => $error->getMessage()]);
                }
            }
        }

        return $moved;
    }

    private function move(string $table, string $column, object $row): int
    {
        $language = Languages::normalize($row->language);
        $extension = match ($row->mime) {
            'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp',
            default => null,
        };
        if ($language === null || $extension === null || ! preg_match('/^[a-f0-9]{64}$/D', $row->digest ?? '')) {
            throw new RuntimeException('Invalid language, MIME type or checksum.');
        }
        $edition = (int) $row->edition_number;
        $name = $extension === 'pdf' ? 'book.pdf' : ($table === 'book_posters' ? 'poster.' : 'cover.').$extension;
        $target = "studio-files/{$row->book_id}/$edition/$language/$name/{$row->digest}";
        $disk = Storage::disk('local');
        if (! $disk->exists($target)) {
            $source = fopen($this->media->path($row->old_key), 'rb');
            if ($source === false) throw new RuntimeException('Could not read the original file.');
            $temporary = 'studio-files/.migration-'.Str::uuid();
            try {
                if (! $disk->put($temporary, $source) || hash_file('sha256', $disk->path($temporary)) !== $row->digest) {
                    throw new RuntimeException('Copied file failed checksum validation.');
                }
                if (! $disk->move($temporary, $target) && ! $disk->exists($target)) {
                    throw new RuntimeException('Could not store migrated file.');
                }
            } finally {
                fclose($source);
                $disk->delete($temporary);
            }
        }
        if (hash_file('sha256', $disk->path($target)) !== $row->digest) {
            throw new RuntimeException('Destination checksum did not match.');
        }

        return DB::table($table)->where('id', $row->id)->where($column, $row->old_key)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('books')->where('id', $row->book_id)->where('edition_number', $edition))
            ->update([$column => $target]);
    }
}
