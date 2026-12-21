<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The API request log: every request with its outcome, the reason of a failed upload, and the panel page that shows it. */
class ApiLogTest extends TestCase
{
    public function test_partial_audio_reports_interrupted_transfer_even_when_title_is_missing(): void
    {
        $creator = $this->register();
        $this->businessOn($creator);
        $work = $this->postJson('/v1/voices', ['title' => 'Test', 'category' => 'story', 'language' => 'fa'], $this->h($creator))->json('id');
        $partial = new UploadedFile(__FILE__, 'chapter.mp3', 'audio/mpeg', UPLOAD_ERR_PARTIAL, true);
        $this->post("/v1/voices/{$work}/chapters", ['file' => $partial], $this->h($creator))
            ->assertUnprocessable()->assertJsonPath('code', 'UPLOAD_INCOMPLETE');
    }

    public function test_a_failed_upload_is_logged_with_its_reason_and_no_secrets(): void
    {
        $creator = $this->register();
        $this->businessOn($creator);
        $work = $this->postJson('/v1/voices', ['title' => 'Test', 'category' => 'story', 'language' => 'fa'], $this->h($creator))->json('id');

        // the host's PHP could not store the upload (no temporary folder): the file arrives with an error
        $broken = new UploadedFile(__FILE__, 'chapter.m4a', 'audio/mp4', UPLOAD_ERR_NO_TMP_DIR, true);
        $this->post("/v1/voices/{$work}/chapters?token=secret-value", ['title' => 'فصل ۱', 'durationMs' => 6000, 'file' => $broken],
            $this->h($creator, ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data', 'User-Agent' => 'Varagh/1.2.0']))
            ->assertUnprocessable()->assertJsonPath('code', 'EMPTY_FILE');

        $row = DB::table('api_logs')->where('path', "/v1/voices/{$work}/chapters")->first();
        $this->assertSame(422, (int) $row->status);
        $this->assertSame('EMPTY_FILE', $row->error_code);
        $this->assertSame($creator->userId, $row->user_id);
        $this->assertSame('Varagh/1.2.0', $row->client);
        $detail = json_decode($row->detail, true);
        $this->assertSame(UPLOAD_ERR_NO_TMP_DIR, $detail['files'][0]['error']);
        $this->assertStringContainsString('temporary', $detail['files'][0]['errorText']);
        $this->assertSame(['token'], $detail['query']); // names only
        $this->assertArrayHasKey('upload_max_filesize', $detail['php']);
        $this->assertStringNotContainsString('secret-value', json_encode((array) $row));
        $this->assertStringNotContainsString($creator->accessToken, json_encode(DB::table('api_logs')->get()->all()));

        // successful requests are there too
        $this->assertTrue(DB::table('api_logs')->where('path', '/v1/voices')->where('status', 201)->exists());

        // the panel shows it, with the host's PHP limits
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.logs'))->assertOk()->assertSee('EMPTY_FILE')->assertSee('upload_max_filesize')
            ->assertSee('temporary', false);
    }

    public function test_errors_only_and_off(): void
    {
        config(['varagh.diagnostics.api_log' => 'errors']);
        $this->getJson('/v1/config')->assertOk();
        $this->getJson('/v1/no-such-thing')->assertNotFound();
        $this->assertSame(['/v1/no-such-thing'], DB::table('api_logs')->pluck('path')->all());

        config(['varagh.diagnostics.api_log' => 'off']);
        $this->getJson('/v1/no-such-thing')->assertNotFound();
        $this->assertSame(1, DB::table('api_logs')->count());
    }
}
