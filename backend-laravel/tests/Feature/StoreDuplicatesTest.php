<?php
namespace Tests\Feature;

use App\Services\Catalog\StoreDuplicates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreDuplicatesTest extends TestCase
{
    public function test_only_raw_duplicate_is_hidden_before_paging(): void
    {
        $id = $this->adminCreateBook($this->registerAdmin(), 'موبی دیک', 0)['id'];
        $base = (array) DB::table('books')->find($id);
        $base = array_replace($base, ['status'=>'PUBLISHED','author'=>'هرمان ملویل','access'=>'GOLD','edition_number'=>0,
            'has_pdf'=>false,'titles'=>null,'title'=>'موبی‌دیک؛ یا نهنگ','origin'=>'CATALOG','user_publisher_id'=>null]);
        DB::table('books')->where('id',$id)->update(['status'=>'PUBLISHED','author'=>'هرمان ملویل','has_pdf'=>true,'edition_number'=>3]);
        $ids = [];
        foreach ([[],['author'=>'نویسنده دیگر'],['title'=>'موبی دیک جلد دوم'],['price_amount'=>100],['status'=>'DRAFT'],
            ['audio_track_count'=>2],['title'=>'Moby-Dick','titles'=>json_encode(['fa'=>'موبی دیک']),'language'=>'en']] as $i=>$changes) {
            $ids[] = $key = (string) Str::uuid();
            DB::table('books')->insert(array_replace($base,['id'=>$key,'gutenberg_id'=>9000+$i],$changes));
        }
        $this->assertEqualsCanonicalizing([$ids[0],$ids[6]], StoreDuplicates::hidden());
        $this->assertTrue(DB::table('books')->where('id',$ids[0])->exists());
        $this->assertNotContains($ids[0], array_column($this->getJson('/v1/books?size=50')->assertOk()->json('items'), 'id'));
    }
}
