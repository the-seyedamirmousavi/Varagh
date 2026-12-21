<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The admin API for adding books automatically, opening or closing many to non-members at once and managing readers. */
class AdminImportApiTest extends TestCase
{
    public function test_import_api_creates_books_and_skips_duplicates(): void
    {
        $admin = $this->registerAdmin();
        $pdf = self::samplePdf(4096);
        $headers = $this->h($admin, ['Accept' => 'application/json']);

        $r = $this->post('/v1/admin/books/import', [
            'files' => [self::file('Poor_Folk.pdf', $pdf), self::file('Other.pdf', self::samplePdf(5000))],
            'access' => 'GOLD', 'publish' => true, 'author' => 'Dostoevsky',
        ], $headers)->assertOk()->json('results');
        $this->assertSame(['created', 'created'], array_column($r, 'status'));
        $book = Book::where('title', 'Poor Folk')->first();
        $this->assertSame('PUBLISHED', $book->status);
        $this->assertSame('GOLD', $book->access);
        $this->assertSame('Dostoevsky', $book->author);

        $again = $this->post('/v1/admin/books/import', ['files' => [self::file('x.pdf', $pdf)]], $headers)->assertOk()->json('results');
        $this->assertSame('skipped', $again[0]['status']);
        $this->assertSame(1, Book::where('title', 'Poor Folk')->count());

        $bad = $this->post('/v1/admin/books/import', ['files' => [self::file('x.pdf', 'text')]], $headers)->assertOk()->json('results');
        $this->assertSame('failed', $bad[0]['status']);
        $this->post('/v1/admin/books/import', [], $headers)->assertStatus(422);
    }

    public function test_import_folder_api(): void
    {
        $admin = $this->registerAdmin();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'varagh-api-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/a.pdf", self::samplePdf(3000));
        try {
            $r = $this->postJson('/v1/admin/books/import-folder', ['path' => $dir, 'access' => 'GOLD'], $this->h($admin))->assertOk()->json('results');
            $this->assertSame('created', $r[0]['status']);
            $this->postJson('/v1/admin/books/import-folder', ['path' => $dir.'-nope'], $this->h($admin))->assertStatus(422)->assertJsonPath('code', 'DIRECTORY_NOT_FOUND');
        } finally {
            unlink("$dir/a.pdf");
            rmdir($dir);
        }
    }

    public function test_bulk_access_api(): void
    {
        $admin = $this->registerAdmin();
        $a = $this->adminCreateBook($admin, self::unique('A'))['id'];
        $b = $this->adminCreateBook($admin, self::unique('B'), 'GOLD')['id'];
        $this->assertSame(['FREE', 'GOLD'], [Book::find($a)->access, Book::find($b)->access]);

        $changed = $this->postJson('/v1/admin/books/access', ['bookIds' => [$a, $b], 'access' => 'GOLD'], $this->h($admin))->assertOk()->json();
        $this->assertCount(2, $changed);
        $this->assertSame(['GOLD', 'GOLD'], [Book::find($a)->access, Book::find($b)->access]);
        $this->postJson('/v1/admin/books/access', ['bookIds' => [$b], 'access' => 'FREE'], $this->h($admin))->assertOk();
        $this->assertSame('FREE', Book::find($b)->access);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'BOOKS_ACCESS_SET')->where('details', 'like', 'access=FREE%')->count());

        $this->postJson('/v1/admin/books/access', ['bookIds' => [$a], 'access' => 'PAID'], $this->h($admin))->assertStatus(422);
        $this->postJson('/v1/admin/books/access', ['bookIds' => [], 'access' => 'FREE'], $this->h($admin))->assertStatus(422);
        $this->postJson('/v1/admin/books/access', ['bookIds' => [$a], 'access' => 'FREE'], $this->h($this->register()))->assertForbidden();
        $this->assertContains($this->postJson('/v1/admin/books/prices', ['bookIds' => [$a], 'mode' => 'FREE'], $this->h($admin))->status(), [404, 405]); // prices are gone
    }

    public function test_users_api(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();

        $list = $this->getJson('/v1/admin/users?q='.urlencode(explode('@', $reader->email)[0]), $this->h($admin))->assertOk()->json();
        $this->assertSame($reader->userId, $list['items'][0]['id']);
        $this->assertSame(['USER'], $list['items'][0]['roles']);

        $this->patchJson("/v1/admin/users/{$reader->userId}", ['enabled' => false], $this->h($admin))->assertOk()->assertJsonPath('enabled', false);
        $this->postJson('/v1/auth/login', ['email' => $reader->email, 'password' => 'correct horse battery'])->assertUnauthorized();
        $this->patchJson("/v1/admin/users/{$reader->userId}", ['enabled' => true, 'admin' => true], $this->h($admin))->assertOk()->assertJsonPath('roles', ['USER', 'ADMIN']);
        $this->patchJson("/v1/admin/users/{$admin->userId}", ['enabled' => false], $this->h($admin))->assertStatus(409);

        $this->getJson('/v1/admin/users', $this->h($this->register()))->assertForbidden();
        $this->assertGreaterThan(0, DB::table('audit_log')->count());
    }
}
