<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('public_book_highlights')) {
            Schema::create('public_book_highlights', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('book_id');
                $table->uuid('user_id');
                $table->uuid('parent_id')->nullable();
                $table->string('edition_hash', 64);
                $table->unsignedInteger('page');
                $table->text('body');
                $table->json('rects')->nullable();
                $table->timestamp('created_at');
            });
        }

        $tableName = 'public_book_highlights';
        foreach ([
            'ix_public_highlights_page' => ['book_id', 'edition_hash', 'page', 'created_at'],
            'ix_public_highlights_user' => ['user_id', 'created_at'],
        ] as $name => $columns) {
            if (! Schema::hasIndex($tableName, $columns)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
        $foreignColumns = array_column(Schema::getForeignKeys($tableName), 'columns');
        foreach (['book_id' => 'books', 'user_id' => 'users', 'parent_id' => $tableName] as $column => $target) {
            if (! in_array([$column], $foreignColumns, true)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->foreign($column)
                    ->references('id')->on($target)->cascadeOnDelete());
            }
        }
    }

    public function down(): void { Schema::dropIfExists('public_book_highlights'); }
};
