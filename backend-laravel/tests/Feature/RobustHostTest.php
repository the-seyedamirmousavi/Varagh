<?php

namespace Tests\Feature;

use App\Support\ChunkedUploads;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** Shared hosts that refuse uploads or disable proc_open: files arrive in pieces, scheduled work runs in-process. */
class RobustHostTest extends TestCase
{
    private function panelAdmin(): Session
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));

        return $admin;
    }

    /** Sends [$bytes] as the panel's script does: raw pieces, then returns the token. */
    private function sendInPieces(string $bytes, string $name, int $piece = 1000): string
    {
        $token = bin2hex(random_bytes(16));
        $pieces = str_split($bytes, $piece);
        foreach ($pieces as $i => $chunk) {
            $this->call('POST', route('panel.uploads.chunk', ['token' => $token, 'index' => $i, 'total' => count($pieces), 'name' => $name]),
                [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $chunk)
                ->assertOk()->assertJsonPath('received', $i + 1);
        }

        return $token;
    }

    public function test_a_pdf_sent_in_pieces_becomes_the_books_file(): void
    {
        $this->panelAdmin();
        $book = $this->adminCreateBook($this->registerAdmin(), self::unique('Pieces'), 0)['id'];
        $pdf = self::samplePdf(5500);
        $token = $this->sendInPieces($pdf, 'book.pdf');

        $r = $this->post(route('panel.books.pdf', $book), ['file__upload' => $token]);
        $r->assertRedirect()->assertSessionHas('ok');
        $asset = DB::table('book_assets')->where('book_id', $book)->where('kind', 'PDF')->where('active', true)->first();
        $this->assertSame(hash('sha256', $pdf), $asset->sha256);
        // the joined pieces are gone once the request is over
        $this->assertSame([], glob(ChunkedUploads::dir().'/'.$token.'.*'));
    }

    public function test_editions_and_bulk_import_accept_pieces_too(): void
    {
        $this->panelAdmin();
        $book = $this->adminCreateBook($this->registerAdmin(), self::unique('EdPieces'), 0)['id'];
        $this->post(route('panel.books.editions', $book), [
            'language' => 'en', 'title' => 'In pieces', 'file__upload' => $this->sendInPieces(self::samplePdf(2500), 'en.pdf'),
        ])->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(1, DB::table('book_editions')->where('book_id', $book)->where('language', 'en')->count());
    }

    public function test_pieces_are_checked(): void
    {
        $this->panelAdmin();
        $url = fn (array $q) => route('panel.uploads.chunk', $q + ['name' => 'x.pdf']);
        $send = fn (array $q, string $body = 'abc') => $this->call('POST', $url($q), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $body);
        $token = bin2hex(random_bytes(16));

        $send(['token' => 'not-a-token', 'index' => 0, 'total' => 1])->assertStatus(422);
        $send(['token' => $token, 'index' => 1, 'total' => 2])->assertStatus(409); // out of order
        $send(['token' => $token, 'index' => 0, 'total' => 2])->assertOk();
        $send(['token' => $token, 'index' => 0, 'total' => 2])->assertOk()->assertJsonPath('received', 1); // a retry is fine
        // an unfinished upload is not a file
        $this->assertNull(ChunkedUploads::file($token));
        // and nobody outside the panel can send pieces
        $this->post('/admin/logout');
        $send(['token' => bin2hex(random_bytes(16)), 'index' => 0, 'total' => 1])->assertRedirect(route('panel.login'));
    }

    public function test_scheduled_work_never_needs_proc_open(): void
    {
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            // a CallbackEvent runs in this PHP process; a command Event would start a new one with proc_open
            $this->assertInstanceOf(CallbackEvent::class, $event, (string) $event->description);
        }
    }
}
