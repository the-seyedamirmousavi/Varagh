<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TranslationMaintenanceTest extends TestCase
{
    public function test_worker_claims_and_resumes_one_archived_translation(): void
    {
        require_once base_path('dist/automatic-live/app/Http/Controllers/AutomaticTaskController.php');
        $admin=$this->registerAdmin();
        $id=$this->publishedBook($admin,'Legacy','FREE',self::samplePdf(200),1)['id'];
        DB::table('books')->where('id',$id)->update(['origin'=>'CATALOG','user_publisher_id'=>null,
            'edition_number'=>2,'language'=>'fa','gutenberg_id'=>84,'source_languages'=>null]);
        $token=app(\App\Services\Developer\DeveloperTokenService::class)->create($admin->userId,'test',null);
        $request=Request::create('/','POST',['studioInstance'=>(string)Str::uuid(),'limit'=>1,'translationMaintenance'=>true,
            'languagePreparation'=>true,'textBatch'=>true,'stageSignatures'=>true,'categoryStage'=>true,'storeDescriptionStage'=>true]);
        $request->attributes->set('developer_token_id',(string)DB::table('developer_tokens')->value('id'));
        $controller=new \App\Http\Controllers\AutomaticTaskController();
        $task=$controller($request)->getData(true)['tasks'][0];
        $this->assertSame($id,$task['book']['id']);
        $this->assertTrue($task['processDefinitions']['restoreTranslation']);
        $this->assertContains('TRANSLATE',$task['stages']);
        $this->assertContains('QUALITY_CONTROL',$task['stages']);
        $this->assertSame($task['id'],$controller($request)->getData(true)['tasks'][0]['id']);
    }
}
