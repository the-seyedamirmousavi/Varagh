<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('books', 'listed_on_demand')) {
            Schema::table('books', fn (Blueprint $t) => $t->boolean('listed_on_demand')->default(false));
        }
        DB::table('books')->where('origin', 'CATALOG')->where('status', 'DRAFT')->where('edition_number', 0)
            ->whereNull('user_publisher_id')->where('gutenberg_id', '>', 0)->whereRaw("TRIM(title) <> ''")
            ->where('has_pdf', false)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('book_editions')
                ->whereColumn('book_editions.book_id', 'books.id')->whereNotNull('storage_key'))
            ->update(['status' => 'PUBLISHED', 'listed_on_demand' => true]);
    }

    public function down(): void
    {
        DB::table('books')->where('listed_on_demand', true)->where('edition_number', 0)
            ->where('status', 'PUBLISHED')->where('has_pdf', false)->update(['status' => 'DRAFT']);
        Schema::table('books', fn (Blueprint $t) => $t->dropColumn('listed_on_demand'));
    }
};
