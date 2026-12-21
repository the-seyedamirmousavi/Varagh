<?php

namespace Tests\Feature;

use Tests\Session;
use Tests\TestCase;

/** Big recordings over slow mobile lines: in pieces, resumable, and not refused because the upload outlasted the token. */
class UploadReliabilityTest extends TestCase
{
    private function draft(Session $creator): string
    {
        $this->businessOn($creator);

        return $this->postJson('/v1/voices', ['title' => 'شب‌های روشن', 'category' => 'story', 'language' => 'fa', 'rights' => 'PUBLIC_DOMAIN'],
            $this->h($creator))->assertCreated()->json('id');
    }

    private function piece(Session $s, string $upload, int $index, int $total, string $bytes)
    {
        return $this->call('POST', "/v1/uploads/chunk?upload={$upload}&index={$index}&total={$total}&name=ch.mp3", [], [], [],
            $this->transformHeadersToServerVars($this->h($s, ['Content-Type' => 'application/octet-stream', 'Accept' => 'application/json'])), $bytes);
    }

    public function test_a_recording_sent_in_pieces_becomes_a_chapter_and_a_lost_piece_is_simply_sent_again(): void
    {
        $creator = $this->register();
        $work = $this->draft($creator);
        $mp3 = self::sampleMp3(9000);
        $parts = str_split($mp3, 4000);
        $upload = 'rec-0123456789abcdef';

        $token = $this->piece($creator, $upload, 0, count($parts), $parts[0])->assertOk()->assertJsonPath('received', 1)->json('token');
        $this->piece($creator, $upload, 0, count($parts), $parts[0])->assertOk()->assertJsonPath('received', 1); // a retry
        // the app was closed and comes back not knowing where it was: the server says
        $this->piece($creator, $upload, 2, count($parts), $parts[2])->assertStatus(409)->assertJsonPath('received', 1)->assertJsonPath('token', $token);
        for ($i = 1; $i < count($parts); $i++) {
            $this->piece($creator, $upload, $i, count($parts), $parts[$i])->assertOk();
        }
        // someone else cannot use (or add to) this upload: their token for the same id is a different one
        $other = $this->register();
        $this->assertNotSame($token, $this->piece($other, $upload, 0, 1, 'x')->json('token'));

        $this->post("/v1/voices/{$work}/chapters", ['title' => 'فصل ۱', 'durationMs' => 60_000, 'file__upload' => $token],
            $this->h($creator, ['Accept' => 'application/json']))->assertCreated()->assertJsonPath('chapterCount', 1);
        $this->piece($creator, 'bad id!', 0, 1, 'x')->assertStatus(422);
        $this->piece($creator, $upload.'-2', 0, 1, 'x', )->assertOk();
        $this->call('POST', "/v1/uploads/chunk?upload={$upload}&index=0&total=1", [], [], [], [], 'x')->assertUnauthorized();
    }

    public function test_an_upload_that_outlasted_the_token_is_still_accepted_but_nothing_else_is(): void
    {
        $creator = $this->register();
        $work = $this->draft($creator);
        \Firebase\JWT\JWT::$timestamp = time() + 40 * 60; // the token lives 15 minutes; this upload took 40

        $this->post("/v1/voices/{$work}/chapters", ['title' => 'فصل ۱', 'durationMs' => 60_000, 'file' => self::file('ch.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertCreated();
        $this->getJson('/v1/me', $this->h($creator))->assertUnauthorized()->assertJsonPath('code', 'TOKEN_EXPIRED');

        \Firebase\JWT\JWT::$timestamp = time() + 2 * 3600; // far too old, even for an upload
        $this->post("/v1/voices/{$work}/chapters", ['title' => 'فصل ۲', 'durationMs' => 60_000, 'file' => self::file('ch.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertUnauthorized();
        \Firebase\JWT\JWT::$timestamp = null;
    }

    protected function tearDown(): void
    {
        \Firebase\JWT\JWT::$timestamp = null;
        parent::tearDown();
    }

    public function test_an_expired_panel_form_goes_back_to_signing_in_instead_of_a_json_error(): void
    {
        $this->post('/admin/login', ['email' => 'x@example.com', 'password' => 'y'], ['X-CSRF-TOKEN' => 'not-the-session-token'])
            ->assertStatus(302); // in tests CSRF is off; the handler itself is checked below
        $request = \Illuminate\Http\Request::create('/admin/login', 'POST');
        $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, new \Illuminate\Session\TokenMismatchException('CSRF token mismatch.'));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringEndsWith('/admin/login', $response->headers->get('Location'));
        $this->assertSame('صفحه مدتی باز مانده بود و نشست شما تمام شده بود؛ لطفاً دوباره وارد شوید.', session('error'));

        $api = \Illuminate\Http\Request::create('/v1/me', 'POST');
        $api->headers->set('Accept', 'application/json');
        $json = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($api, new \Illuminate\Session\TokenMismatchException('x'));
        $this->assertSame(419, $json->getStatusCode()); // the API keeps its JSON answers
    }
}
