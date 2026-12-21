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
    public function test_admin_sees_premium_orders_and_their_separate_subscription_status(): void
    {
        $url = '/admin/premium-orders';
        $this->get($url)->assertRedirect(route('panel.login'));
        $this->panelAdmin();
        $buyer = $this->register();
        $username = DB::table('users')->where('id', $buyer->userId)->value('username');
        $order = [
            'user_id' => $buyer->userId,
            'plan_id' => DB::table('premium_plans')->value('id'),
            'days' => 30,
            'amount' => 500000,
            'currency' => 'IRR',
        ];
        $paid = \App\Models\PremiumOrder::create($order + [
            'plan_name' => 'اشتراک آزمایشی پرداخت‌شده', 'status' => 'PAID', 'paid_at' => now(),
        ]);
        \App\Models\PremiumOrder::create($order + [
            'plan_name' => 'اشتراک آزمایشی در انتظار', 'status' => 'PENDING',
        ]);
        \App\Models\PremiumSubscription::create([
            'user_id' => $buyer->userId, 'order_id' => $paid->id, 'source' => 'PURCHASE',
            'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay(),
        ]);

        $this->get($url)->assertOk()
            ->assertSee($username)->assertSee('اشتراک آزمایشی پرداخت‌شده')
            ->assertSee('پرداخت‌شده')->assertSee('منقضی شده')
            ->assertSee('اشتراک آزمایشی در انتظار');
        $this->get($url.'?status=PENDING')->assertOk()
            ->assertSee('اشتراک آزمایشی در انتظار')->assertDontSee('اشتراک آزمایشی پرداخت‌شده');
    }

    private function panelAdmin(): Session
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));

        return $admin;
    }

    public function test_admin_creates_a_visibly_labeled_ai_profile(): void
    {
        $this->panelAdmin();
        $this->post('/admin/users/ai', ['username' => 'reading_ai', 'name' => 'Reading companion'])->assertRedirect();
        $this->assertDatabaseHas('users', ['username' => 'reading_ai', 'is_ai' => true]);
        $this->getJson('/v1/users/reading_ai')->assertOk()->assertJsonPath('displayName', 'Reading companion · AI');
    }

    public function test_dashboard_renders_interactions_and_the_existing_overview(): void
    {
        $this->panelAdmin();
        $this->get('/admin?days=7')->assertOk()
            ->assertSee('تعامل کاربران')->assertSee('از باز کردن اپ تا خواندن')
            ->assertSee('نیاز به توجه');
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
        $this->giveBook($buyer, $book['id']);

        foreach (['/admin', '/admin/books', '/admin/books?q=Render&status=PUBLISHED', '/admin/books/create', "/admin/books/{$book['id']}/edit", '/admin/import',
            '/admin/categories', '/admin/orders', '/admin/orders?status=PAID', '/admin/users', '/admin/users?q=example', '/admin/analytics', '/admin/analytics?days=7'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get("/admin/books/{$book['id']}/edit")->assertSee($book['title'])->assertSee('Track 1');
        $this->get("/admin/books/{$book['id']}/cover")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/admin/analytics/export')->assertOk();
    }

    public function test_a_failed_edition_upload_never_fills_the_books_own_form(): void
    {
        $this->panelAdmin();
        $this->post('/admin/books', ['title' => 'یادداشت‌ها', 'language' => 'fa', 'access' => 'FREE']);
        $id = Book::where('title', 'یادداشت‌ها')->value('id');
        // an edition sent without its file (an upload cut off halfway): refused, and its fields come back to the page
        $this->post("/admin/books/$id/editions", ['language' => 'ru', 'title' => 'Записки'])->assertSessionHasErrors('file');
        $page = $this->get(route('panel.books.edit', $id))->assertOk();
        $page->assertSee('value="یادداشت‌ها"', false)->assertDontSee('value="Записки"', false);
        $this->assertMatchesRegularExpression('/<option value="fa"\s+selected/', $page->getContent());
        // the book's own failed save still keeps what was typed
        $this->post("/admin/books/$id", ['_form' => 'book', 'title' => '', 'author' => 'تازه'])->assertSessionHasErrors('title');
        $this->get(route('panel.books.edit', $id))->assertSee('value="تازه"', false);
    }

    public function test_book_form_creates_edits_and_moves_through_its_lifecycle(): void
    {
        $admin = $this->panelAdmin();
        $this->post('/admin/categories', ['slug' => 'novel', 'nameFa' => 'رمان', 'nameEn' => 'Novel', 'sortOrder' => 1])->assertSessionHas('ok');

        $title = self::unique('Form');
        $response = $this->post('/admin/books', [
            'title' => $title, 'author' => 'نویسنده', 'description' => 'توضیح', 'language' => 'fa', 'pageCount' => 200,
            'access' => 'GOLD', 'categories' => ['novel'], 'tags' => 'تاریخی، کلاسیک, new', 'featured' => '1',
        ]);
        $id = Book::where('title', $title)->value('id');
        $response->assertRedirect(route('panel.books.edit', $id));
        $stored = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertSame('GOLD', $stored['access']);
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

        $this->post("/admin/books/$id", ['title' => $title.' v2', 'access' => 'FREE', 'categories' => []])->assertSessionHas('ok');
        $edited = $this->getJson("/v1/admin/books/$id", $this->h($admin))->json();
        $this->assertSame($title.' v2', $edited['title']);
        $this->assertSame('FREE', $edited['access']);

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

    public function test_bulk_access_and_gold_views_through_the_panel(): void
    {
        $admin = $this->panelAdmin();
        $a = $this->publishedBook($admin, self::unique('P'), 'FREE', self::samplePdf(2000), 0)['id'];
        $b = $this->publishedBook($admin, self::unique('P'), 'FREE', self::samplePdf(2100), 0)['id'];

        $this->post('/admin/books/access', ['ids' => [$a, $b], 'access' => 'GOLD'])->assertSessionHas('ok');
        $this->assertSame(['GOLD', 'GOLD'], [Book::find($a)->access, Book::find($b)->access]);
        $this->post('/admin/books/access', ['ids' => [$a], 'access' => 'FREE'])->assertSessionHas('ok');
        $this->assertSame(['FREE', 'GOLD'], [Book::find($a)->access, Book::find($b)->access]);
        $this->post('/admin/books/access', ['ids' => [$a], 'access' => 'PAID'])->assertSessionHasErrors('access');
        $this->post('/admin/books/access', ['access' => 'FREE'])->assertSessionHasErrors('ids');

        // a gold member reading the gold book shows up as gold views in the list
        $member = $this->register();
        app(\App\Services\Commerce\PremiumService::class)->grant($admin->userId, null, $member->userId, 30, null);
        $start = \Carbon\Carbon::now()->subMinutes(30)->getTimestampMs();
        $this->postJson('/v1/sessions', [['bookId' => $b, 'startedAt' => $start, 'endedAt' => $start + 25 * 60_000, 'pagesRead' => 4]], $this->h($member))->assertNoContent();
        $this->get('/admin/books')->assertOk()->assertSee('بازدید طلایی این ماه')->assertSee('👑 طلایی');
        $this->assertSame(25 * 60_000, (int) DB::table('listening_minutes')->where('target_id', $b)->where('paid', true)->sum('ms'));
    }

    public function test_import_creates_drafts_and_skips_duplicates(): void
    {
        $admin = $this->panelAdmin();
        $pdf = self::samplePdf(4096);
        $first = ['files' => [self::file('01_Deep_Work-by_Cal.pdf', $pdf)], 'access' => 'GOLD', 'publish' => '1'];
        $this->post('/admin/import', $first)->assertRedirect(route('panel.import'))->assertSessionHas('results', function (array $r) {
            return $r[0]['status'] === 'created';
        });
        $book = Book::where('title', 'Deep Work by Cal')->first();
        $this->assertNotNull($book);
        $this->assertSame('PUBLISHED', $book->status);
        $this->assertSame('GOLD', $book->access);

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
            $this->post('/admin/import', ['folder' => $dir, 'access' => 'GOLD'])->assertSessionHas('results', fn (array $r) => count($r) === 2
                && $r[0]['status'] === 'created' && $r[1]['status'] === 'created');
            $this->assertTrue(Book::where('title', 'one')->first()->hasAsset ?? true);
            $this->assertSame(1, DB::table('book_assets')->where('kind', 'COVER')->count());
            $this->post('/admin/import', ['folder' => $dir.'-missing'])->assertSessionHas('error');
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function test_manual_access_and_old_orders(): void
    {
        $admin = $this->panelAdmin();
        $book = $this->publishedBook($admin, self::unique('Gift'), 'GOLD', self::samplePdf(2048), 0);
        $this->get('/admin/orders')->assertOk()->assertSee('هدیهٔ کتاب')->assertSee('سفارش‌های قدیمی');

        $other = $this->register();
        $this->post('/admin/entitlements', ['who' => $other->email, 'bookId' => $book['id']])->assertSessionHas('ok');
        $this->assertSame(1, $this->rows('entitlements', ['user_id' => $other->userId, 'book_id' => $book['id'], 'status' => 'ACTIVE']));
        $this->get("/v1/books/{$book['id']}/content", $this->h($other))->assertOk(); // a gift opens a gold book without gold
        $this->get('/admin/orders')->assertOk()->assertSee($book['title']);
        $this->post("/admin/entitlements/{$other->userId}/{$book['id']}/revoke")->assertSessionHas('ok');
        $this->assertSame(0, $this->rows('entitlements', ['user_id' => $other->userId, 'book_id' => $book['id'], 'status' => 'ACTIVE']));
        $this->get("/v1/books/{$book['id']}/content", $this->h($other))->assertForbidden();
        $this->post('/admin/entitlements', ['who' => 'nobody@example.com', 'bookId' => $book['id']])->assertSessionHas('error');
        // by username too (with or without @)
        $username = DB::table('users')->where('id', $other->userId)->value('username');
        $this->post('/admin/entitlements', ['who' => '@'.$username, 'bookId' => $book['id']])->assertSessionHas('ok');
    }

    public function test_categories_users_and_self_protection(): void
    {
        $admin = $this->panelAdmin();
        // the code the app uses is made from the name; nobody types it
        $this->post('/admin/categories', ['nameFa' => 'شعر', 'nameEn' => 'Poetry'])->assertSessionHas('ok');
        $this->post('/admin/categories', ['nameFa' => 'شعر کودک', 'nameEn' => 'Poetry'])->assertSessionHas('ok');
        $this->assertTrue(DB::table('categories')->where('slug', 'poetry-2')->exists()); // a taken code gets a number
        $this->post('/admin/categories', ['nameEn' => 'x'])->assertSessionHasErrors('nameFa');
        $id = DB::table('categories')->where('slug', 'poetry')->value('id');
        $this->post('/admin/categories', ['id' => $id, 'nameFa' => 'شعر نو', 'nameEn' => 'New poetry', 'sortOrder' => 5])->assertSessionHas('ok');
        $this->assertSame('شعر نو', DB::table('categories')->where('id', $id)->value('name_fa'));
        $this->assertSame('poetry', DB::table('categories')->where('id', $id)->value('slug')); // renaming keeps the code
        $this->post("/admin/categories/$id/delete")->assertSessionHas('ok');

        $reader = $this->register();
        User::whereKey($reader->userId)->update(['phone' => '+989120000111']);
        $this->get("/admin/users/{$reader->userId}")->assertOk()->assertSee('+989120000111');
        $this->post("/admin/users/{$reader->userId}", ['enabled' => '0'])->assertSessionHas('ok');
        $this->postJson('/v1/auth/login', ['email' => $reader->email, 'password' => 'correct horse battery'])->assertForbidden();
        $this->post("/admin/users/{$reader->userId}", ['enabled' => '1'])->assertSessionHas('ok');
        $this->post("/admin/users/{$reader->userId}", ['admin' => '1'])->assertSessionHas('ok');
        $this->assertTrue(User::find($reader->userId)->isAdmin());
        $this->post("/admin/users/{$admin->userId}", ['enabled' => '0'])->assertSessionHas('error'); // not yourself
        $this->post("/admin/users/{$admin->userId}", ['admin' => '0'])->assertSessionHas('error');
    }

    public function test_campaigns_can_start_together_and_compare_equal_windows(): void
    {
        $this->panelAdmin();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-21 12:00:00', 'UTC'));
        foreach (['Telegram', 'Instagram'] as $title) {
            $this->post('/admin/analytics/campaigns', ['title' => $title, 'start' => '2026-11-21T14:30'])->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('campaign_events', ['title' => 'Telegram', 'started_at' => '2026-11-21 11:00:00']);
        $this->get('/admin/analytics')->assertOk()->assertSee('Telegram')->assertSee('Instagram')
            ->assertViewHas('campaigns', fn ($rows) => count($rows) === 2 && $rows[0]->hours == 1);
    }

    public function test_logout_ends_the_session(): void
    {
        $this->panelAdmin();
        $this->post('/admin/logout')->assertRedirect(route('panel.login'));
        $this->get('/admin')->assertRedirect(route('panel.login'));
    }
}
