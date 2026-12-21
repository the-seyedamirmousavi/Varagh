<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Publishing books with a token made in the admin panel: a book, its PDF, another language, its cover, published. */
class PublishApiTest extends TestCase
{
    public function test_studio_can_publish_a_translated_pdf_without_an_original_pdf(): void
    {
        $admin = $this->registerAdmin();
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'studio', null)['token'];
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $id = $this->postJson('/v1/publish/books', ['title' => 'Catriona', 'language' => 'en'], $headers)
            ->assertCreated()->json('id');
        $url = "/v1/publish/books/$id";
        $this->postJson("$url/publish", [], $headers)->assertConflict()->assertJsonPath('code', 'BOOK_HAS_NO_CONTENT');
        $this->post("$url/editions", [
            'language' => 'fa', 'title' => 'کاتریونا', 'file' => self::file('fa.pdf', self::samplePdf(2)),
        ], $headers)->assertOk()->assertJsonPath('hasPdf', false);
        $this->postJson("$url/publish", [], $headers)->assertOk()
            ->assertJsonPath('status', 'PUBLISHED')->assertJsonPath('editions.0.language', 'fa');
    }

    public function test_a_token_from_the_panel_publishes_a_book_with_two_languages(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->post(route('panel.developer.tokens.create'), ['name' => 'book script'])->assertRedirect();
        $this->get(route('panel.developer'))->assertOk()->assertSee('بارگذاری کتاب با API')->assertSee('/v1/publish/books');
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'script', null)['token'];
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $id = $this->postJson('/v1/publish/books', ['title' => 'قمارباز', 'author' => 'فیودور داستایفسکی', 'language' => 'fa', 'gutenbergId' => 79981, 'access' => 'FREE', 'tags' => ['کلاسیک']], $h)
            ->assertCreated()->assertJsonPath('gutenbergId', 79981)->json('id');
        $this->post("/v1/publish/books/{$id}/content", ['file' => self::file('fa.pdf', self::samplePdf(3))], $h)->assertOk();
        $this->post("/v1/publish/books/{$id}/editions", ['language' => 'en', 'title' => 'The Gambler', 'file' => self::file('en.pdf', self::samplePdf(2))], $h)->assertOk();
        $this->post("/v1/publish/books/{$id}/cover", ['file' => self::file('c.png', self::samplePng())], $h)->assertOk();
        $this->postJson("/v1/publish/books/{$id}/publish", [], $h)->assertOk();

        $book = $this->getJson("/v1/books/{$id}")->assertOk()->json();
        $this->assertSame(['fa', 'en'], array_column($book['editions'], 'language'));
        $this->assertTrue($book['hasPdf']);
        $this->assertSame('قمارباز', $this->getJson('/v1/publish/books?q='.urlencode('قمارباز'), $h)->assertOk()->json('items.0.title'));
        $this->assertSame($admin->userId, DB::table('audit_log')->where('action', 'BOOK_PUBLISHED')->value('actor_id'));
    }

    public function test_studio_assigns_one_lease_per_old_book_and_records_completion(): void
    {
        $admin = $this->registerAdmin();
        $tokenService = app(DeveloperTokenService::class);
        $first = ['Authorization' => 'Bearer '.$tokenService->create($admin->userId, 'first studio', null)['token']];
        $second = ['Authorization' => 'Bearer '.$tokenService->create($admin->userId, 'second studio', null)['token']];
        $book = $this->publishedBook($admin, 'Old edition', 'FREE', self::samplePdf(1024), 0);
        $url = '/v1/publish/studio-tasks/claim';
        $opts = ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true];
        $this->postJson($url,['limit'=>11]+$opts,$first)->assertUnprocessable();
        $task = $this->postJson($url,$opts,$first)->assertOk()->assertJsonPath('tasks.0.type','AUTO_ART')
            ->assertJsonPath('tasks.0.stages',['BUILD_COVER','BUILD_POSTER'])->json('tasks.0');
        $this->postJson($url,$opts,$second)->assertOk()->assertJsonCount(0,'tasks');
        $this->postJson($url,$opts,$first)->assertOk()->assertJsonPath('tasks.0.id',$task['id']);
        $work = ['operation'=>'complete','lease'=>$task['id'],'edition'=>$task['targetEdition']];
        $post = '/v1/publish/books/'.$book['id'].'/studio-work';
        $this->postJson($post,$work,$second)->assertOk()->assertJsonPath('status','lost');
        $this->postJson($post,$work,$first)->assertConflict();
        $this->assertDatabaseHas('books',['id'=>$book['id'],'edition_number'=>1]);
    }

    public function test_opening_an_undiscovered_book_prioritizes_its_cover_in_studio(): void
    {
        $admin = $this->registerAdmin();
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'discovery studio', null)['token'];
        $first = $this->publishedBook($admin, 'First discovery', 'FREE', self::samplePdf(2), 0);
        $selected = $this->publishedBook($admin, 'Selected discovery', 'FREE', self::samplePdf(2), 0);
        DB::table('books')->whereIn('id', [$first['id'], $selected['id']])->update(['language' => 'fa']);

        $this->getJson('/v1/books?sort=UNDISCOVERED')->assertOk()->assertJsonCount(2, 'items');
        $this->assertSame([], \Illuminate\Support\Facades\Cache::get('studio:exposure:'.now()->format('Ymd'), []));
        $this->getJson('/v1/books/'.$selected['id'])->assertOk();

        $this->postJson('/v1/publish/studio-tasks/claim', [
            'stageSignatures' => true,
            'limit' => 1,
            'studioInstance' => (string) \Illuminate\Support\Str::uuid(),
            'languagePreparation' => true,
            'storeDescriptionStage' => true,
            'categoryStage' => true,
            'textBatch' => true,
        ], ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('tasks.0.type', 'AUTO_ART')
            ->assertJsonPath('tasks.0.book.id', $selected['id'])
            ->assertJsonPath('tasks.0.stages.0', 'BUILD_COVER');
    }

    public function test_expired_studio_work_can_be_allocated_again_and_rejects_the_old_lease(): void
    {
        $this->freezeSecond();
        $admin = $this->registerAdmin();
        $tokens = app(DeveloperTokenService::class);
        $first = ['Authorization' => 'Bearer '.$tokens->create($admin->userId, 'first expiry', null)['token']];
        $second = ['Authorization' => 'Bearer '.$tokens->create($admin->userId, 'second expiry', null)['token']];
        $book = $this->publishedBook($admin, 'Lease fixture', 'FREE', self::samplePdf(1024), 0);
        DB::table('books')->where('id', $book['id'])->update(['gutenberg_id' => 79981]);

        $claim = '/v1/publish/studio-tasks/claim';
        $firstTask = $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $first)->assertOk()
            ->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.book.id', $book['id'])
            ->assertJsonPath('tasks.0.expiresAt', now()->addHours(48)->toISOString())->json('tasks.0');
        $this->travel(172799)->seconds();
        $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $second)->assertOk()->assertJsonCount(0, 'tasks');

        $url = '/v1/publish/books/'.$book['id'].'/studio-work';
        $old = ['operation' => 'renew', 'lease' => $firstTask['id'], 'edition' => $firstTask['targetEdition']];
        $this->postJson($url, $old, $first)->assertOk()->assertJsonPath('status', 'acquired');
        $this->travel(172799)->seconds();
        $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $second)->assertOk()->assertJsonCount(0, 'tasks');
        $this->travel(1)->second();

        $next = $this->postJson($claim, ['stageSignatures'=>true,'limit'=>1,'studioInstance'=>(string)\Illuminate\Support\Str::uuid(),
            'languagePreparation'=>true,'storeDescriptionStage'=>true,'categoryStage'=>true,'textBatch'=>true], $second)->assertOk()->assertJsonCount(1, 'tasks')
            ->assertJsonPath('tasks.0.book.id', $book['id'])->json('tasks.0');
        $this->assertNotSame($firstTask['id'], $next['id']);
        $this->postJson($url, [...$old, 'operation' => 'complete'], $first)->assertOk()->assertJsonPath('status', 'lost');
        $this->assertDatabaseHas('books', ['id' => $book['id'], 'edition_number' => 1]);
    }

    public function test_studio_edits_the_same_book_and_replaces_its_pdf_without_creating_a_second_book(): void
    {
        $admin = $this->registerAdmin();
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'edit studio', null)['token'];
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $payload = ['title' => 'Original title', 'language' => 'fa', 'gutenbergId' => 79981];
        $id = $this->postJson('/v1/publish/books', $payload, $headers)
            ->assertCreated()->assertJsonPath('status', 'DRAFT')->json('id');
        $url = '/v1/publish/books/'.$id;
        $first = self::samplePdf(1024);
        $this->post($url.'/content', ['file' => self::file('first.pdf', $first)], $headers)
            ->assertOk()->assertJsonPath('pdf.sha256', hash('sha256', $first));
        $this->postJson($url.'/publish', [], $headers)->assertOk();
        $this->putJson($url, [...$payload, 'title' => 'Updated title'], $headers)
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('gutenbergId', 79981);
        $second = self::samplePdf(2048);
        $this->post($url.'/content', ['file' => self::file('second.pdf', $second)], $headers)->assertOk();
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('title', 'Updated title')
            ->assertJsonPath('status', 'PUBLISHED')->assertJsonPath('pdf.sha256', hash('sha256', $second));
        $this->assertSame(1, DB::table('books')->where('gutenberg_id', 79981)->count());
        $this->assertSame(1, DB::table('book_assets')->where('book_id', $id)->where('kind', 'PDF')->where('active', true)->count());
    }

    public function test_without_a_valid_token_nothing_and_never_the_rest_of_the_admin_api(): void
    {
        $this->postJson('/v1/publish/books', ['title' => 'x'])->assertUnauthorized();
        $this->postJson('/v1/publish/books', ['title' => 'x'], ['Authorization' => 'Bearer vrg_wrong'])->assertUnauthorized();
        $admin = $this->registerAdmin();
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'script', null)['token'];
        // the token is for books only: the rest of /v1/admin wants a signed-in administrator
        $this->getJson('/v1/admin/users', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->getJson('/v1/admin/orders', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }
}
