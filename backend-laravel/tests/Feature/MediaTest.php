<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** PDF access, audiobook access, optional audio, progress and HTTP ranges. */
class MediaTest extends TestCase
{
    public function test_an_entitled_reader_downloads_the_exact_pdf_with_range_support(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $pdf = self::samplePdf(10000);
        $bookId = $this->publishedBook($admin, self::unique('Pdf'), 1000, $pdf, 0)['id'];
        $this->giveBook($reader, $bookId);
        $url = "/v1/books/$bookId/content";

        $full = $this->get($url, $this->h($reader))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('X-Content-Version', '1')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertNotNull($full->headers->get('ETag'));
        $this->assertSame($pdf, $this->bodyOf($full));
        // Content must never be cached by shared caches, and the file name is generic (no server path).
        $this->assertStringContainsString('private', $full->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('/', (string) $full->headers->get('Content-Disposition'));

        // A reader that resumes a download asks for a byte range.
        $part = $this->get($url, $this->h($reader, ['Range' => 'bytes=100-199']))->assertStatus(206)->assertHeader('Content-Range', 'bytes 100-199/10000');
        $this->assertSame(substr($pdf, 100, 100), $this->bodyOf($part));
        $tail = $this->get($url, $this->h($reader, ['Range' => 'bytes=9990-']))->assertStatus(206);
        $this->assertSame(substr($pdf, 9990), $this->bodyOf($tail));
        $this->get($url, $this->h($reader, ['Range' => 'bytes=20000-30000']))->assertStatus(416);
        $this->call('HEAD', $url, [], [], [], ['HTTP_AUTHORIZATION' => $reader->bearer()])->assertOk();
    }

    public function test_replacing_the_pdf_bumps_the_content_version_and_keeps_integrity_data(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Ver'), 1000, self::samplePdf(2000), 0)['id'];
        $this->giveBook($reader, $bookId);
        $sha1 = $this->getJson("/v1/books/$bookId/access", $this->h($reader))->json('pdf.sha256');

        $second = self::samplePdf(2500);
        $this->assertSame(2, $this->adminUploadPdf($admin, $bookId, $second)['contentVersion']);
        $access = $this->getJson("/v1/books/$bookId/access", $this->h($reader))->json();
        $this->assertSame(2, $access['pdf']['version']);
        $this->assertSame(2500, $access['pdf']['sizeBytes']);
        $this->assertNotSame($sha1, $access['pdf']['sha256']);
        $download = $this->get("/v1/books/$bookId/content", $this->h($reader))->assertHeader('X-Content-Version', '2');
        $this->assertSame($second, $this->bodyOf($download));
        // The old blob is gone from storage, only the new one is active.
        $this->assertSame(1, DB::table('book_assets')->where('book_id', $bookId)->where('kind', 'PDF')->where('active', true)->count());
        $files = glob($this->storageRoot.'/pdf/*');
        $this->assertCount(1, $files);
    }

    public function test_replacing_cover_and_pdf_uses_one_book_version(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('CoverVersion'), 1000, self::samplePdf(2000), 0)['id'];
        $this->giveBook($reader, $bookId);

        $this->post("/v1/admin/books/$bookId/cover", ['file' => self::file('cover.png', self::samplePng())],
            $this->h($admin, ['Accept' => 'application/json']))
            ->assertOk()->assertJsonPath('contentVersion', 2);
        $this->get("/v1/books/$bookId/content", $this->h($reader))
            ->assertOk()->assertHeader('X-Content-Version', '2');
        $this->assertSame(3, $this->adminUploadPdf($admin, $bookId, self::samplePdf(2500))['contentVersion']);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('books', 'cover_version'));
    }

    public function test_an_entitled_reader_streams_an_available_audiobook(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Audio'), 1000, self::samplePdf(1024), 2)['id'];
        $this->giveBook($reader, $bookId);

        $manifest = $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertOk()->json();
        $this->assertCount(2, $manifest['tracks']);
        $this->assertSame(180000, $manifest['totalDurationMs']);
        $first = $manifest['tracks'][0];
        $this->assertSame(1, $first['position']);
        $this->assertSame('audio/mpeg', $first['contentType']);
        $this->assertStringStartsWith("http://localhost/v1/books/$bookId/audio/tracks/", $first['streamUrl']);
        $this->assertStringNotContainsString($this->storageRoot, $first['streamUrl']);
        $this->assertArrayNotHasKey('progress', $manifest);

        $path = parse_url($first['streamUrl'], PHP_URL_PATH);
        $expected = self::sampleMp3(4097);
        $stream = $this->get($path, $this->h($reader))->assertOk()->assertHeader('Accept-Ranges', 'bytes')->assertHeader('Content-Type', 'audio/mpeg');
        $this->assertSame($expected, $this->bodyOf($stream));

        // Seeking: players request ranges.
        $range = $this->get($path, $this->h($reader, ['Range' => 'bytes=1000-1999']))->assertStatus(206)->assertHeader('Content-Range', 'bytes 1000-1999/4097');
        $this->assertSame(substr($expected, 1000, 1000), $this->bodyOf($range));
        $open = $this->get($path, $this->h($reader, ['Range' => 'bytes=4000-']))->assertStatus(206);
        $this->assertSame(97, strlen($this->bodyOf($open)));
        $suffix = $this->get($path, $this->h($reader, ['Range' => 'bytes=-50']))->assertStatus(206);
        $this->assertSame(substr($expected, 4047), $this->bodyOf($suffix));
        $this->get($path, $this->h($reader, ['Range' => 'bytes=99999-']))->assertStatus(416);

        // Without a token or without owning the book the stream is closed.
        $this->getJson($path)->assertUnauthorized();
        $this->getJson($path, $this->h($this->register()))->assertForbidden();
    }

    public function test_a_book_without_an_audiobook_exposes_no_working_audio_endpoint(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('NoAudio'), 1000, self::samplePdf(1024), 0)['id'];
        $this->giveBook($reader, $bookId);
        $randomTrack = (string) \Illuminate\Support\Str::uuid();

        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertNotFound()->assertJsonPath('code', 'AUDIO_NOT_AVAILABLE');
        $this->getJson("/v1/books/$bookId/audio/tracks/$randomTrack/stream", $this->h($reader))->assertNotFound();
        $this->getJson("/v1/books/$bookId/audio/progress", $this->h($reader))->assertNotFound();
        $this->putJson("/v1/books/$bookId/audio/progress", ['trackId' => $randomTrack, 'positionMs' => 10], $this->h($reader))->assertNotFound();
        $this->assertFalse($this->getJson("/v1/books/$bookId/access", $this->h($reader))->json('audio.available'));
    }

    public function test_disabling_the_audiobook_closes_it_even_when_tracks_exist(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Off'), 1000, self::samplePdf(1024), 1)['id'];
        $this->giveBook($reader, $bookId);
        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertOk();
        $this->adminEnableAudiobook($admin, $bookId, false);
        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertNotFound();
        $this->get("/v1/books/$bookId/content", $this->h($reader))->assertOk();
        $this->adminEnableAudiobook($admin, $bookId, true);
        $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->assertOk();
    }

    private function firstTrackId(Session $reader, string $bookId, int $index = 0): string
    {
        return $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->json("tracks.$index.id");
    }

    private function saveProgress(Session $reader, string $bookId, string $trackId, int $positionMs, bool $completed, ?int $clientUpdatedAt): array
    {
        $body = ['trackId' => $trackId, 'positionMs' => $positionMs, 'completed' => $completed];
        if ($clientUpdatedAt !== null) {
            $body['clientUpdatedAt'] = $clientUpdatedAt;
        }

        return $this->putJson("/v1/books/$bookId/audio/progress", $body, $this->h($reader))->assertOk()->json();
    }

    public function test_listening_progress_is_saved_and_restored_across_devices(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('Prog'), 1000, null, 2)['id'];
        $this->giveBook($reader, $bookId);
        $track = $this->firstTrackId($reader, $bookId);
        $this->getJson("/v1/books/$bookId/audio/progress", $this->h($reader))->assertNoContent();

        $now = (int) (microtime(true) * 1000);
        $this->assertTrue($this->saveProgress($reader, $bookId, $track, 12345, false, $now - 5000)['applied']);

        // "Another device" signs in as the same reader and finds the position (also inside the manifest).
        $restored = $this->getJson("/v1/books/$bookId/audio/progress", $this->h($reader))->assertOk()->json();
        $this->assertSame(12345, $restored['positionMs']);
        $this->assertSame($track, $restored['trackId']);
        $this->assertSame(12345, $this->getJson("/v1/books/$bookId/audio", $this->h($reader))->json('progress.positionMs'));

        // Conflict resolution: the newest listening wins, whichever request arrives last.
        $stale = $this->saveProgress($reader, $bookId, $track, 1000, false, $now - 60000);
        $this->assertFalse($stale['applied']);
        $this->assertSame(12345, $stale['progress']['positionMs']);
        $this->assertTrue($this->saveProgress($reader, $bookId, $track, 20000, false, $now)['applied']);
        $this->assertSame(20000, $this->getJson("/v1/books/$bookId/audio/progress", $this->h($reader))->json('positionMs'));

        // Completion is stored; a client clock far in the future is clamped rather than trusted.
        $done = $this->saveProgress($reader, $bookId, $track, 59000, true, $now + 10 * 24 * 3600000);
        $this->assertTrue($done['progress']['completed']);
        $this->assertLessThan($now + 6 * 60000, $done['progress']['updatedAt']);
        $after = $this->saveProgress($reader, $bookId, $track, 30000, false, $now + 1000);
        $this->assertFalse($after['applied'], 'the clamped future timestamp (now + 5 min) still outranks honest saves before it');

        // Positions beyond the track are clamped to its length (+ tolerance).
        $second = $this->firstTrackId($reader, $bookId, 1);
        $clamped = $this->saveProgress($reader, $bookId, $second, 99999999, false, $now + 10 * 24 * 3600000);
        $this->assertLessThanOrEqual(120000 + 5000, $clamped['progress']['positionMs']);

        // History lists the book.
        $history = $this->getJson('/v1/me/listening', $this->h($reader))->assertOk()->json();
        $this->assertCount(1, $history['items']);
        $this->assertSame($bookId, $history['items'][0]['bookId']);
    }

    public function test_progress_is_private_validated_and_requires_ownership(): void
    {
        $admin = $this->registerAdmin();
        $alice = $this->register();
        $mallory = $this->register();
        $bookId = $this->publishedBook($admin, self::unique('PrivProg'), 1000, null, 1)['id'];
        $otherBook = $this->publishedBook($admin, self::unique('OtherProg'), 1000, null, 1)['id'];
        $this->giveBook($alice, $bookId);
        $this->giveBook($alice, $otherBook);
        $track = $this->firstTrackId($alice, $bookId);
        $foreignTrack = $this->firstTrackId($alice, $otherBook);
        $this->saveProgress($alice, $bookId, $track, 5000, false, null);

        // Mallory owns nothing: she cannot read or write Alice's progress.
        $this->getJson("/v1/books/$bookId/audio/progress", $this->h($mallory))->assertForbidden();
        $this->putJson("/v1/books/$bookId/audio/progress", ['trackId' => $track, 'positionMs' => 1], $this->h($mallory))->assertForbidden();
        $this->assertSame([], $this->getJson('/v1/me/listening', $this->h($mallory))->json('items'));

        // A track of another book is rejected; so are negative positions.
        $this->putJson("/v1/books/$bookId/audio/progress", ['trackId' => $foreignTrack, 'positionMs' => 1], $this->h($alice))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRACK');
        $this->putJson("/v1/books/$bookId/audio/progress", ['trackId' => $track, 'positionMs' => -5], $this->h($alice))->assertStatus(422);

        // After a refund the audio and progress endpoints close too.
        DB::table('entitlements')->where('user_id', $alice->userId)->where('book_id', $bookId)->update(['status' => 'REVOKED']);
        $this->getJson("/v1/books/$bookId/audio/progress", $this->h($alice))->assertForbidden();
    }
}
