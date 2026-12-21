<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('book_preparation_requests', function (Blueprint $table) {
            $table->boolean('from_edition_zero')->default(false);
        });
        Schema::table('books', function (Blueprint $table) {
            $table->dateTime('gold_only_until', 6)->nullable();
        });
        DB::table('book_preparation_requests')->whereNull('completed_at')
            ->whereIn('entry_id', DB::table('library_entries as e')->join('books as b', 'b.id', '=', 'e.book_id')
                ->where('b.origin', 'CATALOG')->whereNull('b.user_publisher_id')->where('b.edition_number', 0)->select('e.id'))
            ->update(['from_edition_zero' => true]);
        DB::table('books')->where('origin', 'CATALOG')->whereNull('user_publisher_id')->where('edition_number', 0)
            ->where('access', '!=', 'GOLD')->update(['access' => 'GOLD']);
    }

    public function down(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn('gold_only_until'));
        Schema::table('book_preparation_requests', fn (Blueprint $table) => $table->dropColumn('from_edition_zero'));
    }
};
