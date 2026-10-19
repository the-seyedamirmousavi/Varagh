<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The admin API for adding books automatically, pricing many at once and managing readers. */
class AdminImportApiTest extends TestCase
{
    public function test_import_api_creates_books_and_skips_duplicates(): void
    {
        $admin = $this->registerAdmin();
        $pdf = self::samplePdf(4096);
        $headers = $this->h($admin, ['Accept' => 'application/json']);

        $r = $this->post('/v1/admin/books/import', [
            'files' => [self::file('Poor_Folk.pdf', $pdf), self::file('Other.pdf', self::samplePdf(5000))],
            'price' => 70000, 'currency' => 'IRR', 'publish' => true, 'author' => 'Dostoevsky',
        ], $headers)->assertOk()->json('results');
        $this->assertSame(['created', 'created'], array_column($r, 'status'));
        $book = Book::where('title', 'Poor Folk')->first();
        $this->assertSame('PUBLISHED', $book->status);
        $this->assertSame(70000, $book->price_amount);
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
            $r = $this->postJson('/v1/admin/books/import-folder', ['path' => $dir, 'price' => 5000], $this->h($admin))->assertOk()->json('results');
            $this->assertSame('created', $r[0]['status']);
            $this->postJson('/v1/admin/books/import-folder', ['path' => $dir.'-nope'], $this->h($admin))->assertStatus(422)->assertJsonPath('code', 'DIRECTORY_NOT_FOUND');
        } finally {
            unlink("$dir/a.pdf");
            rmdir($dir);
        }
    }

    public function test_bulk_prices_api(): void
    {
        $admin = $this->registerAdmin();
        $a = $this->adminCreateBook($admin, self::unique('B'), 100000)['id'];
        $b = $this->adminCreateBook($admin, self::unique('B'), 20000)['id'];

        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$a, $b], 'mode' => 'PERCENT', 'percent' => 10], $this->h($admin))->assertOk();
        $this->assertSame([110000, 22000], [Book::find($a)->price_amount, Book::find($b)->price_amount]);
        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$a], 'mode' => 'SET', 'amount' => 999, 'currency' => 'IRT'], $this->h($admin))->assertOk();
        $this->assertSame([999, 'IRT'], [Book::find($a)->price_amount, Book::find($a)->price_currency]);
        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$b], 'mode' => 'FREE'], $this->h($admin))->assertOk();
        $this->assertSame(0, Book::find($b)->price_amount);

        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$a], 'mode' => 'PERCENT', 'percent' => -100], $this->h($admin))->assertStatus(422);
        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$a], 'mode' => 'SET'], $this->h($admin))->assertStatus(422);
        $this->postJson('/v1/admin/books/prices', ['bookIds' => [], 'mode' => 'FREE'], $this->h($admin))->assertStatus(422);
        $this->postJson('/v1/admin/books/prices', ['bookIds' => [$a], 'mode' => 'FREE'], $this->h($this->register()))->assertForbidden();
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
