<?php
namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudioMixTest extends TestCase
{
    public function test_new_claims_alternate_art_and_text_and_respect_held_slots(): void
    {
        $admin = $this->registerAdmin();
        $headers = ['Authorization'=>'Bearer '.app(DeveloperTokenService::class)->create($admin->userId,'mix',null)['token']];
        $actor = $this->register();
        DB::table('users')->where('id',$actor->userId)->update(['username'=>'varagh_ai','is_ai'=>true,'ai_skill'=>'book_context']);
        $id = $this->adminCreateBook($admin,'Seed',0)['id'];
        $base = (array) DB::table('books')->find($id);
        for ($i=0; $i<20; $i++) {
            $art = $i>=16;
            DB::table('books')->insert(array_replace($base,['id'=>(string)Str::uuid(),'title'=>"Book $i",
                'gutenberg_id'=>9000+$i,'author'=>'Austen, Jane','language'=>'en','titles'=>null,
                'status'=>$art?'PUBLISHED':'DRAFT','edition_number'=>$art?1:0,'has_pdf'=>$art]));
        }
        $url='/v1/publish/studio-tasks/claim';
        $opts=['stageSignatures'=>true,'limit'=>4,'studioInstance'=>(string)Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true];
        $tasks=$this->postJson($url,$opts,$headers)->assertOk()->json('tasks');
        $this->assertSame(['AUTO_ART','TEXT_BATCH','AUTO_ART','TEXT_BATCH'],array_column($tasks,'type'));
        $opts['heldLeases']=array_column($tasks,'id');
        $this->postJson($url,$opts,$headers)->assertOk()->assertJsonCount(0,'tasks');
        $opts['heldLeases'] = [$tasks[0]['id'], $tasks[2]['id']];
        DB::table('studio_book_work')->where('auto_kind','text')->update(['lease_until'=>now()->subMinute()]);
        $next=$this->postJson($url,$opts,$headers)->assertOk()->json('tasks');
        $this->assertSame(['AUTO_ART','TEXT_BATCH'],array_column($next,'type'));
    }
}
