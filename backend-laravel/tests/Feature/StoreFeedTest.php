<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreFeedTest extends TestCase
{
    public function test_localized_author_filter_includes_titles_without_translated_author(): void
    {
        $admin = $this->registerAdmin();
        $first = $this->publishedBook($admin, 'Sense and Sensibility', 'FREE', self::samplePdf(200), 0)['id'];
        $second = $this->publishedBook($admin, 'Emma', 'FREE', self::samplePdf(200), 0)['id'];
        $author = 'Austen, Jane, 1775-1817';
        $label = 'جین آستن';
        \App\Models\Book::findOrFail($second)->update(['author' => 'Austen, Jane; Smith, Alice [Translator]']);
        \App\Models\Book::findOrFail($first)->update(['author' => $author, 'studio_process_signatures' => ['receipt' => [
            'stage' => 'TRANSLATE_AUTHOR', 'language' => 'fa', 'signature' => 'signed',
            'authorName' => $label, 'sourceAuthorSha256' => hash('sha256', $author),
            'files' => ['authors' => hash('sha256', $label)], 'version' => 1, 'recordedAt' => now()->toISOString(),
        ]]]);

        $response = $this->getJson('/v1/books?sort=EDITION_DESC&author='.rawurlencode($label))
            ->assertOk()->assertJsonPath('totalItems', 2);
        $this->assertEqualsCanonicalizing([$first, $second], array_column($response->json('items'), 'id'));
        $this->assertSame([$label, $label], array_column($response->json('items'), 'author'));
    }

    public function test_dostoyevsky_works_match_the_persian_author_without_receipts(): void
    {
        $admin = $this->registerAdmin();
        $first = $this->publishedBook($admin, 'برادران کارامازوف', 'FREE', self::samplePdf(200), 0)['id'];
        $second = $this->publishedBook($admin, 'Crime and Punishment', 'FREE', self::samplePdf(200), 0)['id'];
        \App\Models\Book::findOrFail($first)->update(['author' => 'فیودور داستایفسکی']);
        \App\Models\Book::findOrFail($second)->update([
            'author' => 'Dostoyevsky, Fyodor, 1821-1881; Garnett, Constance [Translator]',
        ]);
        $response = $this->getJson('/v1/books?author='.rawurlencode('فیودور داستایفسکی'))
            ->assertOk()->assertJsonPath('totalItems', 2);
        $this->assertEqualsCanonicalizing([$first, $second], array_column($response->json('items'), 'id'));
        $authorId = $response->json('items.0.authorId');
        $this->assertNotNull($authorId);
        $this->assertSame($authorId, $response->json('items.1.authorId'));
        $this->getJson('/v1/books?authorId='.$authorId)->assertOk()->assertJsonPath('totalItems', 2);
        $this->getJson('/v1/books/authors')->assertOk()->assertJsonFragment(['id' => $authorId, 'bookCount' => 2]);
    }

    public function test_store_search_matches_localized_titles_without_exposing_drafts(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin,'The Secret Garden','FREE',self::samplePdf(200),0)['id'];
        $draft = $this->adminCreateBook($admin,'Draft garden',0)['id'];
        DB::table('books')->whereIn('id',[$id,$draft])->update([
            'language'=>'en', 'has_pdf'=>false, 'edition_number'=>0,
            'titles'=>json_encode(['fa'=>'باغ مخفی','fr'=>'Le Jardin Secret']),
        ]);
        foreach (['باغ مخفی','مخفی','The Secret Garden','jardin'] as $term) {
            $this->getJson('/v1/books?q='.rawurlencode($term))->assertOk()
                ->assertJsonPath('totalItems',1)->assertJsonPath('items.0.id',$id);
        }
        foreach (['%','_','fa'] as $term) {
            $this->getJson('/v1/books?q='.rawurlencode($term))->assertOk()->assertJsonPath('totalItems',0);
        }
    }

    public function test_home_and_banners_rotate_seventy_thirty_with_stable_scroll_and_new_signatures(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $base = (array) DB::table('books')->find($this->publishedBook($admin,'First','FREE',self::samplePdf(200),0)['id']);
        $genre = \App\Models\Category::create(['slug'=>'romance','name_fa'=>'عاشقانه','name_en'=>'Romance']);
        $other = \App\Models\Category::create(['slug'=>'history','name_fa'=>'تاریخ','name_en'=>'History']);
        $related = [];
        for ($i=0;$i<120;$i++) {
            $id = (string) Str::uuid();
            $receipt = $i===0 ? json_encode([['signature'=>'signed','stage'=>'BUILD_COVER','algorithm'=>'varagh-standard-build-cover-v2','recordedAt'=>now()]]) : null;
            DB::table('books')->insert(array_replace($base,['id'=>$id,'title'=>"Book $i",'studio_process_signatures'=>$receipt]));
            DB::table('book_categories')->insert(['book_id'=>$id,'category_id'=>$i<60 ? $genre->id : $other->id]);
            if ($i<60) $related[] = $id;
            DB::table('book_posters')->insert(['book_id'=>$id,'id'=>(string) Str::uuid(),'language'=>'fa',
                'storage_key'=>$id,'content_type'=>'image/png','size_bytes'=>100,'sha256'=>hash('sha256',$id),
                'created_at'=>now(),'updated_at'=>now()]);
        }
        foreach ([[$related[1],5],[$id,0]] as [$book,$pages]) {
            DB::table('reading_sessions')->insert(['id'=>(string) Str::uuid(),'user_id'=>$reader->userId,
                'book_id'=>$book,'started_at'=>now()->subMinute(),'ended_at'=>now(),'pages_read'=>$pages]);
        }
        $get = function ($url) use ($reader) {
            $data = $this->getJson($url,$this->h($reader))->assertOk()->json();
            return array_column($data['items'] ?? $data,'id');
        };
        $home = '/v1/books?sort=EDITION_DESC&size=10';
        foreach ([$home,'/v1/books/banners?limit=10'] as $url) {
            $first = $get($url);
            $second = $get($url);
            $this->assertSame($related[0],$first[0]);
            $this->assertCount(7,array_intersect($first,$related));
            $this->assertCount(7,array_intersect($second,$related));
            $this->assertNotEqualsCanonicalizing($first,$second);
            if ($url === $home) {
                $next = $get($url.'&page=1');
                $this->assertEmpty(array_intersect($second,$next));
                $this->assertSame($next,$get($url.'&page=1'));
            }
        }
    }
}
