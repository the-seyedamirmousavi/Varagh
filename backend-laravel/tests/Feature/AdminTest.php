<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Invalid uploads and unauthorised administration are rejected, plus catalog management rules. */
class AdminTest extends TestCase
{
    private function upload(string $url, string $name, string $content, $admin, array $extra = [])
    {
        return $this->post($url, ['file' => self::file($name, $content)] + $extra, $this->h($admin, ['Accept' => 'application/json']));
    }

    public function test_every_admin_route_rejects_ordinary_users_and_anonymous_callers(): void
    {
        $admin = $this->registerAdmin();
        $user = $this->register();
        $id = $this->adminCreateBook($admin, self::unique('Guard'), 1000)['id'];
        $body = ['title' => 'x', 'priceAmount' => 1];
        $routes = [
            ['GET', '/v1/admin/books', []], ['POST', '/v1/admin/books', $body], ['PUT', "/v1/admin/books/$id", $body],
            ['POST', "/v1/admin/books/$id/publish", []], ['POST', "/v1/admin/books/$id/unpublish", []],
            ['DELETE', "/v1/admin/books/$id", []], ['PUT', "/v1/admin/books/$id/audiobook", ['enabled' => true]],
            ['POST', "/v1/admin/books/$id/content", []], ['POST', "/v1/admin/books/$id/audio/tracks", ['title' => 't', 'durationMs' => 1000]],
            ['POST', '/v1/admin/orders/'.Str::uuid().'/refund', []], ['POST', '/v1/admin/entitlements', ['email' => 'a@b.co', 'bookId' => $id]],
            ['GET', '/v1/admin/orders', []], ['GET', "/v1/admin/audit?entityType=Book&entityId=$id", []],
            ['GET', '/v1/admin/analytics/summary', []],
        ];
        foreach ($routes as [$method, $url, $data]) {
            $this->json($method, $url, $data)->assertUnauthorized();
            $this->json($method, $url, $data, $this->h($user))->assertForbidden();
        }
        // Nothing the ordinary user sent changed the book.
        $this->assertSame('DRAFT', $this->getJson("/v1/admin/books/$id", $this->h($admin))->json('status'));
    }

    public function test_invalid_and_oversized_uploads_are_rejected(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Upload'), 1000)['id'];
        $content = "/v1/admin/books/$id/content";

        // Wrong content, honest name and type: not a PDF.
        $this->upload($content, 'book.pdf', 'just some text', $admin)->assertStatus(422)->assertJsonPath('code', 'INVALID_FILE_TYPE');
        // Executable disguised as a PDF by name and declared content type.
        $this->upload($content, 'invoice.pdf', 'MZ'.str_repeat("\0", 2046), $admin)->assertStatus(422);
        // An image where audio is expected, and audio where an image is expected.
        $this->upload("/v1/admin/books/$id/audio/tracks", 'a.mp3', self::samplePng(), $admin, ['title' => 't', 'durationMs' => 1000])->assertStatus(422);
        $this->upload("/v1/admin/books/$id/cover", 'c.png', self::sampleMp3(100), $admin)->assertStatus(422);
        // Empty upload.
        $this->upload($content, 'empty.pdf', '', $admin)->assertStatus(422)->assertJsonPath('code', 'EMPTY_FILE');
        // Over the configured limit (1 MB for PDFs and 4 KB for covers in the test profile).
        $this->upload($content, 'big.pdf', self::samplePdf(1100000), $admin)->assertStatus(413)->assertJsonPath('code', 'FILE_TOO_LARGE');
        $this->upload("/v1/admin/books/$id/cover", 'c.png', self::samplePng().str_repeat("\0", 8192), $admin)->assertStatus(413);

        // None of the rejected uploads left anything behind, in the database or on disk.
        $book = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertFalse($book['hasPdf']);
        $this->assertFalse($book['hasCover']);
        $this->assertSame(0, $book['audioTrackCount']);
        $this->assertSame([], glob($this->storageRoot.'/.tmp/*'), 'staged files are cleaned up');
    }

    public function test_file_names_from_the_client_never_influence_storage_paths(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Trav'), 1000)['id'];
        $this->upload("/v1/admin/books/$id/content", '../../../../evil.pdf', self::samplePdf(512), $admin)->assertOk();
        $this->assertFileDoesNotExist(dirname($this->storageRoot).'/evil.pdf');
        $this->assertFileDoesNotExist($this->storageRoot.'/evil.pdf');
        $key = DB::table('book_assets')->where('book_id', $id)->where('kind', 'PDF')->where('active', true)->value('storage_key');
        $this->assertMatchesRegularExpression('#^pdf/[0-9a-f-]{36}$#', $key);
        $this->assertFileExists($this->storageRoot.'/'.$key);
    }

    public function test_book_validation_and_publication_rules(): void
    {
        $admin = $this->registerAdmin();
        $this->postJson('/v1/admin/books', ['title' => '', 'priceAmount' => -5], $this->h($admin))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['fields']);
        $this->postJson('/v1/admin/books', ['title' => 'Ok', 'priceAmount' => 5, 'categories' => ['no-such-category']], $this->h($admin))
            ->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_CATEGORY');

        $id = $this->adminCreateBook($admin, self::unique('Rules'), 1000)['id'];
        // A book with no content cannot be published.
        $this->postJson("/v1/admin/books/$id/publish", [], $this->h($admin))->assertStatus(409)->assertJsonPath('code', 'BOOK_HAS_NO_CONTENT');
        // Enabling the audiobook flag alone does not make it publishable: it needs a track.
        $this->adminEnableAudiobook($admin, $id, true);
        $this->postJson("/v1/admin/books/$id/publish", [], $this->h($admin))->assertStatus(409);
        $this->adminUploadPdf($admin, $id, self::samplePdf(512));
        $this->adminPublish($admin, $id);
        // A published book cannot lose its last readable content.
        $this->deleteJson("/v1/admin/books/$id/content", [], $this->h($admin))->assertStatus(409)->assertJsonPath('code', 'BOOK_WOULD_HAVE_NO_CONTENT');
        // Never-ordered books can be deleted; their files go with them.
        $other = $this->adminCreateBook($admin, self::unique('Del'), 1000)['id'];
        $this->adminUploadPdf($admin, $other, self::samplePdf(512));
        $this->deleteJson("/v1/admin/books/$other", [], $this->h($admin))->assertNoContent();
        $this->getJson("/v1/admin/books/$other", $this->h($admin))->assertNotFound();
        $this->assertCount(1, glob($this->storageRoot.'/pdf/*'));
    }

    public function test_categories_are_managed_by_admins_and_filter_the_catalog(): void
    {
        $admin = $this->registerAdmin();
        $slug = strtolower(self::unique('cat'));
        $created = $this->postJson('/v1/admin/categories', ['slug' => $slug, 'nameFa' => 'رمان', 'nameEn' => 'Novel', 'sortOrder' => 3], $this->h($admin))->assertCreated()->json();
        $this->assertSame('رمان', $created['nameFa']);
        $this->postJson('/v1/admin/categories', ['slug' => $slug, 'nameFa' => 'x', 'nameEn' => 'x'], $this->h($admin))->assertStatus(409);

        $title = self::unique('Cat');
        $id = $this->adminCreateBook($admin, $title, 1000)['id'];
        $this->putJson("/v1/admin/books/$id", ['title' => $title, 'priceAmount' => 1000, 'categories' => [$slug]], $this->h($admin))
            ->assertOk()->assertJsonPath('categories.0', $slug);
        $this->adminUploadPdf($admin, $id, self::samplePdf(512));
        $this->adminPublish($admin, $id);

        $page = $this->getJson("/v1/books?category=$slug")->json();
        $this->assertCount(1, $page['items']);
        $this->assertSame('Novel', $page['items'][0]['categories'][0]['nameEn']);
        $this->assertContains($slug, array_column($this->getJson('/v1/categories')->json(), 'slug'));
        $this->assertSame([], $this->getJson('/v1/books?category=nope')->json('items'));
    }

    public function test_audio_track_management_ordering_chapters_and_validation(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Tracks'), 1000)['id'];
        $this->adminAddTrack($admin, $id, 'Chapter A', 100000, self::sampleMp3(1000), json_encode([['title' => 'Intro', 'startMs' => 0], ['title' => 'Part 2', 'startMs' => 50000]]));
        $this->adminAddTrack($admin, $id, 'Chapter B', 200000, self::sampleMp3(1001));
        $book = $this->adminAddTrack($admin, $id, 'Chapter C', 300000, self::sampleMp3(1002));
        $this->assertSame(3, $book['audioTrackCount']);
        $this->assertSame(600000, $book['audioTotalDurationMs']);
        $this->assertCount(2, $book['tracks'][0]['chapters']);
        $ids = array_column($book['tracks'], 'id');
        $titles = fn (array $b) => array_column($b['tracks'], 'title');

        // Reorder: C, A, B.
        $reordered = $this->putJson("/v1/admin/books/$id/audio/tracks/order", ['trackIds' => [$ids[2], $ids[0], $ids[1]]], $this->h($admin))->assertOk()->json();
        $this->assertSame(['Chapter C', 'Chapter A', 'Chapter B'], $titles($reordered));
        // The order must name every track exactly once.
        $this->putJson("/v1/admin/books/$id/audio/tracks/order", ['trackIds' => [$ids[0]]], $this->h($admin))->assertStatus(422);

        // Inserting at a position shifts the rest; bad positions, durations and chapters are rejected.
        $track = "/v1/admin/books/$id/audio/tracks";
        $inserted = $this->upload($track, 'x.mp3', self::sampleMp3(900), $admin, ['title' => 'First', 'durationMs' => 5000, 'position' => 1])->assertOk()->json();
        $this->assertSame(['First', 'Chapter C', 'Chapter A', 'Chapter B'], $titles($inserted));
        $this->upload($track, 'x.mp3', self::sampleMp3(900), $admin, ['title' => 'Bad', 'durationMs' => 5000, 'position' => 9])->assertStatus(422);
        $this->upload($track, 'x.mp3', self::sampleMp3(900), $admin, ['title' => 'Bad', 'durationMs' => 0])->assertStatus(422)->assertJsonPath('code', 'INVALID_DURATION');
        $this->upload($track, 'x.mp3', self::sampleMp3(900), $admin, ['title' => 'Bad', 'durationMs' => 1000, 'chapters' => json_encode([['title' => 'late', 'startMs' => 5000]])])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_CHAPTER');
        $this->assertSame(4, $this->getJson("/v1/admin/books/$id", $this->h($admin))->json('audioTrackCount'));

        // Update metadata, then delete: counts and positions stay consistent.
        $trackId = $inserted['tracks'][0]['id'];
        $this->patchJson("$track/$trackId", ['title' => 'Prologue', 'durationMs' => 7000], $this->h($admin))
            ->assertOk()->assertJsonPath('tracks.0.title', 'Prologue');
        $after = $this->deleteJson("$track/$trackId", [], $this->h($admin))->assertOk()->json();
        $this->assertSame(3, $after['audioTrackCount']);
        $this->assertSame(600000, $after['audioTotalDurationMs']);
        $this->assertSame([1, 2, 3], array_column($after['tracks'], 'position'));
    }

    public function test_password_hashes_never_appear_in_any_response(): void
    {
        $admin = $this->registerAdmin();
        $user = $this->register();
        $all = $this->getJson('/v1/me', $this->h($user))->getContent().$this->getJson('/v1/admin/orders', $this->h($admin))->getContent();
        $this->assertStringNotContainsString('$2y$', $all);
        $this->assertStringNotContainsString('passwordHash', $all);
        $this->assertStringNotContainsString('password', $all);
    }
}
