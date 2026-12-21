<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Support\Languages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class StudioFilesController
{
    private const NAMES = [
        'book.json', 'source.json', 'source.txt', 'translation.txt', 'translation.md', 'book.md',
        'front.md', 'glossary.md', 'colophon.json', 'quality.json', 'contents.json', 'visual-quality.json', 'book.pdf',
        'cover-art.png', 'poster-art.png', 'cover.png', 'cover.jpg', 'cover.webp', 'poster.png', 'poster.jpg', 'poster.webp',
    ];

    public function index(string $id, string $edition, string $language)
    {
        $prefix = $this->prefix($id, $edition, $language);
        $disk = Storage::disk('local');
        $files = [];
        foreach ($disk->allFiles($prefix) as $path) {
            $parts = explode('/', substr($path, strlen($prefix) + 1));
            if (count($parts) === 2 && $this->validFile(...$parts)) {
                $files[] = ['name' => $parts[0], 'sha256' => $parts[1], 'bytes' => $disk->size($path)];
            }
        }

        return response()->json(['files' => $files])->header('Cache-Control', 'private, no-store');
    }

    public function upload(Request $request, string $id, string $edition, string $language, string $name, string $sha256)
    {
        $prefix = $this->prefix($id, $edition, $language);
        abort_unless($this->validFile($name, $sha256), 404);
        $request->validate(['file' => ['required', 'file', 'max:40960']]);
        $file = $request->file('file');
        abort_unless(hash_file('sha256', $file->getPathname()) === $sha256, 422, 'SHA-256 mismatch.');
        $disk = Storage::disk('local');
        $path = "$prefix/$name/$sha256";
        if (! $disk->exists($path)) {
            $temporary = "$prefix/.upload-".Str::uuid();
            try {
                abort_unless($disk->putFileAs($prefix, $file, basename($temporary)), 503);
                abort_unless($disk->move($temporary, $path) || $disk->exists($path), 503);
            } finally {
                $disk->delete($temporary);
            }
        }

        return response()->json(['name' => $name, 'sha256' => $sha256, 'bytes' => $disk->size($path)]);
    }

    public function download(string $id, string $edition, string $language, string $name, string $sha256)
    {
        $prefix = $this->prefix($id, $edition, $language);
        abort_unless($this->validFile($name, $sha256), 404);
        $disk = Storage::disk('local');
        $path = "$prefix/$name/$sha256";
        // A studio migration can retrieve the current edition by its exact catalog checksum.
        if ($name === 'book.pdf' && !$disk->exists($path)) {
            $book = Book::whereKey($id)->where('origin', 'CATALOG')->where('status','PUBLISHED')
                ->whereNull('user_publisher_id')->where('edition_number',(int)$edition)->firstOrFail();
            $code = Languages::normalize($language);
            $asset = $code === $book->language
                ? \App\Models\BookAsset::where('book_id',$id)->where('kind','PDF')->where('active',true)->first()
                : \App\Models\BookEdition::where('book_id',$id)->where('language',$code)->first();
            abort_unless($asset && $asset->storage_key && hash_equals((string)$asset->sha256,$sha256),404);
            $file = app(\App\Services\Storage\StorageService::class)->path($asset->storage_key);
            abort_unless(is_file($file) && hash_file('sha256',$file)===$sha256,404);
            return response()->download($file,'book.pdf',['Cache-Control'=>'private, no-store']);
        }
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $name, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function prefix(string $id, string $edition, string $language): string
    {
        $code = Languages::normalize($language);
        abort_unless(Str::isUuid($id) && $code !== null && preg_match('/^(0|[1-9][0-9]{0,4})$/D', $edition), 404);
        $book = Book::whereKey($id)->where('origin', 'CATALOG')->firstOrFail(['id']);
        abort_unless(DB::table('versions')->where('number', (int) $edition)->exists(), 404);

        return "studio-files/{$book->id}/$edition/$code";
    }

    private function validFile(string $name, string $sha256): bool
    {
        return in_array($name, self::NAMES, true) && preg_match('/^[a-f0-9]{64}$/D', $sha256) === 1;
    }
}
