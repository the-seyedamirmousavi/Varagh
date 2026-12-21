<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BOOKS = [
        79961, 79962, 79964, 79967, 79969, 79971, 79975, 79977, 79979, 79980,
        79982, 79983, 79985, 79989, 79990, 79991, 79993, 79995, 79996, 80001,
    ];

    public function up(): void
    {
        // This correction targets an existing production inventory.
        if (app()->environment('local') || (app()->environment('testing') && ! DB::table('books')->exists())) {
            return;
        }
        DB::transaction(function (): void {
            $books = DB::table('books')->where('origin', 'CATALOG')->where('status', 'PUBLISHED')
                ->where('has_pdf', true)->whereIn('gutenberg_id', self::BOOKS);
            $rows = (clone $books)->lockForUpdate()->get(['id', 'edition_number']);
            if ($rows->count() !== count(self::BOOKS)
                || $rows->contains(fn ($row) => ! in_array((int) $row->edition_number, [1, 3], true))) {
                throw new RuntimeException('Unexpected inventory or edition for the selected books.');
            }
            if (! DB::table('versions')->where('number', 3)->exists()) {
                $definition = require __DIR__.'/2026_12_01_000001_register_storage_edition.php';
                $definition->up();
            }
            $books->where('edition_number', 1)->update(['edition_number' => 3, 'updated_at' => now()]);
        }, 3);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore edition metadata using a reviewed forward migration.');
    }
};
