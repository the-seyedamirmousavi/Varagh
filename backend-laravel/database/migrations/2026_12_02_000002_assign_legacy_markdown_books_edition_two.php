<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BOOKS = [
        '01a1927f-e1c3-73a9-978f-5740df439c07',
        '01a1a037-6574-7394-86b6-a0a85598c8ca',
        '01a1a043-6496-73a9-9521-844b2151198e',
        '01a1a051-002a-70a7-b351-b6a5ecc0ac89',
        '01a1a089-3ad5-71e0-9072-6aae0f897eee',
        '01a1a0cf-fd76-714d-bbb3-fab8c09e3fc9',
        '01a1a1f9-e8aa-7344-9c8f-ee43834eb1b2',
        '01a1a21a-b9a4-7243-85fc-7b168c5a1e7b',
        '01a1a21c-4037-7170-99a6-ae086edebbb0',
        '01a1a488-d77c-7270-b021-9b31ae28ef98',
        '01a1a4b1-050a-73e9-b381-969932b1e32e',
        '01a1a4b2-4374-73e6-8be7-5f5e964ea7a0',
        '01a1a4bb-a307-73f1-8c08-04678525340b',
        '01a1a4ca-5699-72fb-8872-aaba13ee3260',
        '01a1a4cb-d817-7202-bd80-b8ffa65070f9',
        '01a1a4d1-f595-7142-8c89-f6933fb594de',
        '01a1a4d3-5d08-7048-9252-50c063922389',
        '01a1a4e1-0be2-7257-8d77-9a64fc7a619c',
        '01a1a5e4-ce33-724e-a2fd-f40c1eeb9cdd',
        '01a1a5e7-4a26-73d7-b674-f51809ae148b',
        '01a1a5e8-7657-71d2-9890-8f4c0b48d40b',
        '01a1a5e9-f5dd-723a-ae2a-ba5e55aa9950',
        '01a1a5f6-379b-71ff-82e0-57fb3f75567f',
        '01a1b1c1-2fa2-7391-b298-a7ff389fb9cc',
        '01a1b292-d9ad-72a6-9d41-72cb6ec400e1',
        '01a1b294-6511-70d6-9a20-e3c0d8e367ae',
        '01a1b636-01ce-71ce-a5f4-5c25dc1b7798',
        '01a1c1a5-8915-7234-aaed-0c7258388096',
        '01a1c382-dd79-72ce-93f9-b6af179b21e9',
        '01a1c384-fae7-73b7-a75e-1bb8308401ae',
        '01a1c5fa-a7ba-7138-853a-e8cf4f4acecf',
        '01a1c640-3481-7112-a648-ad912cb957a0',
    ];

    public function up(): void
    {
        // This correction targets an existing production inventory.
        if (app()->environment('local') || (app()->environment('testing') && ! DB::table('books')->exists())) {
            return;
        }
        DB::transaction(function (): void {
            $books = DB::table('books')->where('origin', 'CATALOG')->where('status', 'PUBLISHED')
                ->whereIn('id', self::BOOKS);
            $rows = (clone $books)->lockForUpdate()->get(['id', 'edition_number']);
            if ($rows->count() !== count(self::BOOKS)
                || $rows->contains(fn ($row) => ! in_array((int) $row->edition_number, [1, 2], true))) {
                throw new RuntimeException('Unexpected inventory or edition for the legacy Markdown books.');
            }
            $books->where('edition_number', 1)->update(['edition_number' => 2, 'updated_at' => now()]);
        }, 3);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore edition metadata using a reviewed forward migration.');
    }
};
