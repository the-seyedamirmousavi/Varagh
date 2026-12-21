<?php
namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InstagramPostTest extends TestCase
{
    public function test_private_post_roundtrip(): void
    {
        $admin = $this->registerAdmin();
        $id = $this->publishedBook($admin,'Frankenstein','FREE',self::samplePdf(200),1)['id'];
        $headers = ['Authorization'=>'Bearer '.app(DeveloperTokenService::class)->create($admin->userId,'instagram',null)['token']];
        $url = "/v1/publish/books/$id/instagram";
        $this->getJson($url)->assertUnauthorized();
        $this->getJson($url,$headers)->assertOk()->assertJsonPath('latest',null);
        $data = ['language'=>'fa','version'=>1,'caption'=>'مخلوق ویکتور'];
        $this->postJson($url,$data,$headers)->assertUnprocessable();
        $this->markTestSkippedUnlessFixture();
        $path = getenv('VARAGH_TEST_POST');
        $hash = hash_file('sha256',$path);
        try {
            $data['image'] = UploadedFile::fake()->createWithContent('post.jpg',file_get_contents($path));
            $this->postJson($url,$data,$headers)->assertOk()->assertJsonPath('sha256',$hash)->assertJsonStructure(['signature']);
            $this->getJson($url,$headers)->assertJsonPath('latest.caption',$data['caption']);
            $this->getJson("$url/$hash",$headers)->assertOk();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory(storage_path("app/instagram/$id"));
        }
    }

    private function markTestSkippedUnlessFixture(): void
    {
        if (!is_file((string)getenv('VARAGH_TEST_POST'))) $this->markTestSkipped('Provide VARAGH_TEST_POST JPEG');
    }
}
