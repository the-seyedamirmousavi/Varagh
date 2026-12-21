<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Session;
use Tests\TestCase;

/** Banner posters in several languages: every visitor sees the one for their country, told from the IP. */
class PosterTest extends TestCase
{
    private const IRAN = '5.160.0.1';

    private const RUSSIA = '77.88.8.8';

    private const USA = '8.8.8.8';

    private function uploadPoster(Session $admin, string $bookId, string $language, string $bytes): TestResponse
    {
        return $this->post("/v1/admin/books/{$bookId}/posters", ['language' => $language, 'file' => self::file('poster.png', $bytes)],
            $this->h($admin, ['Accept' => 'application/json']));
    }

    public function test_mobile_preview_downloads_smaller_webp_for_cover_and_poster(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP is required to exercise image encoding.');
        }

        config(['varagh.storage.max_cover_bytes' => 1024 * 1024]);
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin, 'Mobile images', 'FREE', self::samplePdf(200), 0)['id'];
        $image = imagecreatetruecolor(1400, 1000);
        imagefilledellipse($image, 700, 500, 1400, 1000, imagecolorallocate($image, 70, 160, 120));
        ob_start();
        imagepng($image);
        $original = ob_get_clean();
        $this->uploadPoster($admin, $id, 'fa', $original)->assertOk();
        $this->post("/v1/admin/books/$id/cover", ['file' => self::file('cover.png', $original)],
            $this->h($admin, ['Accept' => 'application/json']))->assertOk();

        foreach (['cover' => 480, 'posters/fa' => 896] as $route => $width) {
            $url = "/v1/books/$id/$route";
            $full = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
            $preview = $this->get($url.'?preview=1')->assertOk()->assertHeader('Content-Type', 'image/webp');
            $previewBytes = $this->bodyOf($preview);
            $this->assertSame($original, $this->bodyOf($full));
            $this->assertLessThan(strlen($original), strlen($previewBytes));
            $this->assertSame($width, getimagesizefromstring($previewBytes)[0]);
            $this->assertNotSame($full->headers->get('ETag'), $preview->headers->get('ETag'));
            $this->get($url.'?preview=1')->assertHeader('ETag', $preview->headers->get('ETag'));
        }
    }

    private function posterFrom(string $ip, string $bookId, array $headers = []): ?string
    {
        $listed = collect($this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/v1/books?size=50', $headers)->assertOk()->json('items'))
            ->firstWhere('id', $bookId);
        $detail = $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson("/v1/books/{$bookId}", $headers)->assertOk()->json('posterUrl');
        $this->assertSame($listed['posterUrl'] ?? null, $detail);

        return $detail === null ? null : (string) preg_replace('~^.*/posters/([a-z-]+)\?v=\d+$~', '$1', $detail);
    }

    public function test_each_country_sees_the_poster_in_its_own_language(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Poster'), 0, self::samplePdf(2000), 0)['id'];
        $this->assertNull($this->posterFrom(self::IRAN, $book));

        foreach (['fa', 'en', 'RU'] as $language) {
            $this->uploadPoster($admin, $book, $language, self::samplePng().$language)->assertOk();
        }
        $view = $this->getJson("/v1/admin/books/{$book}", $this->h($admin))->assertOk()->json('posters');
        $this->assertEqualsCanonicalizing(['fa', 'en', 'ru'], array_column($view, 'language'));

        $this->assertSame('fa', $this->posterFrom(self::IRAN, $book));
        $this->assertSame('ru', $this->posterFrom(self::RUSSIA, $book));
        $this->assertSame('en', $this->posterFrom(self::USA, $book));
        // a country header from the CDN in front of the server wins over the address
        $this->assertSame('ru', $this->posterFrom(self::USA, $book, ['CF-IPCountry' => 'KZ']));
        $this->assertSame('fa', $this->posterFrom(self::USA, $book, ['CF-IPCountry' => 'AF']));
        // a local address (development) gets the default
        $this->assertSame('en', $this->posterFrom('127.0.0.1', $book));

        // the poster itself is public and cacheable
        $url = $this->withServerVariables(['REMOTE_ADDR' => self::RUSSIA])->getJson("/v1/books/{$book}")->json('posterUrl');
        $this->assertSame(self::samplePng().'RU', $this->bodyOf($this->get(parse_url($url, PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png')));
    }

    public function test_a_missing_language_falls_back_to_english_then_persian(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Fallback'), 0, self::samplePdf(2000), 0)['id'];
        $this->uploadPoster($admin, $book, 'fa', self::samplePng().'fa')->assertOk();
        $this->assertSame('fa', $this->posterFrom(self::RUSSIA, $book));

        $this->uploadPoster($admin, $book, 'en', self::samplePng().'en')->assertOk();
        $this->assertSame('en', $this->posterFrom(self::RUSSIA, $book));
        $this->assertSame('fa', $this->posterFrom(self::IRAN, $book));

        config(['varagh.posters.countries' => ['US' => 'fa']]);
        $this->assertSame('fa', $this->posterFrom(self::USA, $book));
    }

    public function test_replacing_and_removing_a_poster_cleans_up_its_file(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Clean'), 0, self::samplePdf(2000), 0)['id'];
        $this->uploadPoster($admin, $book, 'en', self::samplePng().'one')->assertOk();
        $this->uploadPoster($admin, $book, 'en', self::samplePng().'two')->assertOk();
        $this->assertSame(2, $this->getJson("/v1/admin/books/{$book}", $this->h($admin))->json('posters.0.version'));
        $this->assertCount(1, glob($this->storageRoot.'/poster/*') ?: []);

        $this->uploadPoster($admin, $book, 'en', self::samplePdf(2000))->assertUnprocessable()->assertJsonPath('code', 'INVALID_FILE_TYPE');
        $this->uploadPoster($admin, $book, 'not a language', self::samplePng())->assertUnprocessable()->assertJsonPath('code', 'INVALID_LANGUAGE');

        $this->deleteJson("/v1/admin/books/{$book}/posters/en", [], $this->h($admin))->assertOk();
        $this->assertSame([], glob($this->storageRoot.'/poster/*') ?: []);
        $this->get("/v1/books/{$book}/posters/en")->assertNotFound();
        $this->deleteJson("/v1/admin/books/{$book}/posters/en", [], $this->h($admin))->assertNotFound();
        $this->assertArrayNotHasKey('posterUrl', $this->getJson("/v1/books/{$book}")->json());
    }

    public function test_the_banner_lists_books_with_a_poster_featured_first(): void
    {
        $admin = $this->registerAdmin();
        $plain = $this->publishedBook($admin, self::unique('No poster'), 0, self::samplePdf(2000), 0)['id'];
        $older = $this->publishedBook($admin, self::unique('Featured'), 0, self::samplePdf(2000), 0)['id'];
        $newer = $this->publishedBook($admin, self::unique('Newest'), 0, self::samplePdf(2000), 0)['id'];
        $this->assertSame([], $this->getJson('/v1/books/banners')->assertOk()->json());

        foreach ([$older, $newer] as $book) {
            $this->uploadPoster($admin, $book, 'fa', self::samplePng().$book)->assertOk();
        }
        DB::table('books')->where('id', $older)->update(['featured' => true]);

        $banners = $this->withServerVariables(['REMOTE_ADDR' => self::IRAN])->getJson('/v1/books/banners')->assertOk()->json();
        $this->assertSame([$older, $newer], array_column($banners, 'id'));
        $this->assertNotContains($plain, array_column($banners, 'id'));
        $this->assertStringContainsString("/books/{$older}/posters/fa?v=1", $banners[0]['posterUrl']);
    }

    public function test_banners_store_taste_and_rank_popularity_without_hiding_campaigns(): void
    {
        $admin = $this->registerAdmin();
        $viewer = $this->register();
        $other = $this->register();
        $campaign = $this->publishedBook($admin, self::unique('Campaign'), 0, self::samplePdf(2000), 0)['id'];
        $romance = $this->publishedBook($admin, self::unique('Romance'), 0, self::samplePdf(2000), 0)['id'];
        $popular = $this->publishedBook($admin, self::unique('Popular'), 0, self::samplePdf(2000), 0)['id'];
        DB::table('books')->where('id', $campaign)->update(['featured' => true]);
        foreach ([$campaign, $romance, $popular] as $book) {
            $this->uploadPoster($admin, $book, 'fa', self::samplePng().$book)->assertOk();
        }
        DB::table('book_tags')->insert([
            ['book_id' => $romance, 'tag' => 'Romance'],
            ['book_id' => $popular, 'tag' => 'History'],
        ]);
        foreach ([[$viewer->userId, $romance], [$other->userId, $popular], [$admin->userId, $popular]] as [$user, $book]) {
            DB::table('reading_sessions')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $user, 'book_id' => $book,
                'started_at' => now()->subMinute(), 'ended_at' => now(), 'pages_read' => 8,
            ]);
        }

        $this->assertSame([$campaign, $popular], array_column(
            $this->getJson('/v1/books/banners?limit=2')->assertOk()->json(), 'id'));
        $this->assertSame([$campaign, $romance], array_column(
            $this->getJson('/v1/books/banners?limit=2', $this->h($viewer))->assertOk()->json(), 'id'));
        $this->assertDatabaseHas('user_banner_preferences', ['user_id' => $viewer->userId]);
    }

    public function test_the_panel_uploads_shows_and_removes_posters(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Panel'), 0, self::samplePdf(2000), 0)['id'];
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.books.edit', $book))->assertOk()->assertSee('پوسترهای بنر')->assertSee('هنوز پوستری ندارد');

        $this->post(route('panel.books.posters', $book), ['language' => 'ru', 'file' => self::file('p.png', self::samplePng().'ru')])
            ->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(self::samplePng().'ru', $this->bodyOf($this->get(route('panel.books.posters.show', [$book, 'ru']))->assertOk()));
        $this->get(route('panel.books.edit', $book))->assertSee(route('panel.books.posters.show', [$book, 'ru']), false);

        $this->post(route('panel.books.posters.remove', [$book, 'ru']))->assertRedirect()->assertSessionHas('ok');
        $this->get(route('panel.books.posters.show', [$book, 'ru']))->assertRedirect();
    }
}
