<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The sample pack: one click adds books in several languages with audio; one click removes them. */
class DemoContentTest extends TestCase
{
    public function test_sample_books_are_installed_published_and_removed_from_the_panel(): void
    {
        // the production limits (the test suite keeps them tiny to exercise the size checks)
        config(['varagh.storage.max_cover_bytes' => 5 * 1024 * 1024, 'varagh.storage.max_pdf_bytes' => 512 * 1024 * 1024, 'varagh.storage.max_audio_bytes' => 1024 * 1024 * 1024]);
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));
        $this->get(route('panel.dashboard'))->assertOk()->assertSee('افزودن کتاب‌های نمونه');

        $this->post(route('panel.demo.install'))->assertRedirect()->assertSessionHas('ok');
        $books = collect($this->getJson('/v1/books?size=50')->json('items'))->keyBy('title');
        $this->assertTrue($books->has('رباعیات خیام'));
        $this->assertTrue($books->has('باغ کوچکِ ماه'));
        $this->assertTrue($books->has('هنر آهسته خواندن'));

        // the story: three languages and three narrated chapters, free
        $moon = $books['باغ کوچکِ ماه'];
        $this->assertSame(['fa', 'ar', 'en'], $moon['languages']);
        $detail = $this->getJson("/v1/books/{$moon['id']}")->json();
        $this->assertTrue($detail['hasAudiobook']);
        $this->assertSame(['fa', 'ar', 'en'], array_column($detail['editions'], 'language'));
        $manifest = $this->getJson("/v1/books/{$moon['id']}/audio")->assertOk()->json();
        $this->assertCount(3, $manifest['tracks']);
        $this->get(parse_url($manifest['tracks'][0]['streamUrl'], PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'audio/wav');

        // the Rubaiyat's second part has chapter marks; the essay is a paid book without audio
        $rubaiyat = $this->getJson("/v1/books/{$books['رباعیات خیام']['id']}/audio")->json();
        $this->assertCount(2, $rubaiyat['tracks'][1]['chapters']);
        $this->assertSame('GOLD', $books['هنر آهسته خواندن']['access']);
        $this->assertFalse($books['هنر آهسته خواندن']['hasAudiobook']);

        // every sample book has a banner poster in Persian, English and Russian; the visitor's country picks one
        $banners = $this->withServerVariables(['REMOTE_ADDR' => '77.88.8.8'])->getJson('/v1/books/banners')->assertOk()->json();
        $this->assertCount(3, $banners);
        foreach ($banners as $banner) {
            $this->assertStringContainsString('/posters/ru?v=1', $banner['posterUrl']);
        }
        $this->get(parse_url($banners[0]['posterUrl'], PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'image/png');

        // a pack installed before posters existed gets them on the next click
        $this->get(route('panel.dashboard'))->assertDontSee('افزودن پوسترهای بنر');
        DB::table('book_posters')->where('book_id', $moon['id'])->delete();
        $this->get(route('panel.dashboard'))->assertSee('افزودن پوسترهای بنر');
        $this->post(route('panel.demo.install'))->assertSessionHas('ok', '3 پوستر بنر به کتاب‌های نمونه اضافه شد.');
        $this->assertSame(9, DB::table('book_posters')->count());

        // a second click adds nothing; removing takes every sample book and its files away
        $this->post(route('panel.demo.install'))->assertSessionHas('ok', 'کتاب‌های نمونه از قبل نصب شده بودند.');
        $this->assertSame(3, DB::table('book_tags')->where('tag', 'varagh-demo')->count());
        $this->get(route('panel.dashboard'))->assertSee('حذف 3 کتاب نمونه');
        $this->post(route('panel.demo.remove'))->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(0, DB::table('books')->count());
        $this->assertSame([], glob($this->storageRoot.'/audio/*') ?: []);
        $this->assertSame(0, DB::table('book_posters')->count());
    }
}
