<?php
namespace Tests\Feature;
use App\Services\Developer\DeveloperTokenService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
require_once __DIR__.'/app/Http/Controllers/StudioStageResultController.php';
require_once __DIR__.'/app/Http/Controllers/StudioSingleListing.php';
class SingleListingTest extends TestCase {
 public function test_one(): void {
    $admin=$this->registerAdmin();
    $h=['Authorization'=>'Bearer '.app(DeveloperTokenService::class)->create($admin->userId,'pilot',null)['token']];
    $template=$this->adminCreateBook($admin,'Template',0)['id'];
    $id='fab47636-189b-498c-bdce-55d0bb87f67c';
    DB::table('books')->insert(array_replace((array)DB::table('books')->find($template),['id'=>$id,'title'=>'The Secret Garden','language'=>'en','gutenberg_id'=>113,'edition_number'=>0,'access'=>'GOLD','has_pdf'=>false,'has_cover'=>false,'titles'=>null,'description'=>null]));
    DB::table('users')->where('id',$this->register()->userId)->update(['username'=>'varagh_ai','is_ai'=>true,'ai_skill'=>'book_context']);
    $url="/v1/publish/books/$id/studio-stage-results?listing=single";
    $p=['textBatch'=>true,'limit'=>1];
    $this->postJson(str_replace($id,$template,$url),$p,$h)->assertForbidden();
    $t=$this->postJson($url,$p,$h)->assertOk()->json('tasks.0');
    $b=['commandId'=>$id,'lease'=>$t['id'],'models'=>array_fill_keys($t['stages'],['provider'=>'codex','model'=>'test','version'=>1,'language'=>'fa']),
        'items'=>[$id=>['TRANSLATE_TITLE'=>'باغ مخفی','WRITE_STORE_DESCRIPTION'=>'مری به دنبال راز یک باغ قدیمی است.','BOOK_NOTE'=>'مری دنبال کلید یه باغ قفل‌شده می‌گرده.']]];
    $this->postJson($url,$b,$h)->assertOk()->assertJsonPath('completed',1);
    $this->postJson($url,$b,$h)->assertConflict();
    $this->assertDatabaseHas('books',['id'=>$id,'status'=>'PUBLISHED']);
    $this->assertDatabaseHas('books',['id'=>$template,'status'=>'DRAFT']);
    $this->assertDatabaseCount('studio_commands',0);
    $this->assertDatabaseCount('studio_book_work',0);
 }
}
