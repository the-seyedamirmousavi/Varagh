<?php

namespace Tests\Feature;

use App\Services\Catalog\StudioPriority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudioPriorityTest extends TestCase
{
    public function test_both_sizes_skip_unavailable_books_and_include_fallbacks(): void
    {
        $admin = $this->registerAdmin();
        $base = (array) DB::table('books')->find($this->adminCreateBook($admin,'Seed',0)['id']);
        $ids = [];
        foreach ([2,3,4,5,6,7,8,11,84,1342] as $n) {
            $ids[$n] = (string) Str::uuid();
            DB::table('books')->insert(array_replace($base, ['id'=>$ids[$n], 'gutenberg_id'=>$n,
                'featured'=>$n===8, 'sort_order'=>$n===7 ? 1 : null]));
        }
        $category = (string) Str::uuid();
        DB::table('categories')->insert(['id'=>$category,'slug'=>'pg-best-books-ever-listings-test',
            'name_en'=>'Best','name_fa'=>'برترین‌ها']);
        DB::table('book_categories')->insert(['book_id'=>$ids[4],'category_id'=>$category]);
        $other = $this->register();
        foreach ([6,6,6,5,5,3] as $i=>$n) {
            DB::table('reading_sessions')->insert(['id'=>(string)Str::uuid(), 'book_id'=>$ids[$n],
                'user_id'=>$i===4 ? $other->userId : $admin->userId, 'started_at'=>now()->subHours($i+1),
                'ended_at'=>now(), 'pages_read'=>$n===3 ? 0 : 1]);
        }
        $q = DB::table('books')->whereIn('id',$ids)->orderBy('gutenberg_id');
        $this->assertSame([8,7,5,6,1342,11,84,4,2,3],StudioPriority::take($q,20)->pluck('gutenberg_id')->all());
        $this->assertSame([7],StudioPriority::take((clone $q)->where('id','!=',$ids[8]),1)->pluck('gutenberg_id')->all());
        $this->assertSame([11,84],StudioPriority::take((clone $q)->whereIn('gutenberg_id',[2,84,11]),2)->pluck('gutenberg_id')->all());
        $this->assertEmpty(StudioPriority::take((clone $q)->whereRaw('1=0'),1));
    }
}
