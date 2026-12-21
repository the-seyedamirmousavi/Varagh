<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Anonymous browsing, visibility of unpublished books, formats per book, paging, search, authors. */
class CatalogTest extends TestCase
{
    public function test_edition_sort_is_applied_before_pagination_with_or_without_a_genre(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('EditionOrder');
        $older = $this->publishedBook($admin, "$tag Older edition", 'FREE', self::samplePdf(200), 0)['id'];
        $newer = $this->publishedBook($admin, "$tag Latest edition", 'GOLD', self::samplePdf(200), 0)['id'];
        $raw = $this->publishedBook($admin, "$tag Raw edition", 'FREE', self::samplePdf(200), 0)['id'];
        \Illuminate\Support\Facades\DB::table('books')->where('id', $older)->update(['edition_number' => 1, 'sort_order' => 1]);
        \Illuminate\Support\Facades\DB::table('books')->where('id', $newer)->update(['edition_number' => 4]);
        \Illuminate\Support\Facades\DB::table('books')->where('id', $raw)->update(['edition_number' => 0, 'sort_order' => 0]);
        $category = \App\Models\Category::create(['slug' => 'edition-order', 'name_fa' => 'آزمون', 'name_en' => 'Test']);
        \App\Models\Book::findOrFail($older)->categories()->attach($category->id);
        \App\Models\Book::findOrFail($newer)->categories()->attach($category->id);
        \App\Models\Book::findOrFail($raw)->categories()->attach($category->id);

        foreach (['', '&category=edition-order'] as $genre) {
            $url = "/v1/books?q=$tag&sort=EDITION_DESC&size=1$genre";
            $this->getJson($url)->assertOk()->assertJsonPath('items.0.id', $newer);
            $this->getJson($url.'&page=1')->assertOk()->assertJsonPath('items.0.id', $older);
            $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('items.0.id', $raw);
            $this->getJson("/v1/books?q=$tag$genre")->assertOk()
                ->assertJsonPath('items.0.id', $newer)->assertJsonPath('items.2.id', $raw);
        }
    }

    private function titles(array $page): array
    {
        return array_column($page['items'], 'title');
    }

    public function test_imported_genre_ranks_books_using_the_readers_sessions(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $romance = $this->publishedBook($admin, 'Romance sample', 'FREE', self::samplePdf(2048), 0);
        $other = $this->publishedBook($admin, 'History sample', 'FREE', self::samplePdf(2048), 0);
        \Illuminate\Support\Facades\DB::table('books')->where('id', $romance['id'])->update(['gutenberg_id' => 135]);
        $token = app(\App\Services\Developer\DeveloperTokenService::class)->create($admin->userId, 'genre sync', null)['token'];
        $this->postJson('/v1/publish/studio-gutenberg-categories', [
            'shelves' => [['slug' => 'pg-romance', 'fa' => 'عاشقانه', 'en' => 'Romance']],
            'books' => [['id' => 135, 'shelves' => [0]]],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('newAssignments', 1);
        $this->getJson('/v1/books?category=missing,pg-romance')->assertOk()->assertJsonPath('items.0.id', $romance['id']);
        $this->getJson('/v1/books?q='.urlencode('عاشقانه'))->assertOk()->assertJsonFragment(['id' => $romance['id']]);
        $this->getJson('/v1/books?category=pg-romance')->assertOk()->assertJsonPath('items.0.id', $romance['id']);

        \Illuminate\Support\Facades\DB::table('reading_sessions')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $reader->userId, 'book_id' => $romance['id'],
            'started_at' => now()->subMinutes(10), 'ended_at' => now(), 'pages_read' => 5,
        ]);
        $this->getJson('/v1/books', $this->h($reader))->assertOk()->assertJsonPath('items.0.id', $romance['id']);
        $this->getJson('/v1/books?sort=TITLE', $this->h($reader))->assertOk()->assertJsonPath('items.0.id', $other['id']);
        $this->assertDatabaseHas('user_banner_preferences', ['user_id' => $reader->userId]);
    }

    public function test_anonymous_users_browse_published_books_only(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('Zq');
        $published = $this->publishedBook($admin, "$tag Published", 'GOLD', self::samplePdf(2048), 0);
        $draft = $this->adminCreateBook($admin, "$tag Draft", 10000);
        $this->adminUploadPdf($admin, $draft['id'], self::samplePdf(2048)); // has content but is not published

        $page = $this->getJson('/v1/books?q='.$tag)->assertOk()->json();
        $this->assertSame(["$tag Published"], $this->titles($page));
        $this->assertSame(1, $page['totalItems']);
        $this->assertSame('GOLD', $page['items'][0]['access']);
        $this->assertArrayNotHasKey('owned', $page['items'][0], 'anonymous callers get no ownership flag');

        $this->getJson('/v1/books/'.$published['id'])->assertOk()->assertJsonPath('title', "$tag Published");
    }

    public function test_unpublished_books_are_invisible_everywhere_to_ordinary_users(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $tag = self::unique('Hid');
        $id = $this->adminCreateBook($admin, $tag, 10000)['id'];
        $this->adminUploadPdf($admin, $id, self::samplePdf(2048));
        $this->post("/v1/admin/books/$id/cover", ['file' => self::file('c.png', self::samplePng())], $this->h($admin, ['Accept' => 'application/json']))->assertOk();

        $this->getJson("/v1/books/$id")->assertNotFound();
        $this->getJson("/v1/books/$id/cover")->assertNotFound();
        $this->getJson("/v1/books/$id/access", $this->h($reader))->assertNotFound();
        $this->getJson("/v1/books/$id/content", $this->h($reader))->assertNotFound();
        $this->assertSame([], $this->titles($this->getJson('/v1/books?q='.$tag)->json()));
        $this->assertSame([], $this->getJson('/v1/books/search?q='.$tag)->json());

        // The admin still sees it, and unpublishing a published book hides it again.
        $this->getJson("/v1/admin/books/$id", $this->h($admin))->assertOk();
        $this->adminPublish($admin, $id);
        $this->getJson("/v1/books/$id")->assertOk();
        $this->postJson("/v1/admin/books/$id/unpublish", [], $this->h($admin))->assertOk();
        $this->getJson("/v1/books/$id")->assertNotFound();
    }

    public function test_formats_are_configured_independently_per_book(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('Fmt');
        $pdfOnly = $this->publishedBook($admin, "$tag pdf", 1000, self::samplePdf(1024), 0);
        $audioOnly = $this->publishedBook($admin, "$tag audio", 1000, null, 2);
        $both = $this->publishedBook($admin, "$tag both", 1000, self::samplePdf(1024), 1);

        $this->assertTrue($pdfOnly['hasPdf']);
        $this->assertFalse($pdfOnly['audiobookAvailable']);
        $this->assertFalse($audioOnly['hasPdf']);
        $this->assertTrue($audioOnly['audiobookAvailable']);
        $this->assertSame(60000 + 120000, $audioOnly['audioTotalDurationMs']);

        $names = fn (string $format) => $this->titles($this->getJson("/v1/books?q=$tag&format=$format")->json());
        $this->assertEqualsCanonicalizing(["$tag pdf", "$tag both"], $names('PDF'));
        $this->assertEqualsCanonicalizing(["$tag audio", "$tag both"], $names('audio'));
        $this->assertSame(["$tag both"], $names('BOTH'));

        $detail = $this->getJson('/v1/books/'.$both['id'])->json();
        $this->assertTrue($detail['hasPdf']);
        $this->assertTrue($detail['hasAudiobook']);
        $this->assertSame(1, $detail['audioTrackCount']);

        // Switching the audiobook off hides it from the public view without deleting the tracks.
        $this->adminEnableAudiobook($admin, $both['id'], false);
        $detail = $this->getJson('/v1/books/'.$both['id'])->json();
        $this->assertFalse($detail['hasAudiobook']);
        $this->assertSame(0, $detail['audioTrackCount']);
    }

    public function test_pagination_sorting_and_validation(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('Pg');
        for ($i = 3; $i >= 1; $i--) {
            $this->publishedBook($admin, "$tag book $i", 1000 * $i, self::samplePdf(512), 0);
        }
        $first = $this->getJson("/v1/books?q=$tag&size=2&sort=title")->json();
        $this->assertSame(["$tag book 1", "$tag book 2"], $this->titles($first));
        $this->assertSame(2, $first['totalPages']);
        $second = $this->getJson("/v1/books?q=$tag&size=2&page=1&sort=TITLE")->json();
        $this->assertSame(["$tag book 3"], $this->titles($second));

        // size is capped, % and _ in the query are literals, bad enums are rejected cleanly.
        $this->assertSame(50, $this->getJson('/v1/books?size=100000')->json('size'));
        $this->assertSame([], $this->titles($this->getJson('/v1/books?q=%25')->json()));
        $this->getJson('/v1/books?format=hologram')->assertStatus(422)->assertJsonPath('code', 'INVALID_FORMAT');
        $this->getJson('/v1/books/not-a-uuid')->assertNotFound();
    }

    public function test_metadata_search_for_the_library_flow(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('Srch');
        $this->publishedBook($admin, "$tag findable", 1000, self::samplePdf(512), 0);
        $hits = $this->getJson('/v1/books/search?q='.$tag)->assertOk()->json();
        $this->assertCount(1, $hits);
        $this->assertSame("$tag findable", $hits[0]['title']);
        $this->getJson('/v1/books/search?q=a')->assertStatus(422);
    }

    public function test_owned_flag_appears_for_signed_in_readers(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $tag = self::unique('Own');
        $id = $this->publishedBook($admin, $tag, 1000, self::samplePdf(512), 0)['id'];
        $this->assertFalse($this->getJson("/v1/books/$id", $this->h($reader))->json('owned'));
        $this->giveBook($reader, $id);
        $this->assertTrue($this->getJson("/v1/books/$id", $this->h($reader))->json('owned'));
        $this->assertTrue($this->getJson("/v1/books?q=$tag", $this->h($reader))->json('items.0.owned'));
    }

    public function test_authors_list_and_author_filter(): void
    {
        $admin = $this->registerAdmin();
        $tag = self::unique('Au');
        $author = "Writer $tag";
        for ($i = 1; $i <= 2; $i++) {
            $id = $this->adminCreateBook($admin, "$tag title $i", 1000)['id'];
            $this->putJson("/v1/admin/books/$id", ['title' => "$tag title $i", 'author' => $author, 'access' => 'GOLD'], $this->h($admin))->assertOk();
            $this->adminUploadPdf($admin, $id, self::samplePdf(512));
            $this->adminPublish($admin, $id);
        }
        // An unpublished book's author must not leak into the list.
        $hidden = "Hidden $tag";
        $draft = $this->adminCreateBook($admin, "$tag draft", 1000)['id'];
        $this->putJson("/v1/admin/books/$draft", ['title' => "$tag draft", 'author' => $hidden, 'access' => 'GOLD'], $this->h($admin))->assertOk();

        $authors = $this->getJson('/v1/books/authors')->assertOk()->json();
        $names = array_column($authors, 'name');
        $this->assertContains($author, $names);
        $this->assertNotContains($hidden, $names);
        $this->assertSame(2, $authors[array_search($author, $names, true)]['bookCount']);

        $page = $this->getJson('/v1/books?author='.rawurlencode(strtoupper($author)))->json();
        $this->assertEqualsCanonicalizing(["$tag title 1", "$tag title 2"], $this->titles($page));
        $this->assertSame([], $this->getJson('/v1/books?author='.rawurlencode("Nobody $tag"))->json('items'));
    }
}
