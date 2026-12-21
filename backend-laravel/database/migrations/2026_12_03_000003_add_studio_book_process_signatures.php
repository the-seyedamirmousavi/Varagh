<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $definition = DB::table('sqlite_master')->where('type', 'index')
                ->where('name', 'ux_book_assets_active')->value('sql');
            if ($definition === null || ! preg_match('/\bwhere\b/i', $definition)) {
                // Older SQLite table rebuilds for wider storage keys may have dropped the predicate.
                DB::statement('drop index if exists ux_book_assets_active');
                \App\Support\Sql::uniqueWhere('book_assets', 'ux_book_assets_active', ['book_id', 'kind'], 'active');
            }
        }
        Schema::table('books', function (Blueprint $table) {
            $table->json('studio_process_signatures')->nullable();
            $table->json('localized_descriptions')->nullable();
        });
        Schema::table('studio_book_work', function (Blueprint $table) {
            $table->unsignedSmallInteger('preparation_worker')->nullable();
            $table->timestamp('metadata_completed_at')->nullable();
            $table->json('preparation_progress')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) => $table->dropColumn(['preparation_worker', 'preparation_progress', 'metadata_completed_at']));
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn(['studio_process_signatures', 'localized_descriptions']));
    }
};
