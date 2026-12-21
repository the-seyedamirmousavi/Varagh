<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('book_preparation_releases', function (Blueprint $table) {
            $table->foreignUuid('book_id')->constrained('books')->cascadeOnDelete();
            $table->string('language', 16);
            $table->dateTime('completed_at', 6);
            $table->primary(['book_id', 'language']);
        });
        DB::table('book_preparation_releases')->insertUsing(
            ['book_id', 'language', 'completed_at'],
            DB::table('book_preparation_requests as r')->join('library_entries as e', 'e.id', '=', 'r.entry_id')
                ->whereNotNull('r.completed_at')->groupBy('e.book_id', 'r.language')
                ->select('e.book_id', 'r.language')->selectRaw('MAX(r.completed_at)'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('book_preparation_releases');
    }
};
