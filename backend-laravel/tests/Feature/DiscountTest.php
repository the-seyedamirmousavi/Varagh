<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Services\Commerce\DiscountService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Session;
use Tests\TestCase;

/** Discounts with conditions, as readers meet them: the price in the store, free downloads and orders. */
class DiscountTest extends TestCase
{
    private Session $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->registerAdmin();
        config(['varagh.analytics.timezone' => 'UTC']);
    }

    private function category(string $slug): void
    {
        $this->postJson('/v1/admin/categories', ['slug' => $slug, 'nameFa' => $slug.'-fa', 'nameEn' => $slug], $this->h($this->admin))->assertCreated();
    }

    private function book(int $price, array $categories = []): string
    {
        $id = $this->publishedBook($this->admin, self::unique('Disc'), $price, self::samplePdf(2048 + random_int(1, 500)), 0)['id'];
        if ($categories !== []) {
            $b = $this->getJson("/v1/admin/books/$id", $this->h($this->admin))->json();
            $this->putJson("/v1/admin/books/$id", ['title' => $b['title'], 'priceAmount' => $price, 'priceCurrency' => 'IRR', 'categories' => $categories], $this->h($this->admin))->assertOk();
        }

        return $id;
    }

    private function discount(array $spec): Discount
    {
        return app(DiscountService::class)->create($this->admin->userId, $spec + ['name' => 'Test discount']);
    }

    private function seen(string $installId, string $bookId): array
    {
        return $this->getJson("/v1/books/$bookId", ['X-Install-Id' => $installId])->assertOk()->json();
    }

    public function test_the_store_shows_the_discounted_price_only_on_the_books_it_covers(): void
    {
        $this->category('motivation');
        $this->category('novel');
        $covered = $this->book(100000, ['motivation']);
        $other = $this->book(100000, ['novel']);
        $this->discount(['percent' => 50, 'scope' => 'categories', 'categories' => ['motivation'], 'occasion' => 'شب یلدا']);

        $d = $this->getJson("/v1/books/$covered")->assertOk()->json();
        $this->assertSame(50000, $d['price']['amount']);
        $this->assertSame(100000, $d['originalPrice']['amount']);
        $this->assertSame(50, $d['discount']['percent']);
        $this->assertSame('شب یلدا', $d['discount']['occasion']);
        $this->assertArrayNotHasKey('pdfSha256', $d, 'half price is not free: no anonymous download');

        $o = $this->getJson("/v1/books/$other")->json();
        $this->assertSame(100000, $o['price']['amount']);
        $this->assertArrayNotHasKey('discount', $o);
        $list = collect($this->getJson('/v1/books?size=50')->json('items'))->keyBy('id');
        $this->assertSame(50000, $list[$covered]['price']['amount']);
    }

    public function test_the_first_installs_get_books_free_for_a_window_of_days_and_nobody_else(): void
    {
        $paid = $this->book(80000);
        $this->discount(['percent' => 100, 'audience' => 'first_installs', 'firstInstalls' => 2, 'installWindowDays' => 30]);
        [$a, $b, $c] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        foreach ([$a, $b, $c] as $install) { // they show up in this order
            $this->getJson('/v1/config', ['X-Install-Id' => $install])->assertOk();
            usleep(2000);
        }

        $first = $this->seen($a, $paid);
        $this->assertSame(0, $first['price']['amount']);
        $this->assertArrayHasKey('pdfSha256', $first, 'free for this reader: the app can download it without an account');
        $this->assertSame(0, $this->seen($b, $paid)['price']['amount']);
        $this->assertSame(80000, $this->seen($c, $paid)['price']['amount'], 'the third installation is not among the first two');
        $this->assertSame(80000, $this->getJson("/v1/books/$paid")->json('price.amount'), 'no installation id, no discount');

        $this->get("/v1/books/$paid/content", ['X-Install-Id' => $a])->assertOk();
        $this->get("/v1/books/$paid/content", ['X-Install-Id' => $c])->assertUnauthorized();
        $this->assertSame(1, DB::table('discount_redemptions')->where('install_id', $a)->count());

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->assertSame(80000, $this->seen($a, $paid)['price']['amount'], 'a month after installing, it is over');
    }

    public function test_only_the_first_n_people_get_it_and_they_keep_it(): void
    {
        $x = $this->book(50000);
        $y = $this->book(60000);
        $this->discount(['percent' => 100, 'maxRedemptions' => 1]);
        [$a, $b] = [(string) Str::uuid(), (string) Str::uuid()];

        $this->assertSame(0, $this->seen($b, $x)['price']['amount'], 'free for everyone until somebody takes it');
        $this->get("/v1/books/$x/content", ['X-Install-Id' => $a])->assertOk();
        $this->assertSame(50000, $this->seen($b, $x)['price']['amount'], 'the one place is taken');
        $this->assertSame(0, $this->seen($a, $y)['price']['amount'], 'the person who has it keeps it on other books too');
        $this->get("/v1/books/$x/content", ['X-Install-Id' => $a])->assertOk(); // a second download is not a second person
        $this->assertSame(1, DB::table('discount_redemptions')->distinct()->count('subject'));
    }

    public function test_the_biggest_running_discount_wins_and_switched_off_scheduled_or_ended_ones_do_nothing(): void
    {
        $this->category('poetry');
        $book = $this->book(100000, ['poetry']);
        $this->discount(['percent' => 30]);
        $this->discount(['percent' => 60, 'scope' => 'categories', 'categories' => ['poetry']]);
        $this->discount(['percent' => 90, 'active' => false]);
        $this->discount(['percent' => 95, 'startsAt' => Carbon::now()->addDay()->toIso8601String()]);
        $this->discount(['percent' => 99, 'startsAt' => Carbon::now()->subDays(3)->toIso8601String(), 'endsAt' => Carbon::now()->subDay()->toIso8601String()]);

        $this->assertSame(40000, $this->getJson("/v1/books/$book")->json('price.amount'));
    }

    public function test_an_order_is_priced_with_the_discount_and_paying_counts_as_a_use(): void
    {
        $book = $this->book(100000);
        $d = $this->discount(['percent' => 25, 'maxRedemptions' => 10]);
        $reader = $this->register();

        $order = $this->createOrder($reader, $book);
        $this->assertSame(75000, $order['price']['amount']);
        $row = DB::table('orders')->where('id', $order['id'])->first();
        $this->assertSame([100000, $d->id], [(int) $row->original_amount, $row->discount_id]);
        $this->payOrder($reader, $order['id']);
        $this->assertSame(1, DB::table('discount_redemptions')->where('discount_id', $d->id)->where('user_id', $reader->userId)->count());
    }

    public function test_bad_descriptions_are_refused_with_a_reason(): void
    {
        $s = app(DiscountService::class);
        foreach ([
            [['percent' => 0], 'INVALID_PERCENT'],
            [['percent' => 50, 'scope' => 'categories', 'categories' => ['no-such']], 'UNKNOWN_CATEGORY'],
            [['percent' => 50, 'audience' => 'first_installs'], 'NO_FIRST_INSTALLS'],
            [['percent' => 50, 'startsAt' => '2026-12-21', 'endsAt' => '2026-12-20'], 'INVALID_DATES'],
            [['percent' => 50, 'startsAt' => 'tomorrow-ish nonsense'], 'INVALID_DATE'],
        ] as [$spec, $code]) {
            try {
                $s->normalize($spec + ['name' => 'x']);
                $this->fail("expected $code");
            } catch (\App\Support\ApiException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        // a bare end date means the end of that day, Tehran time by default
        config(['varagh.analytics.timezone' => 'Asia/Tehran']);
        $a = $s->normalize(['name' => 'yalda', 'percent' => 100, 'startsAt' => '2026-12-21 18:00', 'endsAt' => '2026-12-22']);
        $this->assertSame('2026-12-21 14:30', $a['starts_at']->format('Y-m-d H:i'));
        $this->assertSame('2026-12-22 20:29', $a['ends_at']->format('Y-m-d H:i'));
        $this->assertStringContainsString('رایگان', $s->describe($a));
    }

    public function test_the_panel_creates_previews_edits_switches_and_deletes(): void
    {
        $this->category('motivational');
        $this->book(30000, ['motivational']);
        $this->post('/admin/login', ['email' => $this->admin->email, 'password' => 'admin password 123']);
        $this->get('/admin/discounts')->assertOk()->assertSee('هنوز تخفیفی نساخته‌اید');
        $this->get('/admin/discounts/new')->assertOk()->assertSee('روی کدام کتاب‌ها');

        $form = ['name' => 'یلدا', 'occasion' => 'شب یلدا', 'percent' => '100', 'scope' => 'categories', 'categories' => ['motivational'],
            'audience' => 'everyone', 'maxRedemptions' => '100', 'startsAt' => '2026-12-21T18:00', 'endsAt' => '2026-12-22T06:00', 'active' => '1'];
        $this->post('/admin/discounts/preview', $form)->assertOk()->assertSee('پیش‌نمایش')->assertSee('۱۰۰ نفر اولی', false);
        $this->assertSame(0, Discount::count(), 'a preview saves nothing');

        $this->post('/admin/discounts', $form)->assertRedirect()->assertSessionHas('ok');
        $d = Discount::first();
        $this->assertSame(['CATEGORIES', 100, 100], [$d->scope, $d->percent, $d->max_redemptions]);
        $this->get('/admin/discounts')->assertOk()->assertSee('یلدا')->assertSee('زمان‌بندی‌شده');
        $this->get("/admin/discounts/{$d->id}")->assertOk()->assertSee('چه کسانی استفاده کردند');

        $this->post("/admin/discounts/{$d->id}", ['percent' => '50'] + $form)->assertSessionHas('ok');
        $this->assertSame(50, $d->fresh()->percent);
        $this->post("/admin/discounts/{$d->id}/toggle")->assertSessionHas('ok');
        $this->assertFalse($d->fresh()->active);
        $this->post('/admin/discounts', ['scope' => 'categories', 'categories' => ['ghost']] + $form)->assertSessionHas('error');
        $this->post("/admin/discounts/{$d->id}/delete")->assertRedirect(route('panel.discounts'));
        $this->assertSame(0, Discount::count());
    }
}
