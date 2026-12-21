<?php

namespace Tests;

use App\Models\User;
use App\Services\Identity\OidcTokenVerifier;
use App\Services\Security\PasswordService;
use App\Services\Sms\SmsSender;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestIdentity;

/**
 * Boots the whole application against a real database (SQLite in memory) so migrations, constraints and
 * the HTTP stack behave as in production. Tests use unique data instead of cleaning tables.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'varagh-test-'.bin2hex(random_bytes(6));
        config([
            'varagh.storage.root' => $this->storageRoot,
            'varagh.storage.max_pdf_bytes' => 1048576,
            'varagh.storage.max_audio_bytes' => 1048576,
            'varagh.storage.max_cover_bytes' => 4096,
        ]);
        // The money rules most tests were written for: a plain split, no conditions for gold recordings, five friends
        // for 90 days. RevenueTest switches the rules of the panel's «مدل درآمد» on one by one.
        config([
            'varagh.accounting.creator_share_percent' => 50, 'varagh.accounting.low_usage_minutes' => 0,
            'varagh.accounting.max_creator_share_percent' => 100, 'varagh.accounting.support_months' => 0, 'varagh.accounting.settle_day' => 4,
            'varagh.voices.gold' => ['min_minutes' => 0, 'min_listeners' => 0, 'min_rating' => 0, 'min_votes' => 0, 'min_age_days' => 0, 'no_copyright_reports' => false, 'first_review' => false],
            'varagh.referral.every' => 5, 'varagh.referral.reward_days' => 90, 'varagh.referral.invitee_days' => 0, 'varagh.referral.min_days' => 1,
            'varagh.referral.max_reward_days' => 0, 'varagh.referral.paid_after_members' => 0, 'varagh.premium.price_lock' => false,
        ]);
        $identity = new TestIdentity();
        $this->app->instance(SmsSender::class, $identity);
        $this->app->instance(OidcTokenVerifier::class, $identity);
        TestIdentity::$smsDown = false;
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storageRoot)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storageRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->storageRoot);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected static function unique(string $prefix): string
    {
        return $prefix.(++self::$seq).base_convert((string) (hrtime(true) % 100000), 10, 36);
    }

    // ---------------------------------------------------------------- accounts

    protected function register(): Session
    {
        $name = strtolower(self::unique('u'));
        $email = $name.'@example.com';
        $body = $this->postJson('/v1/auth/register', ['username' => $name, 'email' => $email, 'password' => 'correct horse battery'])
            ->assertOk()->json();

        return new Session($body['user']['id'], $email, $body['accessToken'], $body['refreshToken']);
    }

    /** Switches business mode on (recording needs it), as the app's settings do. */
    protected function businessOn(Session $s): Session
    {
        $this->putJson('/v1/me/business/enabled', ['enabled' => true], $this->h($s))->assertOk();

        return $s;
    }

    /** Creates an ADMIN directly in the database (there is no API to self-promote) and signs in. */
    protected function registerAdmin(): Session
    {
        $name = strtolower(self::unique('a'));
        $email = $name.'@example.com';
        User::create([
            'email' => $email, 'username' => $name, 'password_hash' => app(PasswordService::class)->hash('admin password 123'),
            'roles' => 'USER,ADMIN',
        ]);
        $body = $this->postJson('/v1/auth/login', ['email' => $email, 'password' => 'admin password 123'])->assertOk()->json();

        return new Session($body['user']['id'], $email, $body['accessToken'], $body['refreshToken']);
    }

    protected function h(?Session $s, array $extra = []): array
    {
        return ($s === null ? [] : ['Authorization' => $s->bearer()]) + $extra;
    }

    // ---------------------------------------------------------------- content fixtures

    /** The smallest thing the sniffer accepts as a PDF, padded to [$size] bytes. */
    protected static function samplePdf(int $size): string
    {
        $header = "%PDF-1.4\n%test\n";
        $size = max($size, 16);
        $body = '';
        for ($i = strlen($header); $i < $size; $i++) {
            $body .= chr(ord('a') + ($i % 26));
        }

        return $header.$body;
    }

    /** An "MP3": an ID3 tag header followed by deterministic filler. */
    protected static function sampleMp3(int $size): string
    {
        $header = "ID3\x03\x00\x00\x00\x00\x00\x00";
        $size = max($size, 16);
        $body = '';
        for ($i = strlen($header); $i < $size; $i++) {
            $body .= chr($i % 251);
        }

        return $header.$body;
    }

    protected static function samplePng(): string
    {
        return "\x89PNG\r\n\x1a\n\x00\x00\x00\x00IEND";
    }

    protected static function file(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** [$access] FREE or GOLD; a number is read as the price books used to have (above zero: gold). */
    protected function adminCreateBook(Session $admin, string $title, int|string $access = 'FREE'): array
    {
        return $this->postJson('/v1/admin/books', [
            'title' => $title, 'author' => 'Author of '.$title, 'description' => 'Description of '.$title, 'language' => 'fa',
            'pageCount' => 120, 'access' => self::access($access), 'categories' => [], 'tags' => ['test'],
        ], $this->h($admin))->assertCreated()->json();
    }

    protected static function access(int|string $access): string
    {
        return is_int($access) ? ($access > 0 ? 'GOLD' : 'FREE') : strtoupper($access);
    }

    protected function adminUploadPdf(Session $admin, string $bookId, string $bytes): array
    {
        return $this->post("/v1/admin/books/{$bookId}/content", ['file' => self::file('book.pdf', $bytes)],
            $this->h($admin, ['Accept' => 'application/json']))->assertOk()->json();
    }

    protected function adminAddTrack(Session $admin, string $bookId, string $title, int $durationMs, string $audio, ?string $chapters = null): array
    {
        $data = ['file' => self::file('track.mp3', $audio), 'title' => $title, 'durationMs' => $durationMs];
        if ($chapters !== null) {
            $data['chapters'] = $chapters;
        }

        return $this->post("/v1/admin/books/{$bookId}/audio/tracks", $data, $this->h($admin, ['Accept' => 'application/json']))->assertOk()->json();
    }

    protected function adminEnableAudiobook(Session $admin, string $bookId, bool $enabled): void
    {
        $this->putJson("/v1/admin/books/{$bookId}/audiobook", ['enabled' => $enabled], $this->h($admin))->assertOk();
    }

    protected function adminPublish(Session $admin, string $bookId): void
    {
        $this->postJson("/v1/admin/books/{$bookId}/publish", [], $this->h($admin))->assertOk();
    }

    /** A published book; pass null/0 to leave the PDF or the audiobook out. */
    protected function publishedBook(Session $admin, string $title, int|string $access, ?string $pdf, int $audioTracks): array
    {
        $book = $this->adminCreateBook($admin, $title, $access);
        $id = $book['id'];
        if ($pdf !== null) {
            $this->adminUploadPdf($admin, $id, $pdf);
        }
        for ($i = 1; $i <= $audioTracks; $i++) {
            $this->adminAddTrack($admin, $id, "Track {$i}", 60000 * $i, self::sampleMp3(4096 + $i));
        }
        if ($audioTracks > 0) {
            $this->adminEnableAudiobook($admin, $id, true);
        }
        $this->adminPublish($admin, $id);

        return $this->getJson("/v1/admin/books/{$id}", $this->h($admin))->assertOk()->json();
    }

    // ---------------------------------------------------------------- a book a reader already has

    /** Gives [$user] the book as an admin does (books are not sold any more; earlier purchases are kept this way). */
    protected function giveBook(Session $user, string $bookId): void
    {
        app(\App\Services\Commerce\EntitlementService::class)->grant($user->userId, $bookId, null, 'ADMIN_GRANT');
    }

    protected function rows(string $table, array $where): int
    {
        return DB::table($table)->where($where)->count();
    }

    /** The bytes a (possibly ranged) file response would send. */
    protected function bodyOf(TestResponse $response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    }
}
