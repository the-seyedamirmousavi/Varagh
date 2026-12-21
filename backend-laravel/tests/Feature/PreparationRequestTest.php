<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use App\Services\Commerce\PremiumService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PreparationRequestTest extends TestCase
{
    public function test_automatic_dashboard_has_no_manual_dispatch(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email'=>$admin->email, 'password'=>'admin password 123']);
        $this->get('/admin/studio-tasks')->assertOk()->assertSee('کارهای واگذارشده')->assertDontSee('ثبت فرمان');
        $this->post('/admin/studio-commands')->assertNotFound();
    }

    public function test_artwork_versions_preserve_languages_and_unknown_legacy_receipts(): void
    {
        $id = $this->publishedBook($this->registerAdmin(), 'Artwork', 'FREE', self::samplePdf(200), 1)['id'];
        $original = [];
        foreach ([
            ['BUILD_COVER','fa','varagh-standard-build-cover-v1'],
            ['BUILD_POSTER','en','varagh-standard-build-poster-v2'],
            ['BUILD_COVER','en','varagh-java-v2'],
            ['BUILD_POSTER',null,'varagh-standard-build-poster-v1'],
        ] as [$stage,$language,$algorithm]) {
            $row = ['bookId'=>$id,'stage'=>$stage,'language'=>$language,'algorithm'=>$algorithm];
            $hash = hash_hmac('sha256',json_encode($row),config('app.key'));
            $original[$hash] = $row + ['signature'=>$hash,'recordedAt'=>'2026-10-01'];
        }
        DB::table('books')->where('id',$id)->update(['studio_process_signatures'=>json_encode($original)]);
        $migration = require database_path('migrations/2026_12_13_000200_version_studio_artwork_receipts.php');
        $read = fn () => json_decode(DB::table('books')->where('id',$id)->value('studio_process_signatures'),true);
        $migration->up();
        $once = $read();
        $migration->up();
        $this->assertSame($once,$read());
        $this->assertCount(4,$once);
        $this->assertSame([1,2],array_column($once,'version'));
        foreach ($once as $key=>$row) {
            $old = $original[$row['legacyArtworkSignature'] ?? $key];
            $this->assertSame($old['language'],$row['language']);
            $this->assertSame($old['recordedAt'],$row['recordedAt']);
            unset($row['signature'],$row['recordedAt']);
            $this->assertSame($key,hash_hmac('sha256',json_encode($row),config('app.key')));
        }
        $migration->down();
        $this->assertEquals($original,$read());
    }

    private function signAll(array $task, array $worker): void
    {
        $id = $task['book']['id'];
        $lease = ['lease'=>$task['id'],'edition'=>$task['targetEdition']];
        $this->postJson("/v1/publish/books/$id/studio-work", $lease + ['operation'=>'complete'], $worker)->assertConflict();
        foreach ($task['stages'] as $stage) {
            $data = $lease + ['language'=>$task['targetLanguage'],'stage'=>$stage,'version'=>1,'algorithm'=>\App\Http\Controllers\Panel\StudioCommandController::standardAlgorithm($stage,1),
                'files'=>['fixture'=>hash('sha256',$stage)]];
            if ($stage === 'QUALITY_CONTROL' || $stage === 'BUILD_FINAL_BOOK') {
                $data['version'] = $stage === 'QUALITY_CONTROL' ? 3 : 11;
                $data['algorithm'] = \App\Http\Controllers\Panel\StudioCommandController::standardAlgorithm($stage, $data['version']);
                $data['files']['reviewed.txt'] = hash('sha256', 'reviewed translation');
                if ($stage === 'BUILD_FINAL_BOOK') {
                    $data['files']['book.pdf'] = hash('sha256', 'final book');
                    $data['files']['contents.json'] = hash('sha256', 'contents');
                }
            }
            if ($stage === 'WRITE_STORE_DESCRIPTION') $data['metadata']['descriptions'][$task['targetLanguage']] = 'معرفی کتاب';
            if ($stage === 'SET_CATEGORIES') {
                $category = \App\Models\Category::create(['slug'=>'test-reader','name_fa'=>'خواندن','name_en'=>'Reading']);
                $data['metadata']['categories'] = [$category->slug];
            }
            $this->postJson("/v1/publish/books/$id/studio-stage-results",$data,$worker)->assertOk()->assertJsonStructure(['signature']);
        }
    }

    public function test_edition_zero_is_gold_until_fifteen_days_after_its_translation_is_ready(): void
    {
        $this->freezeSecond();
        $admin = $this->registerAdmin();
        $gold = $this->register();
        $regular = $this->register();
        $id = $this->publishedBook($admin, 'Raw book', 'FREE', self::samplePdf(200), 0)['id'];
        DB::table('books')->where('id', $id)->update([
            'edition_number' => 0, 'language' => 'en', 'source_languages' => '["en"]', 'gutenberg_id' => 100,
        ]);
        app(PremiumService::class)->grant($admin->userId, null, $gold->userId, 30, null);
        $this->giveBook($regular, $id);
        $goldHeaders = ['Authorization' => $gold->bearer()];
        $regularHeaders = ['Authorization' => $regular->bearer()];
        $this->getJson("/v1/books/$id", $regularHeaders)->assertOk()
            ->assertJsonPath('access', 'GOLD')->assertJsonMissingPath('pdfSha256');
        $this->getJson("/v1/books/$id/content", $regularHeaders)->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
        $this->get("/v1/books/$id/content", $goldHeaders)->assertOk();
        $this->putJson("/v1/books/$id/preparations/fa", [], $regularHeaders)->assertForbidden();
        $this->putJson("/v1/books/$id/preparations/fa", [], $goldHeaders)->assertOk()->assertJsonPath('status', 'REQUESTED');
        $this->assertDatabaseHas('book_preparation_requests', ['language' => 'fa', 'from_edition_zero' => true]);
        $worker = [
            'Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'raw book worker', null)['token'],
            'Accept' => 'application/json',
        ];
        $this->publishedBook($admin, 'Awaiting images', 'FREE', self::samplePdf(200), 1);
        $this->postJson("/v1/publish/books/$id/studio-work", [
            'operation'=>'claim', 'lease'=>(string)\Illuminate\Support\Str::uuid(), 'edition'=>1,
        ], $worker)->assertUnprocessable();
        $task = $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $worker)
            ->assertOk()->json('tasks.0');
        $this->assertSame('READER_PREPARATION', $task['type']);
        $this->assertSame($id, $task['book']['id']);
        $this->assertContains('TRANSLATE', $task['stages']);
        $this->post("/v1/publish/books/$id/editions", [
            'language' => 'fa', 'title' => 'ترجمهٔ کتاب خام', 'file' => self::file('fa.pdf', self::samplePdf(250)),
        ], $worker)->assertOk();
        $this->getJson("/v1/books/$id/content?language=fa", $regularHeaders)->assertForbidden();
        $this->signAll($task, $worker);
        $this->postJson("/v1/publish/books/$id/studio-work", [
            'operation' => 'complete', 'lease' => $task['id'], 'edition' => $task['targetEdition'],
        ], $worker)->assertOk()->assertJsonPath('status', 'complete');
        $this->assertDatabaseHas('book_preparation_releases', ['book_id' => $id, 'language' => 'fa']);
        $this->getJson("/v1/books/$id")->assertOk()->assertJsonPath('access', 'GOLD')
            ->assertJsonPath('editions.0.goldOnlyUntil', now()->addDays(15)->getTimestampMs());
        $this->getJson("/v1/books/$id/content", $regularHeaders)->assertForbidden();
        $this->getJson("/v1/books/$id/content?language=fa", $regularHeaders)->assertForbidden();
        $this->get("/v1/books/$id/content?language=fa", $goldHeaders)->assertOk();
        $this->travel(15 * 86400 - 1)->seconds();
        $this->getJson("/v1/books/$id/content", $regularHeaders)->assertForbidden();
        $this->travel(1)->second();
        $this->getJson("/v1/books/$id")->assertOk()->assertJsonPath('access', 'FREE');
        $this->get("/v1/books/$id/content?language=fa")->assertOk();
        $this->get("/v1/books/$id/content")->assertOk();
    }

    public function test_multilingual_plan_and_stage_signatures_keep_curated_metadata(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        app(PremiumService::class)->grant($admin->userId, null, $reader->userId, 30, null);
        $book = $this->publishedBook($admin, 'Curated title', 'FREE', self::samplePdf(200), 0);
        $id = $book['id'];
        DB::table('books')->where('id', $id)->update([
            'gutenberg_id' => 100, 'language' => 'en', 'source_languages' => '["en"]', 'edition_number' => 0,
            'titles' => '{"en":"Curated title"}', 'description' => 'Curated English description.',
        ]);
        $category = (string) \Illuminate\Support\Str::uuid();
        DB::table('categories')->insert(['id' => $category, 'slug' => 'fiction-fixture',
            'name_fa' => 'داستان', 'name_en' => 'Fiction', 'sort_order' => 10]);
        $this->putJson("/v1/books/$id/preparations/fa", [], ['Authorization' => $reader->bearer()])
            ->assertOk()->assertJsonPath('status', 'REQUESTED');
        $worker = ['Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'test worker', null)['token']];
        $task = $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $worker)->assertOk()->json('tasks.0');
        $this->assertSame(['fa', 'en'], $task['publishLanguages']);
        $this->assertContains('ENRICH_METADATA', $task['stages']);
        $this->assertContains('TRANSLATE', $task['stages']);
        $this->assertSame('Curated English description.', $task['metadataContext']['descriptions']['en']);

        $route = "/v1/publish/books/$id/studio-stage-results";
        $payload = ['lease' => $task['id'], 'edition' => $task['targetEdition'], 'stage' => 'ENRICH_METADATA',
            'language' => 'fa', 'version' => 1, 'algorithm' => 'varagh-standard-enrich-metadata-v1', 'model' => 'gpt-6-luna',
            'files' => ['book-metadata.json' => str_repeat('a', 64)], 'metadata' => [
                'titles' => ['fa' => 'عنوان فارسی', 'en' => 'Do not replace title'],
                'descriptions' => ['fa' => 'معرفی فارسی.', 'en' => 'Do not replace description'],
                'categories' => ['fiction-fixture'],
            ]];
        foreach (['version'=>0,'language'=>'en','algorithm'=>'varagh-standard-enrich-metadata-v2'] as $field=>$bad) {
            $this->postJson($route, array_replace($payload,[$field=>$bad]), $worker)->assertUnprocessable();
        }
        $signature = $this->postJson($route, $payload, $worker)->assertOk()->assertJsonPath('version',1)->json('signature');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature);
        $this->postJson($route, $payload, $worker)->assertOk()->assertJsonPath('signature', $signature);
        $this->getJson($route, $worker)->assertOk()->assertJsonCount(1, 'signatures');
        $this->postJson($route, array_replace($payload, ['lease' => (string) \Illuminate\Support\Str::uuid()]), $worker)
            ->assertStatus(409);

        $saved = \App\Models\Book::findOrFail($id);
        $this->assertSame('Curated title', $saved->titles['en']);
        $this->assertSame('عنوان فارسی', $saved->titles['fa']);
        $this->assertSame('Curated English description.', $saved->localized_descriptions['en']);
        $this->assertSame('معرفی فارسی.', $saved->localized_descriptions['fa']);
        $this->assertSame(['fiction-fixture'], $saved->categories()->pluck('slug')->all());
        $this->assertSame(0, $saved->edition_number);
    }

    public function test_requests_share_a_lease_and_the_source_language_skips_translation(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $book = $this->publishedBook($admin, 'On demand', 'FREE', self::samplePdf(200), 0);
        $id = $book['id'];
        DB::table('books')->where('id', $id)->update(['language' => 'de', 'source_languages' => '["en"]', 'gutenberg_id' => 100]);
        $route = "/v1/books/$id/preparations/en";
        $headers = ['Authorization' => $reader->bearer()];
        $this->putJson($route)->assertUnauthorized();
        $this->putJson($route, [], $headers)->assertForbidden()->assertJsonPath('code', 'TRANSLATION_GOLD_REQUIRED');
        app(PremiumService::class)->grant($admin->userId, null, $reader->userId, 30, null);
        app(PremiumService::class)->grant($admin->userId, null, $admin->userId, 30, null);
        $this->putJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'REQUESTED');
        $this->putJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'REQUESTED');
        $this->assertDatabaseCount('book_preparation_requests', 1);
        $this->putJson($route, [], ['Authorization' => $admin->bearer()])->assertOk();
        $this->getJson('/v1/books/preparations')->assertOk()->assertExactJson(['items' => [
            ['bookId' => $id, 'language' => 'en', 'status' => 'REQUESTED'],
        ]]);
        $this->putJson("/v1/books/$id/preparations/fa", [], ['Authorization' => $admin->bearer()])
            ->assertConflict()->assertJsonPath('code', 'BOOK_PREPARATION_ACTIVE');
        $worker = ['Authorization' => 'Bearer '.app(DeveloperTokenService::class)->create($admin->userId, 'test worker', null)['token']];
        $claim = '/v1/publish/studio-tasks/claim';
        $task = $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $worker)->assertOk()->json('tasks.0');
        $this->assertSame('en', $task['targetLanguage']);
        $this->assertNotContains('TRANSLATE', $task['stages']);
        $workRoute = "/v1/publish/books/$id/studio-work";
        $work = ['lease' => $task['id'], 'edition' => $task['targetEdition']];
        $this->postJson($workRoute, $work + ['operation' => 'renew', 'stage' => 'BUILD_COVER'], $worker)->assertOk();
        $this->getJson("/v1/books/preparations?bookId=$id")->assertOk()->assertJsonPath('items.0.status', 'BUILD_COVER');
        $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $worker)->assertOk()->assertJsonCount(0, 'tasks');
        $other = $this->publishedBook($admin, 'Another book', 'FREE', self::samplePdf(200), 0)['id'];
        DB::table('books')->where('id', $other)->update(['language' => 'en', 'gutenberg_id' => 101]);
        $otherRoute = "/v1/books/$other/preparations/fa";
        $this->putJson($otherRoute, [], $headers)->assertStatus(429);
        $pdf = self::samplePdf(250);
        $this->post("/v1/publish/books/$id/editions", [
            'file' => self::file('new.pdf', $pdf), 'language' => 'en', 'title' => 'Prepared version',
        ], $worker + ['Accept' => 'application/json'])->assertOk();
        $translation = "/v1/books/$id/content?language=en";
        $this->getJson($translation, $headers)->assertConflict();
        $this->signAll($task, $worker);
        $this->postJson($workRoute, $work + ['operation' => 'complete'], $worker)->assertOk()->assertJsonPath('status', 'complete');
        $this->getJson("/v1/books/preparations?bookId=$id")->assertOk()->assertJsonCount(0, 'items');
        $this->getJson($translation)->assertForbidden()->assertJsonPath('code', 'TRANSLATION_EARLY_ACCESS');
        $this->get($translation, $headers)->assertOk();
        $this->get("/v1/books/$id/content")->assertOk();
        $this->getJson("/v1/books/$id")->assertOk()->assertJsonMissingPath('editions.1.sha256')
            ->assertJsonPath('editions.1.goldOnlyUntil', now()->addDays(15)->startOfSecond()->getTimestampMs());
        $this->putJson($otherRoute, [], $headers)->assertStatus(429);
        $this->travel(24)->hours();
        $this->putJson($otherRoute, [], $headers)->assertOk()->assertJsonPath('status', 'REQUESTED');
        $this->assertDatabaseCount('book_preparation_requests', 2);
        // The access window survives the deletion of the requester's library entry.
        DB::table('library_entries')->where('book_id', $id)->delete();
        $this->getJson($translation)->assertForbidden();
        $this->travel(14)->days();
        $this->get($translation)->assertOk();
    }
}
