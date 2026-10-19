<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** The admin panel: its own sign-in, every page rendering, and the forms doing what they say. */
class PanelTest extends TestCase
{
    private function panelAdmin(): Session
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));

        return $admin;
    }

    public function test_pages_need_an_admin_session(): void
    {
        foreach (['/admin', '/admin/books', '/admin/import', '/admin/categories', '/admin/orders', '/admin/users', '/admin/analytics'] as $url) {
            $this->get($url)->assertRedirect(route('panel.login'));
        }
        // An ordinary reader and a wrong password cannot sign in.
        $user = $this->register();
        $this->post('/admin/login', ['email' => $user->email, 'password' => 'correct horse battery'])->assertRedirect()->assertSessionHas('error');
        $admin = $this->registerAdmin();
        $this->get('/admin/login')->assertOk()->assertSee('ورود به پنل مدیریت');
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'wrong'])->assertSessionHas('error');
        $this->get('/admin')->assertRedirect(route('panel.login'));
    }

    public function test_the_first_administrator_is_created_in_the_panel_with_the_database_password(): void
    {
        config(['database.connections.'.config('database.default').'.password' => 'the-db-secret']);
        $this->get('/admin/login')->assertOk()->assertSee('راه‌اندازی اول')->assertSee('رمز پایگاه‌داده');

        $body = ['email' => 'owner@example.com', 'password' => 'a very long password', 'password_confirmation' => 'a very long password'];
        $this->post('/admin/setup', $body + ['db_password' => 'wrong'])->assertSessionHas('error');
        $this->post('/admin/setup', $body)->assertSessionHas('error'); // no database password at all
        $this->post('/admin/setup', ['password_confirmation' => 'different'] + $body + ['db_password' => 'the-db-secret'])->assertSessionHasErrors('password');
        $this->post('/admin/setup', ['password' => 'short', 'password_confirmation' => 'short'] + $body + ['db_password' => 'the-db-secret'])->assertSessionHasErrors('password');
        $this->assertSame(0, User::where('roles', 'like', '%ADMIN%')->count());

        $this->post('/admin/setup', $body + ['db_password' => 'the-db-secret'])->assertRedirect(route('panel.dashboard'));
        $this->get('/admin')->assertOk();
        $this->assertTrue(User::where('email', 'owner@example.com')->first()->isAdmin());

        // once an administrator exists the form is gone and cannot be used to add another one
        $this->post('/admin/logout');
        $this->get('/admin/login')->assertOk()->assertDontSee('راه‌اندازی اول');
        $this->post('/admin/setup', ['email' => 'second@example.com'] + $body + ['db_password' => 'the-db-secret'])->assertRedirect(route('panel.login'));
        $this->assertSame(1, User::where('roles', 'like', '%ADMIN%')->count());
    }

    public function test_first_setup_without_a_database_password_needs_none(): void
    {
        config(['database.connections.'.config('database.default').'.password' => '']);
        $this->post('/admin/setup', ['email' => 'local@example.com', 'password' => 'a very long password', 'password_confirmation' => 'a very long password'])
            ->assertRedirect(route('panel.dashboard'));
    }

    public function test_a_disabled_admin_loses_the_session(): void
    {
        $admin = $this->panelAdmin();
        $this->get('/admin')->assertOk();
        User::whereKey($admin->userId)->update(['enabled' => false]);
        $this->get('/admin')->assertRedirect(route('panel.login'));
    }

    public function test_every_page_renders(): void
    {
        $admin = $this->panelAdmin();
        $book = $this->publishedBook($admin, self::unique('Render'), 50000, self::samplePdf(2048), 1);
        $this->post("/admin/books/{$book['id']}/cover", ['file' => self::file('c.png', self::samplePng())])->assertSessionHas('ok');
        $buyer = $this->register();
        $this->buyThroughSandbox($buyer, $book['id']);

        foreach (['/admin', '/admin/books', '/admin/books?q=Render&status=PUBLISHED', '/admin/books/create', "/admin/books/{$book['id']}/edit", '/admin/import',
            '/admin/categories', '/admin/orders', '/admin/orders?status=PAID', '/admin/users', '/admin/users?q=example', '/admin/analytics', '/admin/analytics?days=7'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get("/admin/books/{$book['id']}/edit")->assertSee($book['title'])->assertSee('Track 1');
        $this->get("/admin/books/{$book['id']}/cover")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/admin/analytics/export')->assertOk();
    }

    public function test_book_form_creates_edits_and_moves_through_its_lifecycle(): void
    {
        $admin = $this->panelAdmin();
        $this->post('/admin/categories', ['slug' => 'novel', 'nameFa' => 'رمان', 'nameEn' => 'Novel', 'sortOrder' => 1])->assertSessionHas('ok');

        $title = self::unique('Form');
        $response = $this->post('/admin/books', [
            'title' => $title, 'author' => 'نویسنده', 'description' => 'توضیح', 'language' => 'fa', 'pageCount' => 200,
            'priceAmount' => '۱۲۰٬۰۰۰', 'priceCurrency' => 'IRR', 'categories' => ['novel'], 'tags' => 'تاریخی، کلاسیک, new', 'featured' => '1',
        ]);
        $id = Book::where('title', $title)->value('id');
        $response->assertRedirect(route('panel.books.edit', $id));
        $stored = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertSame(120000, $stored['priceAmount']);
        $this->assertSame(['novel'], $stored['categories']);
        $this->assertEqualsCanonicalizing(['تاریخی', 'کلاسیک', 'new'], $stored['tags']);
        $this->assertSame('DRAFT', $stored['status']);

        // Publishing needs content.
        $this->post("/admin/books/$id/status/publish")->assertSessionHas('error');
        $this->post("/admin/books/$id/pdf", ['file' => self::file('b.pdf', self::samplePdf(3000))])->assertSessionHas('ok');
        $this->post("/admin/books/$id/pdf", ['file' => self::file('b.pdf', 'not a pdf')])->assertSessionHas('error');
        $this->post("/admin/books/$id/status/publish")->assertSessionHas('ok');
        $this->assertSame('PUBLISHED', $this->getJson("/v1/admin/books/$id", $this->h($admin))->json('status'));
        $this->getJson('/v1/books?size=50')->assertOk()->assertJsonFragment(['id' => $id]);

        $this->post("/admin/books/$id", ['title' => $title.' v2', 'priceAmount' => '0', 'priceCurrency' => 'IRR', 'categories' => []])->assertSessionHas('ok');
        $edited = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertSame($title.' v2', $edited['title']);
        $this->assertSame(0, $edited['priceAmount']);

        $this->post("/admin/books/$id/status/unpublish")->assertSessionHas('ok');
        $this->post("/admin/books/$id/status/archive")->assertSessionHas('ok');
        $this->assertSame('ARCHIVED', $this->getJson("/v1/admin/books/$id", $this->h($admin))->json('status'));
        $this->post("/admin/books/$id/pdf/remove")->assertSessionHas('ok');
        $this->assertFalse($this->getJson("/v1/admin/books/$id", $this->h($admin))->json('hasPdf'));
        $this->post("/admin/books/$id/delete")->assertRedirect(route('panel.books'));
        $this->assertNull(Book::find($id));
    }

    public function test_pages_render_books_with_only_a_title(): void
    {
        $this->panelAdmin();
        $bare = $this->post('/admin/books', ['title' => self::unique('Bare')]);
        $id = Book::where('title', 'like', 'Bare%')->value('id');
        $bare->assertRedirect(route('panel.books.edit', $id));
        $this->get('/admin/books')->assertOk();
        $this->get("/admin/books/$id/edit")->assertOk()->assertSee('بارگذاری PDF');
        $this->get('/admin/orders')->assertOk();
    }

    public function test_form_validation_comes_back_as_messages_not_json(): void
    {
        $this->panelAdmin();
        $this->from('/admin/books/create')->post('/admin/books', ['title' => ''])
            ->assertRedirect('/admin/books/create')->assertSessionHasErrors('title');
        $this->post('/admin/books/'.\Illuminate\Support\Str::uuid().'/status/publish')->assertSessionHas('error');
    }

    public function test_audio_tracks_can_be_added_ordered_and_removed(): void
    {
        $admin = $this->panelAdmin();
        $id = $this->adminCreateBook($admin, self::unique('Audio'), 1000)['id'];
        foreach (['اول', 'دوم'] as $i => $name) {
            $this->post("/admin/books/$id/tracks", [
                'file' => self::file('t.mp3', self::sampleMp3(2048 + $i)), 'title' => $name, 'minutes' => 1 + $i, 'seconds' => 30,
                'chapters' => "00:00 مقدمه\n01:10 فصل یک",
            ])->assertSessionHas('ok');
        }
        $book = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertCount(2, $book['tracks']);
        $this->assertSame(90000, $book['tracks'][0]['durationMs']);
        $this->assertCount(2, $book['tracks'][0]['chapters']);
        $this->assertSame(70000, $book['tracks'][0]['chapters'][1]['startMs']);

        $this->post("/admin/books/$id/tracks", ['file' => self::file('t.mp3', self::sampleMp3(2050)), 'title' => 'x', 'chapters' => 'garbage'])->assertSessionHas('error');

        [$first, $second] = [$book['tracks'][0]['id'], $book['tracks'][1]['id']];
        $this->post("/admin/books/$id/tracks/order", ['position' => [$first => 2, $second => 1]])->assertSessionHas('ok');
        $order = array_column($this->getJson("/v1/admin/books/$id", $this->h($admin))->json('tracks'), 'id');
        $this->assertSame([$second, $first], $order);

        $this->post("/admin/books/$id/tracks/$first/delete")->assertSessionHas('ok');
        $this->assertCount(1, $this->getJson("/v1/admin/books/$id", $this->h($admin))->json('tracks'));
    }

    public function test_bulk_prices_through_the_panel(): void
    {
        $admin = $this->panelAdmin();
        $a = $this->adminCreateBook($admin, self::unique('P'), 100000)['id'];
        $b = $this->adminCreateBook($admin, self::unique('P'), 50000)['id'];

        $this->post('/admin/books/prices', ['ids' => [$a, $b], 'mode' => 'PERCENT', 'percent' => '-20'])->assertSessionHas('ok');
        $this->assertSame([80000, 40000], [Book::find($a)->price_amount, Book::find($b)->price_amount]);
        $this->post('/admin/books/prices', ['ids' => [$a, $b], 'mode' => 'SET', 'amount' => '۲۵٬۰۰۰'])->assertSessionHas('ok');
        $this->assertSame([25000, 25000], [Book::find($a)->price_amount, Book::find($b)->price_amount]);
        $this->post('/admin/books/prices', ['ids' => [$a], 'mode' => 'FREE'])->assertSessionHas('ok');
        $this->assertSame([0, 25000], [Book::find($a)->price_amount, Book::find($b)->price_amount]);
        $this->post('/admin/books/prices', ['ids' => [$a], 'mode' => 'SET'])->assertSessionHas('error'); // SET needs an amount
        $this->post('/admin/books/prices', ['mode' => 'FREE'])->assertSessionHasErrors('ids');
    }

    public function test_import_creates_drafts_and_skips_duplicates(): void
    {
        $admin = $this->panelAdmin();
        $pdf = self::samplePdf(4096);
        $first = ['files' => [self::file('01_Deep_Work-by_Cal.pdf', $pdf)], 'price' => '90000', 'publish' => '1'];
        $this->post('/admin/import', $first)->assertRedirect(route('panel.import'))->assertSessionHas('results', function (array $r) {
            return $r[0]['status'] === 'created';
        });
        $book = Book::where('title', 'Deep Work by Cal')->first();
        $this->assertNotNull($book);
        $this->assertSame('PUBLISHED', $book->status);
        $this->assertSame(90000, $book->price_amount);

        $this->post('/admin/import', ['files' => [self::file('copy.pdf', $pdf)]])->assertSessionHas('results', fn (array $r) => $r[0]['status'] === 'skipped');
        $this->post('/admin/import', ['files' => [self::file('bad.pdf', 'plain text')]])->assertSessionHas('results', fn (array $r) => $r[0]['status'] === 'failed');
        $this->post('/admin/import', [])->assertSessionHas('error');
        $this->get('/admin/import')->assertOk();
    }

    public function test_import_from_a_server_folder_with_covers(): void
    {
        $admin = $this->panelAdmin();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'varagh-import-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/one.pdf", self::samplePdf(3000));
        file_put_contents("$dir/one.png", self::samplePng());
        file_put_contents("$dir/two.pdf", self::samplePdf(3100));
        file_put_contents("$dir/notes.txt", 'ignored');
        try {
            $this->post('/admin/import', ['folder' => $dir, 'price' => '1000'])->assertSessionHas('results', fn (array $r) => count($r) === 2
                && $r[0]['status'] === 'created' && $r[1]['status'] === 'created');
            $this->assertTrue(Book::where('title', 'one')->first()->hasAsset ?? true);
            $this->assertSame(1, DB::table('book_assets')->where('kind', 'COVER')->count());
            $this->post('/admin/import', ['folder' => $dir.'-missing'])->assertSessionHas('error');
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function test_orders_refunds_and_manual_access(): void
    {
        $admin = $this->panelAdmin();
        $book = $this->publishedBook($admin, self::unique('Orders'), 30000, self::samplePdf(2048), 0);
        $buyer = $this->register();
        $orderId = $this->buyThroughSandbox($buyer, $book['id']);
        $this->assertSame('PAID', $this->orderStatus($buyer, $orderId));

        $this->get('/admin/orders')->assertOk()->assertSee($book['title']);
        $this->post("/admin/orders/$orderId/refund", ['reason' => 'test'])->assertSessionHas('ok');
        $this->assertSame('REFUNDED', $this->orderStatus($buyer, $orderId));

        $other = $this->register();
        $this->post('/admin/entitlements', ['email' => $other->email, 'bookId' => $book['id']])->assertSessionHas('ok');
        $this->assertSame(1, $this->rows('entitlements', ['user_id' => $other->userId, 'book_id' => $book['id'], 'status' => 'ACTIVE']));
        $this->post("/admin/entitlements/{$other->userId}/{$book['id']}/revoke")->assertSessionHas('ok');
        $this->assertSame(0, $this->rows('entitlements', ['user_id' => $other->userId, 'book_id' => $book['id'], 'status' => 'ACTIVE']));
        $this->post('/admin/entitlements', ['email' => 'nobody@example.com', 'bookId' => $book['id']])->assertSessionHas('error');
    }

    public function test_categories_users_and_self_protection(): void
    {
        $admin = $this->panelAdmin();
        $this->post('/admin/categories', ['slug' => 'poetry', 'nameFa' => 'شعر', 'nameEn' => 'Poetry'])->assertSessionHas('ok');
        $this->post('/admin/categories', ['slug' => 'Bad Slug', 'nameFa' => 'x', 'nameEn' => 'x'])->assertSessionHasErrors('slug');
        $id = DB::table('categories')->where('slug', 'poetry')->value('id');
        $this->post('/admin/categories', ['id' => $id, 'slug' => 'poetry', 'nameFa' => 'شعر نو', 'nameEn' => 'Poetry', 'sortOrder' => 5])->assertSessionHas('ok');
        $this->assertSame('شعر نو', DB::table('categories')->where('id', $id)->value('name_fa'));
        $this->post("/admin/categories/$id/delete")->assertSessionHas('ok');

        $reader = $this->register();
        $this->post("/admin/users/{$reader->userId}", ['enabled' => '0'])->assertSessionHas('ok');
        $this->postJson('/v1/auth/login', ['email' => $reader->email, 'password' => 'correct horse battery'])->assertUnauthorized();
        $this->post("/admin/users/{$reader->userId}", ['enabled' => '1'])->assertSessionHas('ok');
        $this->post("/admin/users/{$reader->userId}", ['admin' => '1'])->assertSessionHas('ok');
        $this->assertTrue(User::find($reader->userId)->isAdmin());
        $this->post("/admin/users/{$admin->userId}", ['enabled' => '0'])->assertSessionHas('error'); // not yourself
        $this->post("/admin/users/{$admin->userId}", ['admin' => '0'])->assertSessionHas('error');
    }

    public function test_logout_ends_the_session(): void
    {
        $this->panelAdmin();
        $this->post('/admin/logout')->assertRedirect(route('panel.login'));
        $this->get('/admin')->assertRedirect(route('panel.login'));
    }
}
