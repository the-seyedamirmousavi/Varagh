<?php

namespace Tests\Feature;

use App\Services\Developer\DeveloperTokenService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AndroidReleaseTest extends TestCase
{
    public function test_the_direct_link_serves_the_latest_signed_studio_release(): void
    {
        $this->app->useStoragePath($this->storageRoot.'/release-test');
        File::ensureDirectoryExists(storage_path('app'));
        $keys = \Tests\Support\TestIdentity::keys();
        $key = $keys['private'];
        File::put(storage_path('app/deploy-public.pem'), $keys['public']);

        $admin = $this->registerAdmin();
        $token = app(DeveloperTokenService::class)->create($admin->userId, 'apk-test', null)['token'];
        $publish = function (int $code, string $version, string $contents, bool $valid = true) use ($key, $token) {
            $hash = hash('sha256', $contents);
            openssl_sign("varagh-apk:$code:$version:$hash", $signature, $key, OPENSSL_ALGO_SHA256);

            return $this->post('/v1/publish/android-release', [
                'apk' => UploadedFile::fake()->createWithContent('varagh.apk', $contents),
                'code' => $code,
                'version' => $version,
            ], [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
                'X-Apk-Signature' => base64_encode($valid ? $signature : 'invalid'),
            ]);
        };

        $url = route('site.download.apk');
        $this->get($url)->assertNotFound();
        $publish(1, '1.0', 'first release', false)->assertForbidden();
        $publish(1, '1.0', 'first release')->assertOk()->assertJsonPath('code', 1);
        $this->get($url)->assertOk()->assertDownload('Varagh-1.0.apk');

        $publish(2, '1.1', 'second release')->assertOk();
        $publish(1, '1.0', 'first release')->assertConflict();
        $this->get('/download/varagh.json')->assertOk()->assertJsonPath('release.code', 2)
            ->assertJsonPath('downloadUrl', $url);
        $download = $this->get($url)->assertOk()->assertDownload('Varagh-1.1.apk');
        $this->assertSame('second release', File::get($download->baseResponse->getFile()->getPathname()));
        $this->get('/download')->assertOk()->assertSee($url)->assertDontSee('cafebazaar.ir');
    }
}
