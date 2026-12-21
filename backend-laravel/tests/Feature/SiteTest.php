<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The public website: browsing the store's books and ending at the download page (store button and QR code). */
class SiteTest extends TestCase
{
    public function test_background_webp_sizes_and_fallback(): void
    {
        if (!function_exists('imagewebp')) $this->markTestSkipped('GD WebP required');
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin,'Cover sample',0,self::samplePdf(1000),0)['id'];
        $path = $this->storageRoot.'/covers/'.$id;
        if (!is_dir(dirname($path))) mkdir(dirname($path),0755,true);
        imagepng(imagecreatetruecolor(400,600),$path);
        \Illuminate\Support\Facades\DB::table('books')->where('id',$id)->update(['has_cover'=>true]);
        \Illuminate\Support\Facades\DB::table('book_assets')->where('book_id',$id)->where('kind','COVER')->update(['active'=>false]);
        \Illuminate\Support\Facades\DB::table('book_assets')->insert([
            'id'=>(string)\Illuminate\Support\Str::uuid(),'book_id'=>$id,'kind'=>'COVER','storage_key'=>'covers/'.$id,
            'content_type'=>'image/png','size_bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path),
            'version'=>99,'active'=>true,'created_at'=>now(),
        ]);
        $this->app->usePublicPath($this->storageRoot.'/public');
        $this->artisan('varagh:site-covers')->assertSuccessful();
        $this->artisan('varagh:site-covers')->assertSuccessful();
        $this->assertCount(2,glob(public_path('media/covers/*.webp')));
        $this->get('/books')->assertOk()->assertSee('160w')->assertSee('320w')->assertDontSee('480w');
    }

    public function test_site_metadata_search_privacy_and_conversion(): void
    {
        $page = $this->get('/')->assertOk()->assertSee('aria-label="خانه ورق"', false);
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $page->getContent(), $matches);
        $graph = json_decode($matches[1],true,flags: JSON_THROW_ON_ERROR);
        $this->assertContains('SoftwareApplication',array_column($graph['@graph'],'@type'));
        $this->get('/books?q=secret')->assertOk()->assertSee('noindex,follow')->assertDontSee('canonical" href="http://localhost/books?q=',false);
        foreach (['page_view','page_view','app_download_click','app_download_click'] as $event) {
            $this->post('/site-events', ['event'=>$event,'source'=>'Google'])->assertNoContent();
        }
        foreach (['visitors','download_visitors'] as $event) {
            $this->assertDatabaseHas('site_metrics',['event'=>$event,'hits'=>1]);
        }
        $this->postJson('/site-events',['event'=>'signup_completed','source'=>'Direct'])->assertUnprocessable();
    }

    public function test_the_home_page_shows_books_and_the_way_to_the_app(): void
    {
        config(['varagh.site.download_url' => 'https://varagh.m-id.ir/download/varagh.apk']);
        $admin = $this->registerAdmin();
        $title = self::unique('کتاب خانه');
        $this->publishedBook($admin, $title, 0, self::samplePdf(1000), 0);
        $this->adminCreateBook($admin, self::unique('پیش‌نویس پنهان'), 0); // drafts never show

        $page = $this->get('/')->assertOk()->assertSee($title)->assertSee('https://varagh.m-id.ir/download/varagh.apk', false)
            ->assertSee('<svg', false)->assertSee('aria-label="QR"', false)->assertDontSee('پیش‌نویس پنهان');
        $this->assertStringContainsString('dir="rtl"', $page->getContent());
    }

    public function test_books_can_be_searched_and_filtered_and_each_has_a_page(): void
    {
        $admin = $this->registerAdmin();
        $first = self::unique('Morrie');
        $second = self::unique('Gatsby');
        $id = $this->publishedBook($admin, $first, 50000, self::samplePdf(1000), 0)['id'];
        $this->publishedBook($admin, $second, 0, self::samplePdf(1000), 0);

        $this->get('/books')->assertOk()->assertSee($first)->assertSee($second);
        $this->get('/books?q='.urlencode($first))->assertOk()->assertSee($first)->assertDontSee($second);

        $book = $this->get("/books/$id")->assertOk()->assertSee($first)->assertSee('ویژهٔ اعضای طلایی')
            ->assertSee('خواندن در اپ ورق')->assertSee('og:title', false);
        $this->assertStringContainsString("<title>{$first}", $book->getContent());
    }

    public function test_a_book_in_several_languages_lists_them(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin, self::unique('Multi'), 0, self::samplePdf(1000), 0)['id'];
        $this->post("/v1/admin/books/{$id}/editions", ['language' => 'en', 'title' => 'The English Title', 'file' => self::file('en.pdf', self::samplePdf(1100))],
            $this->h($admin, ['Accept' => 'application/json']))->assertOk();

        $this->get("/books/$id")->assertOk()->assertSee('به هر زبانی که دوست داری')->assertSee('The English Title')->assertSee('انگلیسی');
        $this->get('/books')->assertSee('۲ زبان');
    }

    public function test_the_download_page_sitemap_and_missing_pages(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin, self::unique('Mapped'), 0, self::samplePdf(1000), 0)['id'];

        $this->get('/download')->assertOk()->assertSee('کتابخانه‌ات را همراهت ببر')->assertSee('دانلود مستقیم APK')->assertSee('/download/varagh.apk', false)->assertDontSee('cafebazaar.ir')->assertSee('aria-label="QR"', false);
        $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertSee("/books/$id", false);

        // People get a friendly page; the API keeps answering JSON.
        $this->get('/books/not-a-book')->assertNotFound()->assertSee('این صفحه پیدا نشد');
        $this->get('/no-such-page')->assertNotFound()->assertSee('این صفحه پیدا نشد');
        $this->getJson('/v1/books/not-a-book')->assertNotFound()->assertJsonPath('code', 'BOOK_NOT_FOUND');
        $this->get('/v1/no-such-endpoint')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->get('/admin')->assertRedirect(); // the panel still works
    }
}
