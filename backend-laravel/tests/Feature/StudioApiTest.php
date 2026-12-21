<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use App\Services\Developer\StudioTokenService;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** VaraghStudio publishing with a studio token from the admin panel: only /v1/studio, and the panel's rules. */
class StudioApiTest extends TestCase
{
    private function studioToken(Session $admin, string $name = 'studio'): string
    {
        return app(StudioTokenService::class)->create($admin->userId, $name, null)['token'];
    }

    private static function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function test_translation_reservation_and_signed_offline_upload_are_idempotent(): void
    {
        $headers = self::bearer($this->studioToken($this->registerAdmin()));
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $pub = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        $url = '/v1/studio/translation-reservations';
        $claim = ['gutenbergId' => 42, 'queueId' => (string) \Illuminate\Support\Str::uuid(), 'title' => 'Book', 'publicKey' => $pub];
        $this->postJson($url, $claim, $headers)->assertOk();
        $this->postJson($url, $claim, $headers)->assertOk();
        $this->postJson($url, array_merge($claim, ['queueId' => (string) \Illuminate\Support\Str::uuid()]), $headers)->assertConflict();
        $book = ['translationSourceId' => 42, 'translationModel' => 'model', 'translationSystem' => ['os' => 'Windows'], 'editions' => ['fa' => ['title' => 'test']]];
        openssl_sign(json_encode($book), $signature, $key, OPENSSL_ALGO_SHA256);
        $signed = $headers + ['X-Studio-Signature' => base64_encode($signature)];
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->postJson($url.'/42/output', $book, $signed)->assertOk();
        $this->postJson($url.'/42/output', $book, $signed)->assertOk();
        $this->postJson($url.'/42/output', array_merge($book, ['translationModel' => 'other']), $signed)->assertForbidden();
        $this->assertDatabaseHas('translation_reservations', ['gutenberg_id' => 42, 'model' => 'model', 'sha256' => hash('sha256', json_encode($book))]);
    }

    public function test_a_single_panel_token_is_shown_once_and_access_changes_without_reissuing_it(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.developer.tokens.create'), [
            'name' => 'استودیوی لپ‌تاپ', 'days' => 30, 'studio_ui' => 'normal',
        ])->assertRedirect(route('panel.developer'));
        $page = $this->get(route('panel.developer'))->assertOk()
            ->assertSee('سطح دسترسی در ورق استدیو')->assertDontSee('ساخت توکن استودیو')->getContent();
        $this->assertSame(1, preg_match('/vrg_[A-Za-z0-9]{40}/', $page, $m));
        $plain = $m[0];
        $row = DB::table('developer_tokens')->where('name', 'استودیوی لپ‌تاپ')->first();
        $this->assertSame(hash('sha256', $plain), $row->token_hash);
        $this->assertNotNull($row->expires_at);
        $this->assertSame(0, DB::table('studio_tokens')->count());
        $again = $this->get(route('panel.developer'))->assertOk()->assertSee('استودیوی لپ‌تاپ')->getContent();
        $this->assertStringNotContainsString($plain, $again);
        $headers = self::bearer($plain);
        $this->getJson('/v1/publish/studio-profile', $headers)->assertOk()->assertJsonPath('uiAccess', 'normal');
        $this->post(route('panel.studio.computers.access', $row->id), ['studio_ui' => 'full'])->assertRedirect();
        $this->getJson('/v1/publish/studio-profile', $headers)->assertOk()->assertJsonPath('uiAccess', 'full');
    }


    public function test_without_a_studio_token_everything_is_401(): void
    {
        $this->postJson('/v1/studio/books', ['title' => 'x'])->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->postJson('/v1/studio/books', ['title' => 'x'], self::bearer('vst_wrong'))->assertUnauthorized();

        $admin = $this->registerAdmin();
        // neither a developer token nor an administrator's sign-in token opens the studio
        $dev = app(DeveloperTokenService::class)->create($admin->userId, 'dev', null)['token'];
        $this->postJson('/v1/studio/books', ['title' => 'x'], self::bearer($dev))->assertUnauthorized();
        $this->postJson('/v1/studio/books', ['title' => 'x'], $this->h($admin))->assertUnauthorized();

        // and a studio token opens nothing but the studio
        $studio = $this->studioToken($admin);
        $this->postJson('/v1/publish/books', ['title' => 'x'], self::bearer($studio))->assertUnauthorized();
        $this->getJson('/v1/admin/books', self::bearer($studio))->assertUnauthorized();
        $this->postJson('/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], self::bearer($studio))->assertUnauthorized();
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_a_studio_token_makes_a_draft_sets_access_and_publishes_it_with_a_pdf(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin, 'studio laptop'));

        $created = $this->postJson('/v1/studio/books', [
            'title' => 'قمارباز', 'author' => 'فیودور داستایفسکی', 'translator' => 'مترجم', 'lang' => 'fa', 'source' => 'archive.org',
            'description' => 'رمان', 'access' => 'FREE', 'pageCount' => 210, 'tags' => ['کلاسیک'],
        ], $h)->assertCreated()->assertJsonPath('status', 'DRAFT')->assertJsonPath('hasPdf', false)->json();
        $id = $created['id'];
        $this->assertSame(['translator', 'source'], $created['notStored']);

        $this->postJson("/v1/studio/books/{$id}/access", ['access' => 'GOLD'], $h)->assertOk()->assertJsonPath('access', 'GOLD');
        $this->postJson("/v1/studio/books/{$id}/access", ['access' => 'SILVER'], $h)->assertStatus(422);

        $this->post("/v1/studio/books/{$id}/pdf", ['file' => self::file('fa.pdf', self::samplePdf(3000))], $h)->assertOk()->assertJsonPath('hasPdf', true);
        $this->post("/v1/studio/books/{$id}/editions", ['language' => 'en', 'title' => 'The Gambler', 'file' => self::file('en.pdf', self::samplePdf(2000))], $h)->assertOk();
        $this->post("/v1/studio/books/{$id}/cover", ['file' => self::file('c.png', self::samplePng())], $h)->assertOk()->assertJsonPath('hasCover', true);
        $this->postJson("/v1/studio/books/{$id}/publish", [], $h)->assertOk()->assertJsonPath('status', 'PUBLISHED');

        $state = $this->getJson("/v1/studio/books/{$id}", $h)->assertOk()->json();
        $this->assertSame(['قمارباز', 'فیودور داستایفسکی', 'GOLD', 'PUBLISHED', 210, true], [$state['title'], $state['author'], $state['access'], $state['status'], $state['pageCount'], $state['hasPdf']]);
        $this->assertSame(['en'], array_column($state['editions'], 'language'));
        $this->assertStringContainsString("/v1/books/{$id}/cover", (string) $state['coverUrl']);
        // the reader's store sees it like any book published from the panel
        $this->getJson("/v1/books/{$id}")->assertOk()->assertJsonPath('title', 'قمارباز');

        // recorded under the token's owner, with the token's name
        $this->assertSame($admin->userId, DB::table('audit_log')->where('action', 'BOOK_PUBLISHED')->value('actor_id'));
        $this->assertSame(1, DB::table('audit_log')->where('action', 'STUDIO_BOOK_PUBLISHED')->where('details', 'like', 'token=studio laptop%')->count());
    }

    public function test_publishing_a_book_without_a_pdf_is_refused(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin));
        $id = $this->postJson('/v1/studio/books', ['title' => 'بی‌فایل'], $h)->assertCreated()->json('id');

        $this->postJson("/v1/studio/books/{$id}/publish", [], $h)->assertStatus(409)->assertJsonPath('code', 'BOOK_HAS_NO_CONTENT');
        $this->getJson("/v1/studio/books/{$id}", $h)->assertOk()->assertJsonPath('status', 'DRAFT');
    }

    public function test_validation_and_unknown_books(): void
    {
        $admin = $this->registerAdmin();
        $h = self::bearer($this->studioToken($admin));
        $this->postJson('/v1/studio/books', ['author' => 'no title'], $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->postJson('/v1/studio/books', ['title' => 'x', 'category' => 'no-such-category'], $h)->assertStatus(422);
        $this->postJson('/v1/studio/books', ['title' => 'x', 'access' => 'PAID'], $h)->assertStatus(422);
        $this->getJson('/v1/studio/books/not-a-book', $h)->assertNotFound();
        $this->post('/v1/studio/books/00000000-0000-0000-0000-000000000000/pdf', ['file' => self::file('a.pdf', self::samplePdf(100))], $h)->assertNotFound();
        $this->postJson('/v1/studio/books/00000000-0000-0000-0000-000000000000/publish', [], $h)->assertNotFound();
        $this->assertSame(0, DB::table('books')->count());
    }

    public function test_a_revoked_token_gets_401(): void
    {
        $admin = $this->registerAdmin();
        $plain = $this->studioToken($admin);
        $this->postJson('/v1/studio/books', ['title' => 'پیش از ابطال'], self::bearer($plain))->assertCreated();

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $tokenId = DB::table('studio_tokens')->value('id');
        $this->post(route('panel.developer.studio.revoke', $tokenId))->assertRedirect();
        $this->assertNotNull(DB::table('studio_tokens')->where('id', $tokenId)->value('revoked_at'));

        $this->postJson('/v1/studio/books', ['title' => 'پس از ابطال'], self::bearer($plain))->assertUnauthorized();
    }

    public function test_gutenberg_backfill_merges_only_an_unreferenced_edition_zero_draft(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'merge test', null)['token']);
        $manual = $this->adminCreateBook($admin, 'Les Miserables', 0)['id'];
        $imported = $this->adminCreateBook($admin, 'Les Miserables', 0)['id'];
        DB::table('books')->whereIn('id', [$manual, $imported])->update([
            'author' => 'Victor Hugo', 'normalized_key' => 'les miserables',
        ]);
        DB::table('books')->where('id', $manual)->update(['status' => 'PUBLISHED', 'has_pdf' => true, 'edition_number' => 2]);
        DB::table('books')->where('id', $imported)->update(['status' => 'DRAFT', 'edition_number' => 0, 'gutenberg_id' => 135]);
        \Illuminate\Support\Facades\Storage::fake('local');

        DB::table('studio_book_work')->insert(['book_id' => $imported]);
        $route = "/v1/publish/studio-gutenberg-backfill/$manual";
        $this->postJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'duplicate_requires_review');
        $this->assertDatabaseHas('books', ['id' => $imported, 'gutenberg_id' => 135]);

        DB::table('studio_book_work')->where('book_id', $imported)->delete();
        $this->postJson($route, [], $headers)->assertOk()->assertJsonPath('status', 'merged');
        $this->assertDatabaseMissing('books', ['id' => $imported]);
        $this->assertDatabaseHas('books', ['id' => $manual, 'gutenberg_id' => 135, 'edition_number' => 2, 'has_pdf' => true]);
    }

    public function test_studio_recovers_unfinished_leases_and_fills_only_the_open_slot(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'recover studio', null)['token']);
        foreach (['One', 'Two', 'Three'] as $name) {
            $id = $this->adminCreateBook($admin, $name, 0)['id'];
            DB::table('books')->where('id', $id)->update(['status' => 'PUBLISHED', 'edition_number' => 2, 'has_pdf' => true]);
        }
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.studio.commands.save'), [
            'source' => 2, 'target' => 2,
            'stages' => \App\Http\Controllers\Panel\StudioCommandController::LEGACY_ARTWORK_METADATA,
        ])->assertRedirect(route('panel.studio.commands'));
        $url = '/v1/publish/studio-tasks/claim';
        $request = ['limit' => 2, 'stageSignatures' => true, 'resumeLeases' => true];
        $initial = $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(2, 'tasks')->json('tasks');
        $ids = array_column($initial, 'id');
        $recovered = $this->postJson($url, $request, $headers)->assertOk()->json('tasks');
        $this->assertEqualsCanonicalizing($ids, array_column($recovered, 'id'));
        $this->postJson($url, $request + ['heldLeases' => $ids], $headers)->assertOk()->assertJsonCount(0, 'tasks');

        $workUrl = "/v1/publish/books/{$initial[0]['book']['id']}/studio-work";
        $work = ['lease' => $ids[0], 'edition' => 2];
        foreach (['started', 'finished'] as $event) {
            $this->postJson($workUrl, $work + [
                'operation' => 'renew', 'stage' => 'ENRICH_METADATA', 'event' => $event,
            ], $headers)->assertOk()->assertJsonPath('status', 'acquired');
            $this->assertDatabaseHas('audit_log', [
                'entity_id' => $initial[0]['book']['id'], 'action' => 'STUDIO_STAGE_'.strtoupper($event),
            ]);
        }

        $this->postJson("/v1/publish/books/{$initial[0]['book']['id']}/studio-work", [
            'lease' => $ids[0], 'edition' => 2, 'operation' => 'complete',
        ], $headers)->assertOk()->assertJsonPath('status', 'complete');
        $replacement = $this->postJson($url, $request + ['heldLeases' => [$ids[1]]], $headers)
            ->assertOk()->assertJsonCount(1, 'tasks')->json('tasks.0');
        $this->assertNotContains($replacement['id'], $ids);
        $this->assertNotContains($replacement['book']['id'], array_column(array_column($initial, 'book'), 'id'));
        $this->assertDatabaseHas('audit_log', [
            'entity_id' => $initial[0]['book']['id'], 'action' => 'STUDIO_TASK_COMPLETED',
        ]);
        $this->postJson("/v1/publish/books/{$replacement['book']['id']}/studio-work", [
            'lease' => $replacement['id'], 'edition' => 2,
            'operation' => 'fail', 'stage' => 'BUILD_COVER', 'event' => 'failed',
        ], $headers)->assertOk()->assertJsonPath('status', 'released');
        foreach (['STUDIO_STAGE_FAILED', 'STUDIO_TASK_FAILED'] as $action) {
            $this->assertDatabaseHas('audit_log', ['entity_id' => $replacement['book']['id'], 'action' => $action]);
        }
    }

    public function test_cover_standard_replaces_commands_and_completes_each_existing_edition_once(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'cover standard', null)['token']);
        foreach ([0, 2, 4] as $edition) {
            $id = $this->adminCreateBook($admin, 'Cover test '.$edition, 0)['id'];
            DB::table('books')->where('id', $id)->update([
                'status' => 'PUBLISHED', 'edition_number' => $edition, 'has_pdf' => true,
            ]);
        }
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.studio.commands.save'), [
            'source' => 2, 'target' => 2,
            'stages' => \App\Http\Controllers\Panel\StudioCommandController::LEGACY_ARTWORK_METADATA,
        ])->assertRedirect();
        $url = '/v1/publish/studio-tasks/claim';
        $request = ['limit' => 3, 'stageSignatures' => true, 'resumeLeases' => true];
        $obsolete = $this->postJson($url, $request, $headers)->assertOk()->json('tasks.0');
        $this->post(route('panel.studio.commands.save'), ['workflow' => 'cover-standard-v1'])->assertRedirect();
        $this->assertDatabaseHas('studio_commands', ['id' => $obsolete['commandId'], 'paused' => true]);
        $this->assertDatabaseHas('studio_book_work', ['book_id' => $obsolete['book']['id'], 'lease_id' => null]);
        $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(0, 'tasks');

        $request['coverStandardV1'] = true;
        $tasks = $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(2, 'tasks')->json('tasks');
        $this->assertSame([2, 4], array_column($tasks, 'targetEdition'));
        foreach ($tasks as $task) {
            $this->assertSame(['BUILD_COVER'], $task['stages']);
            $receipts = "/v1/publish/books/{$task['book']['id']}/studio-stage-results";
            $this->postJson($receipts, [
                'lease' => $task['id'], 'edition' => $task['targetEdition'], 'stage' => 'BUILD_COVER',
                'language' => $task['targetLanguage'], 'algorithm' => 'varagh-java-v2-cover-'.$task['coverRevision'],
                'files' => ['cover.jpg' => str_repeat('a', 64)],
            ], $headers)->assertOk()->assertJsonStructure(['signature']);
            $this->getJson($receipts, $headers)->assertOk()->assertJsonPath('signatures.0.stage', 'BUILD_COVER');
            $this->postJson("/v1/publish/books/{$task['book']['id']}/studio-work", [
                'lease' => $task['id'], 'edition' => $task['targetEdition'], 'operation' => 'complete',
            ], $headers)->assertOk()->assertJsonPath('status', 'complete');
        }
        $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(0, 'tasks');
    }

    public function test_custom_catalog_plan_requires_capable_worker_and_explicit_publication(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'custom', null)['token']);
        $id = $this->adminCreateBook($admin, 'Example', 0)['id'];
        DB::table('books')->where('id', $id)->update(['language'=>'en', 'titles'=>null,
            'status'=>'DRAFT','edition_number'=>0, 'gutenberg_id'=>12, 'has_pdf'=>false]);
        $path = '/v1/publish/studio-catalog-commands';
        $filter = ['action'=>'preview','name'=>'Custom','order'=>'popular','status'=>'all','minRequests'=>0,
            'minReaders'=>0,'cover'=>'all','weight'=>20,'limit'=>1,'workflow'=>'custom'];
        $all = array_keys(\App\Http\Controllers\Panel\StudioCommandController::STAGES);
        $this->postJson($path,$filter+['stages'=>$all],$headers)->assertOk()->assertJsonCount(16,'counts')
            ->assertJsonPath('required',[])->assertJsonPath('publish',true);
        $this->postJson($path,$filter+['stages'=>['REPAIR_QUALITY']],$headers)->assertOk()
            ->assertJsonPath('required',['DOWNLOAD_GUTENBERG','TRANSLATE','QUALITY_CONTROL']);
        $plan = ['DOWNLOAD_GUTENBERG','TRANSLATE','QUALITY_CONTROL'];
        $preview = $this->postJson($path,$filter+['stages'=>['QUALITY_CONTROL']],$headers)->assertOk()
            ->assertJsonCount(3,'counts')->assertJsonPath('listInStore',false)->json('previewId');
        $this->assertDatabaseCount('studio_commands',0);
        $this->postJson($path,['action'=>'confirm','previewId'=>$preview,'confirmed'=>true],$headers)->assertOk();
        $url = '/v1/publish/studio-tasks/claim';
        $options = ['stageSignatures'=>true,'storeListing'=>true,'limit'=>1];
        $this->postJson($url,$options,$headers)->assertOk()->assertJsonCount(0,'tasks');
        $task = $this->postJson($url,$options+['catalogWorkflow'=>true],$headers)->assertOk()
            ->assertJsonPath('tasks.0.processDefinitions.explicitStages',true)
            ->assertJsonPath('tasks.0.sourceLanguage','en')->assertJsonPath('tasks.0.stages',$plan)->json('tasks.0');
        $bookUrl = '/v1/publish/books/'.$id;
        $lease = ['lease'=>$task['id'],'edition'=>0];
        foreach ($plan as $stage) {
            $this->postJson("$bookUrl/studio-stage-results",$lease+['stage'=>$stage,'language'=>'fa',
                'algorithm'=>'varagh-store-'.$preview,'files'=>['source.txt'=>str_repeat('a',64)]],$headers)->assertOk();
        }
        $this->postJson("$bookUrl/studio-work",$lease+['operation'=>'complete'],$headers)->assertOk();
        $this->assertDatabaseHas('books',['id'=>$id,'status'=>'DRAFT']);
    }

    public function test_store_listing_uses_database_rank_and_only_publishes_after_signed_completion(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'listing', null)['token']);
        foreach ([11, 12, 13, 14] as $n) {
            $id = $this->adminCreateBook($admin, 'Example '.$n, 0)['id'];
            DB::table('books')->where('id', $id)->update([
                'language'=>'en', 'titles'=>null, 'description'=>null, 'localized_descriptions'=>null,
                'status'=>'DRAFT','edition_number'=>$n === 14 ? 1 : 0, 'gutenberg_id'=>$n, 'has_pdf'=>false,
            ]);
            $ids[$n] = $id;
        }
        foreach ([12, 13] as $n) {
            $entry = (string) \Illuminate\Support\Str::uuid();
            DB::table('library_entries')->insert(['id'=>$entry,'book_id'=>$ids[$n],'user_id'=>$admin->userId,
                'status'=>'READING','created_at'=>now(),'updated_at'=>now()]);
        }
        DB::table('book_preparation_requests')->insert(['entry_id'=>$entry,'language'=>'fa','target_edition'=>4,
            'created_at'=>now(),'updated_at'=>now()]);
        $path = '/v1/publish/studio-catalog-commands';
        $filter = ['action'=>'preview','name'=>'Popular','order'=>'popular','status'=>'all','minRequests'=>0,
            'minReaders'=>0,'cover'=>'all','weight'=>20,'limit'=>2,'search'=>'Example','language'=>'en',
            'stages'=>['WRITE_STORE_DESCRIPTION','TRANSLATE_TITLE']];
        foreach (['TRANSLATE','QUALITY_CONTROL','REPAIR_QUALITY','BUILD_FINAL_BOOK','PUBLISH'] as $stage) {
            $this->postJson($path, array_replace($filter,['stages'=>[$stage]]),$headers)->assertUnprocessable();
        }
        $this->postJson($path, array_replace($filter,['minRequests'=>1]),$headers)->assertOk()->assertJsonPath('matched',1);
        $classic = $this->adminCreateBook($admin, 'Pride and Prejudice', 0)['id'];
        DB::table('books')->where('id', $classic)->update(['author'=>'Austen, Jane', 'language'=>'en',
            'gutenberg_id'=>1342, 'edition_number'=>0, 'has_pdf'=>false, 'description'=>null, 'titles'=>null]);
        $other = $this->adminCreateBook($admin, 'Pride and Prejudice: Second edition', 0)['id'];
        DB::table('books')->where('id', $other)->update(['author'=>'Austen, Jane', 'language'=>'en',
            'gutenberg_id'=>15342, 'edition_number'=>0, 'has_pdf'=>false, 'description'=>null, 'titles'=>null]);
        $this->postJson($path,array_replace($filter,['order'=>'classics','search'=>'']),$headers)
            ->assertOk()->assertJsonPath('matched',2)->assertJsonPath('uniqueWorks',1)->assertJsonPath('selected',1)->assertDontSee('Austen');
        $preview = $this->postJson($path,$filter,$headers)->assertOk()->assertJsonPath('matched',3)
            ->assertJsonPath('selected',2)->assertJsonPath('drafts',2)->assertJsonPath('counts.TRANSLATE_TITLE',2)
            ->assertDontSee('Example')->json('previewId');
        $this->assertDatabaseCount('studio_commands',0);
        $confirm = ['action'=>'confirm','previewId'=>$preview];
        $this->postJson($path,$confirm,$headers)->assertUnprocessable();
        $this->postJson($path,$confirm+['confirmed'=>true],$headers)->assertOk();
        $this->postJson($path,$confirm+['confirmed'=>true],$headers)->assertOk();
        $this->assertDatabaseCount('studio_commands',1);
        $url = '/v1/publish/studio-tasks/claim';
        $options = ['stageSignatures'=>true,'titleTranslation'=>true,'limit'=>2,'resumeLeases'=>true];
        $this->postJson($url,$options,$headers)->assertOk()->assertJsonCount(0,'tasks');
        $options['storeListing'] = true;
        $this->postJson($path,['action'=>'pause','id'=>$preview],$headers)->assertOk();
        $this->postJson($url,$options,$headers)->assertOk()->assertJsonCount(0,'tasks');
        $this->postJson($path,['action'=>'resume','id'=>$preview],$headers)->assertOk();
        $tasks = $this->postJson($url,$options,$headers)->assertOk()->assertJsonCount(2,'tasks')->json('tasks');
        $this->assertSame([$ids[13],$ids[12]],array_column(array_column($tasks,'book'),'id'));
        $task = $tasks[0];
        $this->assertSame(['TRANSLATE_TITLE','WRITE_STORE_DESCRIPTION'],$task['stages']);
        $this->assertSame(0,$task['targetEdition']);
        $this->assertSame('fa',$task['targetLanguage']);
        $this->assertSame('STORE_LISTING',$task['type']);
        $bookUrl = '/v1/publish/books/'.$ids[13];
        $lease = ['lease'=>$task['id'],'edition'=>0];
        $this->postJson("$bookUrl/studio-work",$lease+['operation'=>'complete'],$headers)->assertConflict();
        $body = $lease+['language'=>'fa','model'=>'local-model','files'=>[],'algorithm'=>'varagh-store-'.$preview];
        $this->postJson("$bookUrl/studio-stage-results",$body+['stage'=>'TRANSLATE_TITLE',
            'metadata'=>['titles'=>['fa'=>'کتاب نمونه']]],$headers)->assertOk();
        $this->postJson("$bookUrl/studio-stage-results",$body+['stage'=>'WRITE_STORE_DESCRIPTION',
            'metadata'=>['descriptions'=>['fa'=>'معرفی کوتاه']]],$headers)->assertOk();
        $this->postJson("$bookUrl/studio-work",$lease+['operation'=>'complete'],$headers)->assertOk();
        $this->assertDatabaseHas('books',['id'=>$ids[13],'status'=>'PUBLISHED','listed_on_demand'=>true,'has_pdf'=>false,'edition_number'=>0]);
        $this->assertDatabaseHas('book_preparation_requests',['entry_id'=>$entry,'completed_at'=>null]);
        $this->postJson($path,['action'=>'list'],$headers)->assertOk()->assertJsonPath('commands.0.completed',1)
            ->assertJsonPath('commands.0.remaining',1);
        $this->postJson($url,$options,$headers)->assertOk()->assertJsonCount(1,'tasks')->assertJsonPath('tasks.0.book.id',$ids[12]);
    }

    public function test_luna_title_standard_preserves_other_titles_and_signs_persian_result(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'titles', null)['token']);
        $id = $this->adminCreateBook($admin, 'The Sea', 0)['id'];
        DB::table('books')->where('id', $id)->update([
            'status' => 'PUBLISHED', 'edition_number' => 3, 'language' => 'en',
            'titles' => json_encode(['fr' => 'La mer']),
        ]);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.studio.commands.save'), [
            'workflow' => 'process-standards', 'processes' => ['TRANSLATE_TITLE'],
        ])->assertRedirect();
        $url = '/v1/publish/studio-tasks/claim';
        $request = ['limit' => 1, 'stageSignatures' => true, 'processStandards' => true];
        $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(0, 'tasks');
        $request['titleTranslation'] = true;
        $task = $this->postJson($url, $request, $headers)->assertOk()->json('tasks.0');
        $this->assertSame(['TRANSLATE_TITLE'], $task['stages']);
        $lease = ['lease' => $task['id'], 'edition' => 3];
        $payload = $lease + ['stage' => 'TRANSLATE_TITLE', 'model' => 'gpt-6-luna', 'language' => 'fa',
            'algorithm' => 'varagh-standard-translate-title-v1', 'files' => []];
        $endpoint = "/v1/publish/books/$id/studio-stage-results";
        $this->postJson($endpoint, $payload, $headers)->assertUnprocessable();
        $this->postJson($endpoint, $payload + ['metadata' => ['titles' => ['fa' => 'دریا']]], $headers)
            ->assertOk()->assertJsonPath('titleSha256', hash('sha256', 'دریا'))->assertJsonStructure(['signature']);
        $custom = array_replace($payload, ['provider' => 'lemonade', 'model' => 'local-title']);
        $this->postJson($endpoint, $custom + ['metadata' => ['titles' => ['fa' => 'دریا']]], $headers)
            ->assertOk()->assertJsonPath('provider', 'lemonade')->assertJsonPath('model', 'local-title')
            ->assertJsonStructure(['signature']);
        $titles = json_decode(DB::table('books')->where('id', $id)->value('titles'), true);
        $this->assertSame('The Sea', $titles['en']);
        $this->assertSame('La mer', $titles['fr']);
        $this->assertSame('دریا', $titles['fa']);
        $this->postJson("/v1/publish/books/$id/studio-work", $lease + ['operation' => 'complete'], $headers)->assertOk();
        $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(0, 'tasks');
    }

    public function test_manual_artwork_resumes_and_fills_one_batch_without_duplicates(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'manual batch', null)['token']);
        foreach (range(1, 11) as $index) {
            $id = $this->adminCreateBook($admin, 'Artwork batch '.$index, 0)['id'];
            DB::table('books')->where('id', $id)->update(['status'=>'PUBLISHED', 'edition_number'=>3, 'language'=>'fa', 'has_pdf'=>true]);
        }
        $this->post('/admin/login', ['email'=>$admin->email, 'password'=>'admin password 123']);
        $this->post(route('panel.studio.commands.save'), [
            'workflow'=>'process-standards', 'processes'=>['BUILD_COVER', 'BUILD_POSTER'],
        ])->assertRedirect();
        $url = '/v1/publish/studio-tasks/claim';
        $request = ['stageSignatures'=>true, 'resumeLeases'=>true, 'processStandards'=>true];
        $first = $this->postJson($url, $request + ['limit'=>1], $headers)->assertOk()->json('tasks.0');
        $manual = $request + ['limit'=>10, 'artworkCommandId'=>$first['commandId']];
        $tasks = $this->postJson($url, $manual, $headers)->assertOk()->assertJsonCount(10, 'tasks')->json('tasks');
        $this->assertSame($first['id'], $tasks[0]['id']);
        $this->assertCount(10, collect($tasks)->pluck('book.id')->unique());
        $this->postJson($url, $manual + ['heldLeases'=>array_column($tasks, 'id')], $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
    }

    public function test_selected_process_standards_claim_only_outdated_stages_without_upgrading_edition(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'process standards', null)['token']);
        $id = $this->adminCreateBook($admin, 'Independent standards', 0)['id'];
        DB::table('books')->where('id', $id)->update([
            'status' => 'PUBLISHED', 'edition_number' => 3, 'language' => 'fa', 'has_pdf' => true,
            'studio_process_signatures' => json_encode([
                'cover' => ['edition' => 1, 'stage' => 'BUILD_COVER', 'algorithm' => 'varagh-standard-build-cover-v1',
                    'language' => 'fa', 'signature' => 'cover'],
                'poster-en' => ['edition' => 3, 'stage' => 'BUILD_POSTER', 'algorithm' => 'varagh-standard-build-poster-v1',
                    'language' => 'en', 'signature' => 'poster-en'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.studio.commands.save'), [
            'workflow' => 'process-standards', 'processes' => ['BUILD_COVER', 'BUILD_POSTER'],
        ])->assertRedirect();
        $this->get(route('panel.studio.commands'))->assertOk()->assertSee('به‌روزرسانی به آخرین استاندارد')
            ->assertSee('Independent standards')->assertSee('ساخت پوستر فروشگاه · استاندارد 1')
            ->assertDontSee('ساخت جلد فروشگاه · استاندارد 1</td>', false);
        $url = '/v1/publish/studio-tasks/claim';
        $request = ['limit' => 1, 'stageSignatures' => true, 'resumeLeases' => true, 'processStandards' => true];
        $task = $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(1, 'tasks')->json('tasks.0');
        $this->assertSame(['BUILD_POSTER'], $task['stages']);
        $this->postJson($url, $request + ['artworkCommandId'=>(string) \Illuminate\Support\Str::uuid()], $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
        $manual = $request + ['artworkCommandId'=>$task['commandId'], 'preferredArtworkLease'=>$task['id']];
        $this->postJson($url, $manual, $headers)->assertOk()->assertJsonPath('tasks.0.id', $task['id']);
        DB::table('studio_commands')->where('id',$task['commandId'])->update(['paused'=>true]);
        $this->postJson($url, $manual, $headers)->assertOk()->assertJsonCount(0,'tasks');
        DB::table('studio_commands')->where('id',$task['commandId'])->update(['paused'=>false]);
        $this->assertSame(1, $task['processDefinitions']['standardVersions']['BUILD_POSTER']);
        $this->assertSame(3, $task['targetEdition']);

        $bookUrl = "/v1/publish/books/$id";
        $lease = ['lease' => $task['id'], 'edition' => 3];
        $this->postJson("$bookUrl/studio-work", $lease + ['operation' => 'complete'], $headers)->assertConflict();
        $this->postJson("$bookUrl/studio-stage-results", $lease + [
            'stage' => 'BUILD_POSTER', 'language' => 'fa',
            'algorithm' => 'varagh-standard-build-poster-v1', 'files' => ['poster.png' => str_repeat('b', 64)],
        ], $headers)->assertOk();
        $this->postJson("$bookUrl/studio-work", $lease + ['operation' => 'complete'], $headers)
            ->assertOk()->assertJsonPath('status', 'complete');
        $this->assertDatabaseHas('books', ['id' => $id, 'edition_number' => 3]);
        $this->postJson($url, $request, $headers)->assertOk()->assertJsonCount(0, 'tasks');
        $this->get(route('panel.studio.commands'))->assertOk()->assertDontSee('Independent standards');
    }

    public function test_admin_cancels_only_selected_pending_translation_requests(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->adminCreateBook($admin, 'Queued translation', 0)['id'];
        $entry = \App\Models\LibraryEntry::create([
            'user_id' => $admin->userId, 'book_id' => $id, 'status' => 'WANT_TO_READ',
        ]);
        foreach (['fa', 'de'] as $language) {
            DB::table('book_preparation_requests')->insert([
                'entry_id' => $entry->id, 'language' => $language, 'target_edition' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('studio_book_work')->insert([
            'book_id' => $id, 'preparation_language' => 'fa', 'target_edition' => 1,
            'lease_id' => (string) \Illuminate\Support\Str::uuid(), 'lease_until' => now()->addHour(),
        ]);
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.studio.commands'))->assertOk()->assertSee('لغو درخواست‌های ترجمهٔ انتخاب‌شده');
        $this->post(route('panel.studio.commands.save'), [
            'workflow' => 'cancel-preparation-requests', 'requests' => [$id.'|fa|1'],
        ])->assertRedirect(route('panel.studio.commands'))->assertSessionHas('studio_preparations_cancelled', 1);
        $this->assertDatabaseMissing('book_preparation_requests', ['entry_id' => $entry->id, 'language' => 'fa']);
        $this->assertDatabaseHas('book_preparation_requests', ['entry_id' => $entry->id, 'language' => 'de']);
        $this->assertDatabaseHas('studio_book_work', ['book_id' => $id, 'lease_id' => null]);
        $this->assertDatabaseHas('library_entries', ['id' => $entry->id, 'book_id' => $id]);
        $this->assertDatabaseHas('books', ['id' => $id]);
    }

    public function test_operational_workflows_claim_draft_and_pdf_only_books(): void
    {
        $admin = $this->registerAdmin();
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'workflow test', null)['token']);
        $controller = \App\Http\Controllers\Panel\StudioCommandController::class;
        $draft = $this->adminCreateBook($admin, 'Draft for V4', 0)['id'];
        DB::table('books')->where('id', $draft)->update(['status' => 'DRAFT', 'edition_number' => 0, 'gutenberg_id' => 1342]);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.studio.commands'))->assertOk()->assertSee('ساخت کامل کتاب');
        $this->post(route('panel.studio.commands.save'), [
            'source' => 0, 'target' => 3, 'stages' => $controller::FULL_V4,
        ])->assertSessionHasErrors('stages');
        $this->post(route('panel.studio.commands.save'), [
            'source' => 0, 'target' => 4, 'stages' => $controller::FULL_V4,
        ])->assertRedirect(route('panel.studio.commands'));
        $command = DB::table('studio_commands')->value('id');
        $configuration = json_decode(DB::table('studio_commands')->where('id', $command)->value('configuration'), true);
        $this->assertSame(4, $configuration['workflowVersion']);
        $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures' => true], $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
        $draftLease = $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures' => true, 'categoryStage' => true, 'storeDescriptionStage' => true], $headers)
            ->assertOk()->assertJsonPath('tasks.0.book.id', $draft)
            ->assertJsonPath('tasks.0.stages', $controller::FULL_V4)->json('tasks.0.id');
        $category = DB::table('categories')->value('slug');
        if ($category === null) {
            $category = 'test-fiction';
            DB::table('categories')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'slug' => $category, 'name_fa' => 'داستان', 'name_en' => 'Fiction']);
        }
        $stage = ['lease' => $draftLease, 'edition' => 4, 'stage' => 'SET_CATEGORIES', 'language' => 'fa', 'algorithm' => 'test', 'files' => []];
        $stageUrl = "/v1/publish/books/$draft/studio-stage-results";
        $this->postJson($stageUrl, $stage, $headers)->assertUnprocessable();
        $this->postJson("/v1/publish/books/$draft/studio-work", [
            'lease' => $draftLease, 'edition' => 4, 'operation' => 'complete',
        ], $headers)->assertUnprocessable();
        $this->postJson($stageUrl, $stage + ['metadata' => ['categories' => [$category]]], $headers)
            ->assertOk()->assertJsonPath('categories.0', $category);
        $this->assertDatabaseHas('book_categories', ['book_id' => $draft]);
        DB::table('books')->where('id', $draft)->update(['description' => null, 'localized_descriptions' => null]);
        $descriptionStage = array_replace($stage, ['stage' => 'WRITE_STORE_DESCRIPTION']);
        $this->postJson($stageUrl, $descriptionStage, $headers)->assertUnprocessable();
        $description = 'داستان ماجرای پسری است که در پی پیدا کردن خانواده‌اش به سفر می‌رود.';
        $this->postJson($stageUrl, $descriptionStage + ['metadata' => ['descriptions' => ['fa' => $description]]], $headers)
            ->assertOk()->assertJsonPath('descriptionSha256', hash('sha256', $description));
        $this->assertDatabaseHas('books', ['id' => $draft, 'description' => $description]);


        $missing = $this->adminCreateBook($admin, 'Draft without Gutenberg ID', 0)['id'];
        DB::table('books')->where('id', $missing)->update(['status' => 'DRAFT', 'edition_number' => 0, 'gutenberg_id' => 0]);
        $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures' => true, 'categoryStage' => true, 'storeDescriptionStage' => true], $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
        $this->postJson('/v1/publish/studio-tasks/claim', [
            'stageSignatures' => true, 'categoryStage' => true, 'storeDescriptionStage' => true, 'resolveMissingGutenberg' => true,
        ], $headers)->assertOk()->assertJsonCount(0, 'tasks');
        $this->postJson("/v1/publish/books/$draft/studio-work", [
            'lease' => $draftLease, 'edition' => 4, 'operation' => 'release',
        ], $headers)->assertOk()->assertJsonPath('status', 'released');
        DB::table('books')->where('id', $draft)->update(['edition_number' => 4]);
        $discovery = ['stageSignatures' => true, 'resolveMissingGutenberg' => true, 'categoryStage' => true, 'storeDescriptionStage' => true];
        $missingLease = $this->postJson('/v1/publish/studio-tasks/claim', $discovery, $headers)
            ->assertOk()->assertJsonPath('tasks.0.book.id', $missing)->json('tasks.0.id');
        $this->postJson("/v1/publish/books/$missing/studio-work", [
            'lease' => $missingLease, 'edition' => 4, 'operation' => 'skip-source',
        ], $headers)->assertOk()->assertJsonPath('status', 'released');
        $this->postJson('/v1/publish/studio-tasks/claim', $discovery, $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
        $this->assertDatabaseHas('books', ['id' => $missing, 'edition_number' => 0, 'gutenberg_id' => 0]);

        $pdfOnly = $this->adminCreateBook($admin, 'Legacy PDF only', 0)['id'];
        $translated = $this->adminCreateBook($admin, 'Legacy PDF with translation', 0)['id'];
        DB::table('books')->whereIn('id', [$pdfOnly, $translated])->update(['status' => 'PUBLISHED', 'edition_number' => 2, 'has_pdf' => true]);
        \Illuminate\Support\Facades\Storage::fake('local')->put("studio-files/$translated/2/fa/translation.md/".str_repeat('a', 64), 'translated');
        DB::table('studio_commands')->where('id', $command)->update(['paused' => true]);
        $this->post(route('panel.studio.commands.save'), [
            'source' => 2, 'target' => 2, 'stages' => $controller::LEGACY_ARTWORK_METADATA,
        ])->assertRedirect(route('panel.studio.commands'));
        $lease = $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures' => true], $headers)
            ->assertOk()->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.book.id', $pdfOnly)
            ->assertJsonPath('tasks.0.stages', $controller::LEGACY_ARTWORK_METADATA)->json('tasks.0.id');
        $this->postJson("/v1/publish/books/$pdfOnly/studio-work", [
            'lease' => $lease, 'edition' => 2, 'operation' => 'complete',
        ], $headers)->assertOk()->assertJsonPath('status', 'complete');
        $this->assertDatabaseHas('books', ['id' => $pdfOnly, 'edition_number' => 2, 'has_pdf' => true]);
        $this->postJson('/v1/publish/studio-tasks/claim', ['stageSignatures' => true], $headers)
            ->assertOk()->assertJsonCount(0, 'tasks');
    }

    public function test_working_files_are_private_and_reusable(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->adminCreateBook($admin, 'Working file test', 0)['id'];
        $headers = self::bearer(app(DeveloperTokenService::class)->create($admin->userId, 'file test', null)['token']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $url = "/v1/publish/books/$book/editions/1/languages/fa/files";
        $text = 'working text';
        $hash = hash('sha256', $text);
        $path = "$url/translation.txt/$hash";
        $this->getJson($url)->assertUnauthorized();
        $this->post($path, ['file' => self::file('translation.txt', 'wrong')], $headers)->assertUnprocessable();
        for ($repeat = 0; $repeat < 2; $repeat++) {
            $this->post($path, ['file' => self::file('translation.txt', $text)], $headers)
                ->assertOk()->assertJsonPath('sha256', $hash);
        }
        $this->getJson($url, $headers)->assertOk()->assertJsonCount(1, 'files')->assertJsonPath('files.0.bytes', strlen($text));
        $this->getJson($path)->assertUnauthorized();
        $this->assertSame($text, $this->get($path, $headers)->assertOk()->streamedContent());
    }

    public function test_existing_book_media_moves_without_breaking_downloads(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $admin = $this->registerAdmin();
        $pdf = self::samplePdf(2000);
        $id = $this->publishedBook($admin, 'Migration media test', 0, $pdf, 0)['id'];
        $query = \App\Models\BookAsset::where('book_id', $id)->where('kind', 'PDF')->where('active', true);
        $old = $query->value('storage_key');
        $migration = app(\App\Services\Storage\StudioMediaMigration::class);
        $this->assertGreaterThan(0, $migration->run());
        $this->assertStringStartsWith("studio-files/$id/1/fa/book.pdf/", $query->value('storage_key'));
        $this->assertFileExists(app(\App\Services\Storage\StorageService::class)->path($old));
        $this->assertSame($pdf, $this->bodyOf($this->get("/v1/books/$id/content")->assertOk()));
        $this->assertSame(0, $migration->run());
    }}
