<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** A book in several languages: the original PDF plus editions; owning the book gives every language. */
class EditionsTest extends TestCase
{
    private function uploadEdition(Session $admin, string $bookId, string $language, string $bytes, ?string $title = null): \Illuminate\Testing\TestResponse
    {
        return $this->post("/v1/admin/books/{$bookId}/editions",
            array_filter(['language' => $language, 'title' => $title, 'file' => self::file('edition.pdf', $bytes)]),
            $this->h($admin, ['Accept' => 'application/json']));
    }

    public function test_the_store_lists_every_language_and_the_owner_downloads_the_one_they_pick(): void
    {
        $admin = $this->registerAdmin();
        $original = self::samplePdf(3000);
        $english = self::samplePdf(3500);
        $book = $this->publishedBook($admin, self::unique('صد سال'), 5000, $original, 0)['id'];
        $view = $this->uploadEdition($admin, $book, 'EN', $english, 'One Hundred Years of Solitude')->assertOk()->json();
        $this->getJson("/v1/books/$book")->assertOk()
            ->assertJsonPath('title', \App\Models\Book::findOrFail($book)->title);
        $this->getJson("/v2/books/$book")->assertOk()
            ->assertJsonPath('title.en', 'One Hundred Years of Solitude')
            ->assertJsonPath('title.fa', \App\Models\Book::findOrFail($book)->title);
        $this->assertSame('en', $view['editions'][0]['language']);
        $this->assertSame(3500, $view['editions'][0]['sizeBytes']);

        // Everyone sees which languages exist; only those who may download see the checksums.
        $detail = $this->getJson("/v1/books/$book")->assertOk()->json();
        $this->assertSame(['fa', 'en'], array_column($detail['editions'], 'language'));
        $this->assertTrue($detail['editions'][0]['original']);
        $this->assertSame('One Hundred Years of Solitude', $detail['editions'][1]['title']);
        $this->assertArrayNotHasKey('sha256', $detail['editions'][1]);
        $listed = collect($this->getJson('/v1/books?size=50')->json('items'))->firstWhere('id', $book);
        $this->assertSame(['fa', 'en'], $listed['languages']);

        $reader = $this->register();
        $this->getJson("/v1/books/$book/content?language=en", $this->h($reader))->assertForbidden();
        $this->giveBook($reader, $book);
        $owned = $this->getJson("/v1/books/$book", $this->h($reader))->json('editions');
        $this->assertSame(hash('sha256', $english), $owned[1]['sha256']);
        $this->assertSame(hash('sha256', $original), $owned[0]['sha256']);

        $this->assertSame($english, $this->bodyOf($this->get("/v1/books/$book/content?language=en", $this->h($reader))->assertOk()));
        $this->assertSame($original, $this->bodyOf($this->get("/v1/books/$book/content", $this->h($reader))->assertOk()));
        $this->assertSame($original, $this->bodyOf($this->get("/v1/books/$book/content?language=fa", $this->h($reader))->assertOk()));
        // Resuming works for editions too.
        $part = $this->get("/v1/books/$book/content?language=en", $this->h($reader, ['Range' => 'bytes=10-19']))->assertStatus(206);
        $this->assertSame(substr($english, 10, 10), $this->bodyOf($part));
        $this->getJson("/v1/books/$book/content?language=de", $this->h($reader))->assertNotFound()->assertJsonPath('code', 'EDITION_NOT_FOUND');
        $this->getJson("/v1/books/$book/content?language=not a language", $this->h($reader))->assertNotFound();
    }

    public function test_free_books_give_every_language_without_an_account(): void
    {
        $admin = $this->registerAdmin();
        $arabic = self::samplePdf(2200);
        $book = $this->publishedBook($admin, self::unique('Free'), 0, self::samplePdf(2000), 0)['id'];
        $this->uploadEdition($admin, $book, 'ar', $arabic)->assertOk();

        $editions = $this->getJson("/v1/books/$book")->json('editions');
        $this->assertSame(hash('sha256', $arabic), $editions[1]['sha256']);
        $this->assertSame($arabic, $this->bodyOf($this->get("/v1/books/$book/content?language=ar")->assertOk()));
    }

    public function test_editions_are_validated_replaced_and_removed_with_their_files(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Ed'), 1000, self::samplePdf(1000), 0)['id'];

        $this->uploadEdition($admin, $book, 'fa', self::samplePdf(1000))->assertStatus(409)->assertJsonPath('code', 'EDITION_IS_ORIGINAL');
        $this->uploadEdition($admin, $book, 'english!', self::samplePdf(1000))->assertStatus(422)->assertJsonPath('code', 'INVALID_LANGUAGE');
        $this->uploadEdition($admin, $book, 'en', 'not a pdf at all')->assertStatus(422)->assertJsonPath('code', 'INVALID_FILE_TYPE');

        $this->uploadEdition($admin, $book, 'en', self::samplePdf(1000))->assertOk();
        $second = self::samplePdf(1500);
        $view = $this->uploadEdition($admin, $book, 'en', $second)->assertOk()->json();
        $this->assertSame(2, $view['editions'][0]['version']);
        $this->assertSame(1, DB::table('book_editions')->where('book_id', $book)->count());
        // the replaced file is gone: one main PDF and one English edition
        $this->assertCount(2, glob($this->storageRoot.'/pdf/*'));
        $this->uploadEdition($admin, $book, 'pt-br', self::samplePdf(1200))->assertOk()->assertJsonPath('editions.1.language', 'pt-BR');

        $this->deleteJson("/v1/admin/books/$book/editions/pt-BR", [], $this->h($admin))->assertOk();
        $this->deleteJson("/v1/admin/books/$book/editions/pt-BR", [], $this->h($admin))->assertNotFound();
        $this->assertCount(2, glob($this->storageRoot.'/pdf/*'));

        // Ordinary readers cannot manage editions.
        $reader = $this->register();
        $this->uploadEdition($reader, $book, 'de', self::samplePdf(1000))->assertForbidden();
    }

    public function test_deleting_a_book_removes_its_editions_and_their_files(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->adminCreateBook($admin, self::unique('Gone'), 0)['id'];
        $this->adminUploadPdf($admin, $book, self::samplePdf(1000));
        $this->uploadEdition($admin, $book, 'en', self::samplePdf(1100))->assertOk();
        $this->deleteJson("/v1/admin/books/$book", [], $this->h($admin))->assertNoContent();
        $this->assertSame(0, DB::table('book_editions')->count());
        $this->assertCount(0, glob($this->storageRoot.'/pdf/*'));
    }

    public function test_the_panel_adds_and_removes_an_edition(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));
        $book = $this->adminCreateBook($admin, self::unique('Panel'), 0)['id'];

        $this->get(route('panel.books.edit', $book))->assertOk()->assertSee('زبان‌های دیگر این کتاب');
        $this->post(route('panel.books.editions', $book), [
            'language' => 'other', 'language_other' => 'de', 'title' => 'Hundert Jahre', 'file' => self::file('de.pdf', self::samplePdf(1300)),
        ])->assertRedirect()->assertSessionHas('ok');
        $this->get(route('panel.books.edit', $book))->assertSee('Hundert Jahre')->assertSee('آلمانی');
        $this->post(route('panel.books.editions.remove', [$book, 'de']))->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(0, DB::table('book_editions')->where('book_id', $book)->count());
    }

    public function test_localized_cover_and_metadata_with_persian_fallback(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Cover'), 0, self::samplePdf(2000), 0)['id'];
        $headers = $this->h($admin, ['Accept' => 'application/json']);
        $persian = self::samplePng();
        $english = $persian . "edition";
        $this->post("/v1/admin/books/$book/cover", ['file' => self::file('fa.png', $persian)], $headers)->assertOk();
        $this->assertSame($persian, $this->bodyOf($this->get("/v1/books/$book/cover?language=en")->assertOk()));
        $this->post("/v1/admin/books/$book/cover", [
            'language' => 'en', 'file' => self::file('en.png', $english),
        ], $headers)->assertOk();
        $this->assertSame($english, $this->bodyOf($this->get("/v1/books/$book/cover?language=en")->assertOk()));
        $this->getJson("/v1/books/$book/content?language=en")->assertNotFound();
        $this->getJson("/v1/books/$book")->assertOk()->assertJsonCount(1, 'editions');
        $this->post("/v1/admin/books/$book/editions", [
            'language' => 'en', 'title' => 'English title', 'author' => 'English author',
            'description' => 'English description', 'file' => self::file('en.pdf', self::samplePdf(1200)),
        ], $headers)->assertOk();

        $this->getJson("/v1/books/$book")->assertOk()
            ->assertJsonPath('editions.1.title', 'English title')
            ->assertJsonPath('editions.1.author', 'English author')
            ->assertJsonPath('editions.1.description', 'English description')
            ->assertJsonPath('editions.1.coverUrl', \App\Support\PublicUrls::editionCover($book, 'en', hash('sha256', $english)));
        $this->assertSame($english, $this->bodyOf($this->get("/v1/books/$book/cover?language=en")->assertOk()));
        $this->assertSame($persian, $this->bodyOf($this->get("/v1/books/$book/cover")->assertOk()));
        $this->deleteJson("/v1/admin/books/$book/editions/en", [], $this->h($admin))->assertOk();
        $this->assertCount(1, glob($this->storageRoot.'/cover/*'));
    }
}
