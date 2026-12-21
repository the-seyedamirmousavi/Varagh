<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutomaticTextBatchTest extends TestCase
{
    public function test_batch_claim_resume_partial_failure_and_idempotent_receipts(): void
    {
        config(["studio.batch_size"=>20]); $admin = $this->registerAdmin();
        $headers = ['Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'batch', null)['token']];
        $template = $this->adminCreateBook($admin, 'Template', 0)['id'];
        $base = (array) DB::table('books')->find($template);
        $rows = [];
        for ($i=0; $i<20; $i++) {
            $rows[] = array_replace($base, ['id'=>(string) Str::uuid(), 'title'=>"Batch $i",'author'=>'Burnett, Frances Hodgson, 1849-1924', 'language'=>'en',
                'gutenberg_id'=>1000+$i, 'edition_number'=>0, 'has_pdf'=>false, 'description'=>null, 'titles'=>null]);
        }
        foreach (array_chunk($rows, 10) as $chunk) DB::table('books')->insert($chunk);
        $actor = $this->register();
        DB::table('users')->where('id',$actor->userId)->update(['username'=>'varagh_ai','is_ai'=>true,'ai_skill'=>'book_context']);
        $this->postJson('/v1/publish/studio-catalog-commands', ['action'=>'preview'],$headers)->assertNotFound();
        $url = '/v1/publish/studio-automatic/claim';
        $opts = ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true];
        $task = $this->postJson($url,$opts,$headers)->assertOk()->assertJsonCount(1,'tasks')
            ->assertJsonCount(20,'tasks.0.metadataContext.items')->json('tasks.0');
        $id = $task['commandId'];
        $this->assertSame('TEXT_BATCH',$task['type']);
        $this->postJson($url,array_replace($opts,['studioInstance'=>(string)Str::uuid()]),$headers)->assertOk()->assertJsonCount(0,'tasks');
        $this->postJson($url,$opts,$headers)->assertOk()->assertJsonPath('tasks.0.id',$task['id']);
        $this->postJson($url,$opts+['heldLeases'=>[$task['id']]],$headers)->assertOk()->assertJsonCount(0,'tasks');
        $items = array_fill_keys(array_column($rows,'id'),['TRANSLATE_AUTHOR'=>'فرانسیس هاجسون برنت','TRANSLATE_TITLE'=>'دریا','BOOK_NOTE'=>'این سفر دریایی از همون اول پر از غافلگیریه.',
            'WRITE_STORE_DESCRIPTION'=>'این کتاب دربارهٔ سفر روی دریا است.']);
        $bad = $rows[0]['id'];
        $items[$bad]['TRANSLATE_AUTHOR'] = 'برنت ۱۸۴۹';
        $body = ['commandId'=>$id,'lease'=>$task['id'],'items'=>$items,
            'models'=>array_fill_keys($task['stages'],['provider'=>'codex','model'=>'test','version'=>1,'language'=>'fa'])];
        $post = '/v1/publish/studio-text-results';
        $body['models']['TRANSLATE_TITLE']['version'] = 2;
        $missing = $body;
        unset($missing['models']['BOOK_NOTE']['version']);
        $this->postJson($post,$missing,$headers)->assertUnprocessable();
        $this->postJson($post,array_replace($body,['lease'=>(string) Str::uuid()]),$headers)->assertStatus(409);
        for ($n=0;$n<2;$n++) $this->postJson($post,$body,$headers)->assertOk()->assertJson(['completed'=>19,'failed'=>1]);
        $this->assertDatabaseHas('studio_commands',['id'=>$id,'completed'=>19]);
        $this->assertDatabaseHas('books',['id'=>$bad,'titles'=>null]);
        $good = DB::table('books')->find($rows[1]['id']);
        $this->assertSame('PUBLISHED',$good->status);
        $receipts = json_decode($good->studio_process_signatures,true);
        $this->assertCount(4,$receipts);
        $this->getJson('/v1/books/'.$good->id,['X-Device-Country'=>'IR'])->assertOk()
            ->assertJsonPath('author','فرانسیس هاجسون برنت')->assertJsonPath('description','این کتاب دربارهٔ سفر روی دریا است.');
        $this->getJson('/v1/books/'.$good->id,['X-Device-Country'=>'US'])->assertOk()
            ->assertJsonPath('author','Burnett, Frances Hodgson, 1849-1924');
        foreach ($receipts as $receipt) {
            $this->assertSame('fa',$receipt['language']);
            $this->assertSame($receipt['stage']==='TRANSLATE_TITLE' ? 2 : 1,$receipt['version']);
            $signature = $receipt['signature'];
            unset($receipt['recordedAt'],$receipt['signature']);
            $this->assertSame($signature,hash_hmac('sha256',json_encode($receipt,JSON_THROW_ON_ERROR),config('app.key')));
        }
        $this->assertSame('دریا',json_decode($good->titles,true)['fa']);
        $this->assertFalse((bool)$good->has_cover);
        $this->assertSame(0,(int)$good->rating_count);
        $this->assertDatabaseCount('book_reviews',19);
        $this->assertDatabaseHas('book_reviews',['book_id'=>$good->id,'user_id'=>$actor->userId,'stars'=>0]);
        $this->assertDatabaseHas('books',['id'=>$bad,'status'=>'DRAFT']);
        $this->postJson($url,$opts,$headers)->assertOk()->assertJsonPath('tasks.0.type','AUTO_ART');
        // Existing content alone cannot publish a draft. Only the missing proof should be requested.
        $draft = DB::table('books')->find($rows[3]['id']);
        $ready = $rows[4]['id'];
        DB::table('studio_book_work')->whereIn('book_id',[$draft->id,$ready])->update(['lease_until'=>null]);
        DB::table('books')->whereIn('id',[$draft->id,$ready])->update(['status'=>'DRAFT','listed_on_demand'=>false]);
        $proofs = json_decode($draft->studio_process_signatures,true);
        foreach ($proofs as $key=>$proof) {
            if ($proof['stage']==='TRANSLATE_TITLE') $proofs[$key]['version']++;
        }
        DB::table('books')->where('id',$draft->id)->update(['studio_process_signatures'=>json_encode($proofs)]);
        $retry = DB::transaction(fn () => \App\Http\Controllers\AutomaticTextBatchController::automatic(
            DB::table('developer_tokens')->value('id'), (string)Str::uuid(), 20));
        $this->assertSame(['TRANSLATE_TITLE'],$retry['stages']);
        $this->assertSame('دریا',$retry['metadataContext']['items'][0]['existing']['TRANSLATE_TITLE']);
        $this->assertDatabaseHas('books',['id'=>$draft->id,'status'=>'DRAFT']);
        $this->assertDatabaseHas('books',['id'=>$ready,'status'=>'PUBLISHED','listed_on_demand'=>true]);
    }
}

