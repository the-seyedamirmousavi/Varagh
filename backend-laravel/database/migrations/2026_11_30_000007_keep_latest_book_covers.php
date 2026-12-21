<?php

use App\Services\Storage\StorageService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $storage = app(StorageService::class);
        DB::table('books')->select('id')->whereExists(function ($query) {
            $query->selectRaw('1')->from('book_assets')->whereColumn('book_assets.book_id', 'books.id')->where('kind', 'COVER');
        })->chunkById(100, function ($books) use ($storage) {
            foreach ($books as $book) {
                DB::transaction(function () use ($book, $storage) {
                    $current = DB::table('books')->where('id', $book->id)->lockForUpdate()->first();
                    if ($current === null) {
                        return;
                    }

                    $covers = DB::table('book_assets')->where('book_id', $book->id)->where('kind', 'COVER');
                    $latest = (clone $covers)->orderByDesc('created_at')->orderByDesc('version')->orderByDesc('active')->first();
                    if ($latest === null || ! $this->exists($storage, $latest->storage_key)) {
                        return;
                    }

                    (clone $covers)->where('id', '<>', $latest->id)->where('active', true)->update(['active' => false]);
                    (clone $covers)->where('id', $latest->id)->update(['active' => true]);
                    DB::table('books')->where('id', $book->id)->update(['has_cover' => true]);
                });

                $this->removeOlderCovers($book->id, $storage);
            }
        });
    }

    private function removeOlderCovers(string $bookId, StorageService $storage): void
    {
        DB::transaction(function () use ($bookId, $storage) {
            if (DB::table('books')->where('id', $bookId)->lockForUpdate()->first() === null) {
                return;
            }
            $covers = DB::table('book_assets')->where('book_id', $bookId)->where('kind', 'COVER');
            $latest = (clone $covers)->orderByDesc('created_at')->orderByDesc('version')->orderByDesc('active')->first();
            if ($latest === null || ! $latest->active || ! $this->exists($storage, $latest->storage_key)) {
                return;
            }

            foreach ((clone $covers)->where('active', false)->get() as $old) {
                if (! str_starts_with($old->storage_key, 'cover/')) {
                    continue;
                }
                $shared = DB::table('book_assets')->where('storage_key', $old->storage_key)->where('id', '<>', $old->id)->exists();
                if ($shared) {
                    continue;
                }
                $storage->delete($old->storage_key);
                if (! $this->exists($storage, $old->storage_key)) {
                    DB::table('book_assets')->where('id', $old->id)->delete();
                }
            }
        });
    }

    private function exists(StorageService $storage, string $key): bool
    {
        try {
            $storage->path($key);

            return true;
        } catch (RuntimeException|InvalidArgumentException) {
            return false;
        }
    }

    public function down(): void
    {
        // Deleted cover files cannot be restored by a schema rollback.
    }
};