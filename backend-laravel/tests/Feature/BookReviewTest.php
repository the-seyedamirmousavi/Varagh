<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** «نظر خواننده‌ها» on store books: one review per reader, an average on the book, reports and the panel's decisions. */
class BookReviewTest extends TestCase
{
    public function test_readers_review_a_book_and_everyone_sees_the_average(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Review'), 'FREE', self::samplePdf(2048), 0)['id'];
        $a = $this->register();
        $b = $this->register();

        $this->getJson("/v1/books/$book/reviews")->assertOk()->assertJson(['average' => null, 'count' => 0, 'items' => []]);
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 5, 'body' => 'ترجمهٔ روانی دارد'])->assertUnauthorized();
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 5, 'body' => 'ترجمهٔ روانی دارد'], $this->h($a))->assertOk()->assertJsonPath('count', 1);
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 2], $this->h($b))->assertOk();
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 4, 'body' => 'فصل آخر عالی بود'], $this->h($b))->assertOk(); // replaces, not a second one
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 9], $this->h($a))->assertStatus(422)->assertJsonPath('code', 'INVALID_STARS');

        $list = $this->getJson("/v1/books/$book/reviews")->assertOk()->json();
        $this->assertSame(2, $list['count']);
        $this->assertEquals(4.5, $list['average']);
        $this->assertSame([5 => 1, 4 => 1, 3 => 0, 2 => 0, 1 => 0], $list['stars']);
        $this->assertCount(2, $list['items']);
        $this->assertNull($list['mine']);
        $this->assertSame(4, $this->getJson("/v1/books/$book/reviews", $this->h($b))->json('mine.stars'));
        // the book's page and the store list carry the average too
        $this->getJson("/v1/books/$book")->assertJsonPath('ratingCount', 2)->assertJsonPath('rating', 4.5);
        $this->assertSame(2, collect($this->getJson('/v1/books')->json('items'))->firstWhere('id', $book)['ratingCount']);
        // an expired token does not hide the reviews
        $this->getJson("/v1/books/$book/reviews", ['Authorization' => 'Bearer stale'])->assertOk()->assertJsonPath('count', 2);

        $this->deleteJson("/v1/books/$book/reviews/mine", [], $this->h($b))->assertOk()->assertJsonPath('count', 1)->assertJsonPath('mine', null);
        $this->getJson("/v1/books/$book")->assertJsonPath('rating', 5);
        $this->getJson('/v1/books/'.\Illuminate\Support\Str::uuid().'/reviews')->assertNotFound();
    }

    public function test_reported_reviews_hide_until_the_panel_decides(): void
    {
        config(['varagh.voices.hide_after_reports' => 2]);
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Reported'), 'FREE', self::samplePdf(2048), 0)['id'];
        $writer = $this->register();
        $this->putJson("/v1/books/$book/reviews/mine", ['stars' => 1, 'body' => 'تبلیغ سایت من'], $this->h($writer))->assertOk();
        $id = DB::table('book_reviews')->value('id');

        $this->postJson("/v1/book-reviews/$id/report", ['reason' => 'spam'], $this->h($writer))->assertStatus(422); // not one's own
        foreach ([$this->register(), $this->register()] as $reader) {
            $this->postJson("/v1/book-reviews/$id/report", ['reason' => 'SPAM'], $this->h($reader))->assertNoContent();
        }
        $this->assertSame(0, $this->getJson("/v1/books/$book/reviews")->json('count'), 'hidden, and out of the average');
        $this->assertCount(0, $this->getJson("/v1/books/$book/reviews")->json('items'));
        $this->assertTrue($this->getJson("/v1/books/$book/reviews", $this->h($writer))->json('mine.hidden'), 'the writer still sees it');

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get('/admin')->assertOk()->assertSee('نظرهای گزارش‌شدهٔ کتاب‌ها');
        $this->get('/admin/reviews')->assertOk()->assertSee('تبلیغ سایت من');
        $this->get("/admin/reviews?book=$book")->assertOk()->assertSee('تبلیغ سایت من');
        $this->post("/admin/reviews/$id", ['action' => 'SHOW'])->assertSessionHas('ok');
        $this->assertSame(1, $this->getJson("/v1/books/$book/reviews")->json('count'));
        $this->post("/admin/reviews/$id", ['action' => 'DELETE'])->assertSessionHas('ok');
        $this->assertSame(0, DB::table('book_reviews')->count());
        $this->getJson("/v1/books/$book")->assertJsonPath('ratingCount', 0);
    }
}
