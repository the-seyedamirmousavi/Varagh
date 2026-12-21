<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use App\Services\Developer\StudioTokenService;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** VaraghStudio publishing with a studio token from the admin panel: only /v1/studio, and the panel's rules. */
class StudioApiTest extends TestCase
{
    private function studioToken(Session $admin, string $name = 'studio'): string
    {
        return app(StudioTokenService::class)->create($admin->userId, $name, null)['token'];
    }

    private static function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function test_translation_reservation_and_signed_offline_upload_are_idempotent(): void
    {
        $headers = self::bearer($this->studioToken($this->registerAdmin()));
        $keys = \Tests\Support\TestIdentity::keys();
        $key = $keys['private'];
        $pub = preg_replace('/-----[^-]+-----|\s+/', '', $keys['public']);
        $url = '/v1/studio/translation-reservations';
        $claim = ['gutenbergId' => 42, 'queueId' => (string) \Illuminate\Support\Str::uuid(), 'title' => 'Book', 'publicKey' => $pub];
        $this->postJson($url, $claim, $headers)->assertOk();
        $this->postJson($url, $claim, $headers)->assertOk();
        $this->postJson($url, array_merge($claim, ['queueId' => (string) \Illuminate\Support\Str::uuid()]), $headers)->assertConflict();
        $book = ['translationSourceId' => 42, 'translationModel' => 'model', 'translationSystem' => ['os' => 'Windows'], 'editions' => ['fa' => ['title' => 'test']]];
        openssl_sign(json_encode($book), $signature, $key, OPENSSL_ALGO_SHA256);
        $signed = $headers + ['X-Studio-Signature' => base64_encode($signature)];
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->postJson($url.'/42/output', $book, $signed)->assertOk();
        $this->postJson($url.'/42/output', $book, $signed)->assertOk();
        $this->postJson($url.'/42/output', array_merge($book, ['translationModel' => 'other']), $signed)->assertForbidden();
        $this->assertDatabaseHas('translation_reservations', ['gutenberg_id' => 42, 'model' => 'model', 'sha256' => hash('sha256', json_encode($book))]);
    }

    public function test_a_single_panel_token_is_shown_once_and_access_changes_without_reissuing_it(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.developer.tokens.create'), [
            'name' => 'استودیوی لپ‌تاپ', 'days' => 30, 'studio_ui' => 'normal',
        ])->assertRedirect(route('panel.developer'));
        $page = $this->get(route('panel.developer'))->assertOk()
            ->assertSee('سطح دسترسی در ورق استدیو')->assertDontSee('ساخت توکن استودیو')->getContent();
        $this->assertSame(1, preg_match('/vrg_[A-Za-z0-9]{40}/', $page, $m));
        $plain = $m[0];
        $row = DB::table('developer_tokens')->where('name', 'استودیوی لپ‌تاپ')->first();
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertNotNull($row->expires_at);
        $this->assertSame(0, DB::table('studio_tokens')->count());
        $again = $this->get(route('panel.developer'))->assertOk()->assertSee('استودیوی لپ‌تاپ')->getContent();
        $this->assertStringNotContainsString($plain, $again);
        $headers = self::bearer($plain);
        $this->getJson('/v1/publish/studio-profile', $headers)->assertOk()->assertJsonPath('uiAccess', 'normal');
        $this->post(route('panel.studio.computers.access', $row->id), ['studio_ui' => 'full'])->assertRedirect();
        $this->getJson('/v1/publish/studio-profile', $headers)->assertOk()->assertJsonPath('uiAccess', 'full');
    }


    public function test_without_a_studio_token_everything_is_401(): void
    {
        $this->postJson('/v1/studio/books', ['title' => 'x'])->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->postJson('/v1/studio/books', ['title' => 'x'], self::bearer('vst_wrong'))->assertUnauthorized();

        $admin = $this->registerAdmin();
        // neither a developer token nor an administrator's sign-in token opens the studio
        $dev = app(DeveloperTokenService::class)->create($admin->userId, 'dev', null)['token'];
        $this->postJson('/v1/studio/books', ['title' => 'x'], self::bearer($dev))->assertUnauthorized();
        $this->postJson('/v1/studio/books', ['title' => 'x'], $this->h($admin))->assertUnauthorized();

        // and a studio token opens nothing but the studio
        $studio = $this->studioToken($admin);
        $this->postJson('/v1/publish/books', ['title' => 'x'], self::bearer($studio))->assertUnauthorized();
        $this->getJson('/v1/admin/books', self::bearer($studio))->assertUnauthorized();
        $this->postJson('/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], self::bearer($studio))->assertUnauthorized();
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_a_studio_token_makes_a_draft_sets_access_and_publishes_it_with_a_pdf(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin, 'studio laptop'));

        $created = $this->postJson('/v1/studio/books', [
            'title' => 'قمارباز', 'author' => 'فیودور داستایفسکی', 'translator' => 'مترجم', 'lang' => 'fa', 'source' => 'archive.org',
            'description' => 'رمان', 'access' => 'FREE', 'pageCount' => 210, 'tags' => ['کلاسیک'],
        ], $h)->assertCreated()->assertJsonPath('status', 'DRAFT')->assertJsonPath('hasPdf', false)->json();
        $id = $created['id'];
        $this->assertSame(['translator', 'source'], $created['notStored']);

        $this->postJson("/v1/studio/books/{$id}/access", ['access' => 'GOLD'], $h)->assertOk()->assertJsonPath('access', 'GOLD');
        $this->postJson("/v1/studio/books/{$id}/access", ['access' => 'SILVER'], $h)->assertStatus(422);

        $this->post("/v1/studio/books/{$id}/pdf", ['file' => self::file('fa.pdf', self::samplePdf(3000))], $h)->assertOk()->assertJsonPath('hasPdf', true);
        $this->post("/v1/studio/books/{$id}/editions", ['language' => 'en', 'title' => 'The Gambler', 'file' => self::file('en.pdf', self::samplePdf(2000))], $h)->assertOk();
        $this->post("/v1/studio/books/{$id}/cover", ['file' => self::file('c.png', self::samplePng())], $h)->assertOk()->assertJsonPath('hasCover', true);
        $this->postJson("/v1/studio/books/{$id}/publish", [], $h)->assertOk()->assertJsonPath('status', 'PUBLISHED');

        $state = $this->getJson("/v1/studio/books/{$id}", $h)->assertOk()->json();
        $this->assertSame(['قمارباز', 'فیودور داستایفسکی', 'GOLD', 'PUBLISHED', 210, true], [$state['title'], $state['author'], $state['access'], $state['status'], $state['pageCount'], $state['hasPdf']]);
        $this->assertSame(['en'], array_column($state['editions'], 'language'));
        $this->assertStringContainsString("/v1/books/{$id}/cover", (string) $state['coverUrl']);
        // the reader's store sees it like any book published from the panel
        $this->getJson("/v1/books/{$id}")->assertOk()->assertJsonPath('title', 'قمارباز');

        // recorded under the token's owner, with the token's name
        $this->assertSame($admin->userId, DB::table('audit_log')->where('action', 'BOOK_PUBLISHED')->value('actor_id'));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'STUDIO_BOOK_PUBLISHED')->where('details', 'like', 'token=studio laptop%')->count());
    }

    public function test_publishing_a_book_without_a_pdf_is_refused(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin));
        $id = $this->postJson('/v1/studio/books', ['title' => 'بی‌فایل'], $h)->assertCreated()->json('id');

        $this->postJson("/v1/studio/books/{$id}/publish", [], $h)->assertStatus(409)->assertJsonPath('code', 'BOOK_HAS_NO_CONTENT');
        $this->getJson("/v1/studio/books/{$id}", $h)->assertOk()->assertJsonPath('status', 'DRAFT');
    }

    public function test_validation_and_unknown_books(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin));
        $this->postJson('/v1/studio/books', ['author' => 'no title'], $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->postJson('/v1/studio/books', ['title' => 'x', 'category' => 'no-such-category'], $h)->assertStatus(422);
        $this->postJson('/v1/studio/books', ['title' => 'x', 'access' => 'PAID'], $h)->assertStatus(422);
        $this->getJson('/v1/studio/books/not-a-book', $h)->assertNotFound();
        $this->post('/v1/studio/books/00000000-0000-0000-0000-000000000000/pdf', ['file' => self::file('a.pdf', self::samplePdf(100))], $h)->assertNotFound();
        $this->postJson('/v1/studio/books/00000000-0000-0000-0000-000000000000/publish', [], $h)->assertNotFound();
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_a_revoked_token_gets_401(): void
    {
        $admin = $this->registerAdmin();
        $plain = $this->studioToken($admin);
        $this->postJson('/v1/studio/books', ['title' => 'پیش از ابطال'], self::bearer($plain))->assertCreated();

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $tokenId = DB::table('studio_tokens')->value('id');
        $this->post(route('panel.developer.studio.revoke', $tokenId))->assertRedirect();
        $this->assertNotNull(DB::table('studio_tokens')->where('id', $tokenId)->value('revoked_at'));

        $this->postJson('/v1/studio/books', ['title' => 'پس از ابطال'], self::bearer($plain))->assertUnauthorized();
    }

    public function test_gutenberg_backfill_merges_only_an_unreferenced_edition_zero_draft(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'merge test', null)['token']);
        $manual = $this->adminCreateBook($admin, 'Les Miserables', 0)['id'];
        $imported = $this->adminCreateBook($admin, 'Les Miserables', 0)['id'];
        DB::table('books')->whereIn('id', [$manual, $imported])->update([
            'author' => 'Victor Hugo', 'normalized_key' => 'les miserables',
        ]);
        DB::table('books')->where('id', $manual)->update(['status' => 'PUBLISHED', 'has_pdf' => true, 'edition_number' => 2]);
        DB::table('books')->where('id', $imported)->update(['status' => 'DRAFT', 'edition_number' => 0, 'gutenberg_id' => 135]);
        \Illuminate\Support\Facades\Storage::fake('local');

        DB::table('studio_book_work')->insert(['book_id' => $imported]);
        $route = "/v1/publish/studio-gutenberg-backfill/$manual";
        $this->postJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'duplicate_requires_review');
        $this->assertDatabaseHas('books', ['id' => $imported, 'gutenberg_id' => 135]);

        DB::table('studio_book_work')->where('book_id', $imported)->delete();
        $this->postJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'merged');
        $this->assertDatabaseMissing('books', ['id' => $imported]);
        $this->assertDatabaseHas('books', ['id' => $manual, 'gutenberg_id' => 135, 'edition_number' => 2, 'has_pdf' => true]);
    }

    public function test_studio_uses_automatic_dispatch_instead_of_manual_commands(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'automatic', null)['token']);

        $this->getJson('/v1/publish/studio-tasks/status', $headers)
            ->assertOk()->assertJsonPath('mode', 'automatic')->assertJsonCount(0, 'active');
        $this->postJson('/v1/publish/studio-catalog-commands', ['action' => 'preview'], $headers)
            ->assertNotFound();
    }

    public function test_working_files_are_private_and_reusable(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->adminCreateBook($admin, 'Working file test', 0)['id'];
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'file test', null)['token']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $url = "/v1/publish/books/$book/editions/1/languages/fa/files";
        $text = 'working text';
        $hash = hash('sha256', $text);
        $path = "$url/translation.txt/$hash";
        $this->getJson($url)->assertUnauthorized();
        $this->post($path, ['file' => self::file('translation.txt', 'wrong')], $headers)->assertUnprocessable();
        for ($repeat = 0; $repeat < 2; $repeat++) {
            $this->post($path, ['file' => self::file('translation.txt', $text)], $headers)
                ->assertOk()->assertJsonPath('sha256', $hash);
        }
        $this->getJson($url, $headers)->assertOk()->assertJsonCount(1, 'files')->assertJsonPath('files.0.bytes', strlen($text));
        $this->getJson($path)->assertUnauthorized();
        $this->assertSame($text, $this->get($path, $headers)->assertOk()->streamedContent());
    }

    public function test_existing_book_media_moves_without_breaking_downloads(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $admin = $this->registerAdmin();
        $pdf = self::samplePdf(2000);
        $id = $this->publishedBook($admin, 'Migration media test', 0, $pdf, 0)['id'];
        $query = \App\Models\BookAsset::where('book_id', $id)->where('kind', 'PDF')->where('active', true);
        $old = $query->value('storage_key');
        $migration = app(\App\Services\Storage\StudioMediaMigration::class);
        $this->assertGreaterThan(0, $migration->run());
        $this->assertStringStartsWith("studio-files/$id/1/fa/book.pdf/", $query->value('storage_key'));
        $this->assertFileExists(app(\App\Services\Storage\StorageService::class)->path($old));
        $this->assertSame($pdf, $this->bodyOf($this->get("/v1/books/$id/content")->assertOk()));
        $this->assertSame(0, $migration->run());
    }}
