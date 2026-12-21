<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Services\Catalog\GutenbergManager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GutenbergManagerTest extends TestCase
{
    public function test_it_lists_edition_zero_books_without_replacing_existing_books(): void
    {
        $book = new Book(['origin' => 'CATALOG', 'title' => 'Existing', 'author' => 'Author', 'status' => 'PUBLISHED']);
        $book->refreshNormalizedKey();
        $book->save();

        $manager = app(GutenbergManager::class);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "Text#,Title,Authors,Type,Language\n1,Existing,Author,Text,en\n2,New,Author,Text,en\n");
        rewind($stream);
        $this->assertSame(0, $manager->import($stream, 0, 1));
        $offset = ftell($stream);
        rewind($stream);
        $this->assertSame(1, $manager->import($stream, $offset, 1));
        ftruncate($stream, 0);
        rewind($stream);
        fwrite($stream, "Text#,Title,Authors,Type,Language\n2,Updated,Author,Text,en\n");
        rewind($stream);
        $this->assertSame(0, $manager->import($stream));
        fclose($stream);

        $this->assertDatabaseCount('gutenberg_catalog', 0);
        $this->assertSame(['en' => 'New'], json_decode(DB::table('books')->where('gutenberg_id', 2)->value('titles'), true));
        $this->assertDatabaseHas('books', ['gutenberg_id' => 2, 'title' => 'New', 'edition_number' => 0, 'status' => 'PUBLISHED', 'listed_on_demand' => true, 'has_pdf' => false]);
        $this->assertSame(2, DB::table('books')->count());
        $this->assertDatabaseHas('books', ['id' => $book->id, 'title' => 'Existing', 'status' => 'PUBLISHED']);
        $this->assertDatabaseHas('versions', ['number' => 0, 'name' => 'ویرایش صفر']);
    }

    public function test_it_preserves_source_languages_without_fabricating_translated_titles(): void
    {
        $legacy = Book::create([
            'gutenberg_id' => 417,
            'origin' => 'CATALOG',
            'title' => 'Existing bilingual record',
            'status' => 'DRAFT',
            'edition_number' => 0,
            'language' => 'und',
            'normalized_key' => 'existing bilingual record|',
        ]);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "Text#,Title,Authors,Type,Language\n417,CSV title,Author,Text,de; en\n1981,The right to read,Author,Text,en; fr\n");
        rewind($stream);
        $manager = app(GutenbergManager::class);
        $this->assertSame(1, $manager->import($stream));
        rewind($stream);
        $this->assertSame(0, $manager->import($stream));
        fclose($stream);

        $legacy->refresh();
        $this->assertSame(['de', 'en'], $legacy->source_languages);
        $this->assertSame('de', $legacy->language);
        $this->assertSame(['de' => 'Existing bilingual record'], $legacy->localizedTitles());
        $book = Book::where('gutenberg_id', 1981)->firstOrFail();
        $this->assertSame(['en', 'fr'], $book->source_languages);
        $this->assertSame(['en' => 'The right to read'], $book->localizedTitles());
    }
}
