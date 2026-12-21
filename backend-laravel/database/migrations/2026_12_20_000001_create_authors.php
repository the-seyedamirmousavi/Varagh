<?php

use App\Models\Author;
use App\Services\Catalog\LocalizedBookPresenter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('authors')) Schema::create('authors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name_key', 64)->unique();
            $table->string('name', 200);
        });
        if (! Schema::hasTable('author_aliases')) Schema::create('author_aliases', function (Blueprint $table) {
            $table->foreignUuid('author_id')->constrained()->cascadeOnDelete();
            $table->string('name_key', 64)->index();
            $table->primary(['author_id', 'name_key']);
        });
        if (! Schema::hasColumn('books', 'author_id') && DB::getDriverName() === 'sqlite') {
            // Rebuilding books through the schema builder loses expression indexes in SQLite.
            DB::statement('ALTER TABLE books ADD COLUMN author_id varchar REFERENCES authors(id) ON DELETE SET NULL');
            DB::statement('CREATE INDEX books_author_id_index ON books (author_id)');
        } elseif (! Schema::hasColumn('books', 'author_id')) {
            Schema::table('books', function (Blueprint $table) {
                $table->foreignUuid('author_id')->nullable()->index()->constrained()->nullOnDelete();
            });
        }
        DB::table('books')->whereNotNull('author')->whereNull('author_id')->select('id', 'author', 'studio_process_signatures')
            ->chunkById(250, function ($books) {
                $authors = $links = $aliases = [];
                foreach ($books as $book) {
                    $key = Author::identityKey($book->author);
                    if ($key === null) continue;
                    $authors[$key] ??= ['id' => (string) Str::uuid(), 'name_key' => $key, 'name' => Author::primaryName($book->author)];
                    $links[$book->id] = $key;
                    $receipts = json_decode($book->studio_process_signatures ?? '[]', true) ?? [];
                    $localized = LocalizedBookPresenter::persianAuthor($book->author, $receipts);
                    if ($localized) $aliases[$key][hash('sha256', Author::nameKey($localized))] = true;
                }
                if ($links === []) return;
                DB::transaction(function () use ($authors, $links, $aliases) {
                    DB::table('authors')->insertOrIgnore(array_values($authors));
                    $ids = DB::table('authors')->whereIn('name_key', array_keys($authors))->pluck('id', 'name_key');
                    $rows = [];
                    foreach ($aliases as $key => $names) {
                        foreach ($names as $name => $_) $rows[] = ['author_id' => $ids[$key], 'name_key' => $name];
                    }
                    if ($rows !== []) DB::table('author_aliases')->insertOrIgnore($rows);
                    $bindings = [];
                    foreach ($links as $bookId => $key) array_push($bindings, $bookId, $ids[$key]);
                    $cases = str_repeat(' WHEN ? THEN ?', count($links));
                    $placeholders = implode(',', array_fill(0, count($links), '?'));
                    DB::update("UPDATE books SET author_id = CASE id $cases END WHERE author_id IS NULL AND id IN ($placeholders)",
                        [...$bindings, ...array_keys($links)]);
                });
            });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX books_author_id_index');
            DB::statement('ALTER TABLE books DROP COLUMN author_id');
        } else {
            Schema::table('books', fn (Blueprint $table) => $table->dropConstrainedForeignId('author_id'));
        }
        Schema::dropIfExists('author_aliases');
        Schema::dropIfExists('authors');
    }
};
