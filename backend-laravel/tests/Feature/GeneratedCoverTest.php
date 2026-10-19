<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Services\Admin\CoverGenerator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Books get a generated cover (gradient with soft circles) unless the admin supplies one. */
class GeneratedCoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the test profile switches generation off (it costs 0.3 s a book) and caps covers at 4 KB
        config(['varagh.storage.max_cover_bytes' => 5 * 1024 * 1024, 'varagh.storage.auto_cover' => true]);
    }

    public function test_generator_makes_valid_deterministic_png_that_differs_per_seed(): void
    {
        $a = CoverGenerator::png('seed-a');
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $a);
        $this->assertSame($a, CoverGenerator::png('seed-a'));
        $this->assertNotSame($a, CoverGenerator::png('seed-b'));
        [$w, $h] = getimagesizefromstring($a) ?: [0, 0]; // getimagesize reads headers without GD
        $this->assertSame([CoverGenerator::WIDTH, CoverGenerator::HEIGHT], [$w, $h]);
        $this->assertLessThan(500_000, strlen($a));
    }

    public function test_a_new_book_through_the_api_gets_a_cover_that_the_store_serves(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->adminCreateBook($admin, self::unique('Auto'), 1000);
        $this->assertTrue($book['hasCover']);
        $this->get("/v1/admin/books/{$book['id']}/cover", $this->h($admin))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_an_uploaded_cover_is_never_replaced_by_the_automatic_one(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Own'), 0)['id'];
        $this->post("/v1/admin/books/$id/cover", ['file' => self::file('c.png', self::samplePng())], $this->h($admin, ['Accept' => 'application/json']))->assertOk();
        $sha = DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->value('sha256');
        $this->adminUploadPdf($admin, $id, self::samplePdf(2048));
        $this->adminPublish($admin, $id); // publish only fills a missing cover
        $this->assertSame($sha, DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->value('sha256'));
    }

    public function test_generate_endpoint_and_panel_button_roll_a_new_random_cover(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Roll'), 0)['id'];
        $first = DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->value('sha256');

        $this->postJson("/v1/admin/books/$id/cover/generate", [], $this->h($admin))->assertOk()->assertJsonPath('hasCover', true);
        $second = DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->value('sha256');
        $this->assertNotSame($first, $second);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post("/admin/books/$id/cover/generate")->assertSessionHas('ok');
        $third = DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->value('sha256');
        $this->assertNotSame($second, $third);
        $this->assertSame(1, DB::table('book_assets')->where('book_id', $id)->where('kind', 'COVER')->where('active', true)->count());
    }

    public function test_panel_form_and_import_create_covers_too(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        $this->post('/admin/books', ['title' => $t = self::unique('PanelAuto')]);
        $this->assertTrue((bool) Book::where('title', $t)->first()->has_cover);

        $this->post('/admin/import', ['files' => [self::file('Imported_Book.pdf', self::samplePdf(4096))], 'publish' => '1']);
        $book = Book::where('title', 'Imported Book')->first();
        $this->assertNotNull($book);
        $this->assertTrue((bool) $book->has_cover);
        $this->assertSame('PUBLISHED', $book->status);
    }
}
