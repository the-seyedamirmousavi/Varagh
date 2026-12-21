<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Models\LibraryEntry;
use App\Services\Developer\DeveloperTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TranslationMaintenanceTest extends TestCase
{
    public function test_worker_claims_and_resumes_one_archived_translation(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin, 'Legacy', 'FREE', self::samplePdf(200), 1)['id'];
        DB::table('books')->where('id', $id)->update(['origin' => 'CATALOG', 'user_publisher_id' => null,
            'edition_number' => 2, 'language' => 'fa', 'gutenberg_id' => 84, 'source_languages' => null]);
        $entry = LibraryEntry::create(['user_id' => $admin->userId, 'book_id' => $id, 'status' => 'WANT_TO_READ']);
        DB::table('book_preparation_requests')->insert([
            'entry_id' => $entry->id, 'language' => 'fa', 'target_edition' => 4,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $worker = ['Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'test', null)['token'],
            'Accept' => 'application/json'];
        $claim = '/v1/publish/studio-tasks/claim';
        $options = ['studioInstance' => (string) Str::uuid(), 'limit' => 1, 'translationMaintenance' => true,
            'languagePreparation' => true, 'textBatch' => true, 'stageSignatures' => true,
            'categoryStage' => true, 'storeDescriptionStage' => true];
        $task = $this->postJson($claim, $options, $worker)->assertOk()->json('tasks.0');
        $this->assertSame('READER_PREPARATION', $task['type']);
        $this->assertSame($id, $task['book']['id']);
        $this->assertTrue($task['processDefinitions']['restoreTranslation']);
        $this->assertContains('TRANSLATE', $task['stages']);
        $this->assertContains('QUALITY_CONTROL', $task['stages']);
        $this->assertSame($task['id'], $this->postJson($claim, $options, $worker)->assertOk()->json('tasks.0.id'));
    }
}
