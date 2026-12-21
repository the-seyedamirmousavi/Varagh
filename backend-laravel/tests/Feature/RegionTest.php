<?php

namespace Tests\Feature;

use App\Support\Region;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestIdentity;
use Tests\TestCase;

/** Readers in Iran see Persian and toman; everyone else English and US dollars, decided account > phone > IP. */
class RegionTest extends TestCase
{
    public function test_where_the_reader_is_decides_language_and_currency(): void
    {
        // a local address in development: Iran
        $this->getJson('/v1/region')->assertOk()->assertJsonPath('region', 'IR')->assertJsonPath('currency', 'IRR')->assertJsonPath('source', 'DEFAULT');
        // the phone's SIM
        $this->getJson('/v1/region', ['X-Device-Country' => 'de'])->assertJsonPath('region', 'INTL')
            ->assertJsonPath('currency', 'USD')->assertJsonPath('language', 'en')->assertJsonPath('country', 'DE')->assertJsonPath('source', 'DEVICE');
        // the address
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->getJson('/v1/region')->assertJsonPath('region', 'INTL')->assertJsonPath('source', 'IP');
        $this->withServerVariables(['REMOTE_ADDR' => '5.160.0.1'])->getJson('/v1/region')->assertJsonPath('region', 'IR');
        // Persian but not toman: Afghanistan
        $this->getJson('/v1/region', ['X-Device-Country' => 'AF'])->assertJsonPath('language', 'fa')->assertJsonPath('currency', 'USD');
    }

    public function test_the_account_country_wins_over_the_phone_and_the_address(): void
    {
        $reader = $this->register();
        DB::table('users')->where('id', $reader->userId)->update(['country' => 'IR', 'country_source' => 'ACCOUNT']);
        $this->getJson('/v1/region', $this->h($reader, ['X-Device-Country' => 'US']))->assertJsonPath('region', 'IR')->assertJsonPath('source', 'ACCOUNT');
    }

    public function test_readers_outside_iran_see_english_titles(): void
    {
        $admin = $this->registerAdmin();
        $persian = $this->publishedBook($admin, 'کتاب فارسی '.self::unique(''), 0, self::samplePdf(2000), 0)['id'];
        $both = $this->publishedBook($admin, 'دو زبانه '.self::unique(''), 0, self::samplePdf(2000), 0)['id'];
        $this->post("/v1/admin/books/{$both}/editions", ['language' => 'en', 'title' => 'Two Languages', 'file' => self::file('en.pdf', self::samplePdf(2100))],
            $this->h($admin, ['Accept' => 'application/json']))->assertOk();

        $abroad = ['X-Device-Country' => 'US'];
        $items = $this->getJson('/v1/books?size=50', $abroad)->json('items');
        $this->assertSame('Two Languages', array_column($items, 'title', 'id')[$both]);
        $this->assertSame('Two Languages', $this->getJson("/v1/books/$both", $abroad)->json('title'));
        // at home, the original title and the usual order
        $this->assertStringStartsWith('دو زبانه', $this->getJson("/v1/books/$both")->json('title'));
        $this->assertContains($persian, array_column($items, 'id'));
    }

    public function test_signing_in_remembers_the_country_the_account_gives_or_the_phones(): void
    {
        $gb = $this->postJson('/v1/auth/oidc', ['provider' => 'testidp', 'idToken' => TestIdentity::idToken(self::unique('s'), null, false, 'test-client', ['locale' => 'en-GB'])])
            ->assertOk()->json('user.id');
        $this->assertSame(['GB', 'ACCOUNT'], array_values((array) DB::table('users')->where('id', $gb)->first(['country', 'country_source'])));

        $fromPhone = $this->postJson('/v1/auth/oidc', ['provider' => 'testidp', 'idToken' => TestIdentity::idToken(self::unique('s'), null, false, 'test-client')], ['X-Device-Country' => 'IR'])
            ->assertOk()->json('user.id');
        $this->assertSame(['IR', 'DEVICE'], array_values((array) DB::table('users')->where('id', $fromPhone)->first(['country', 'country_source'])));

        $this->assertSame('IR', Region::fromClaims(['locale' => 'fa']));
        $this->assertSame('DE', Region::fromClaims(['locale' => 'de_DE']));
        $this->assertSame('CA', Region::fromClaims(['country' => 'ca']));
        $this->assertNull(Region::fromClaims(['locale' => 'en']));
    }

    public function test_store_search_prioritizes_persian_titles_for_all_readers(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        DB::table('users')->where('id', $reader->userId)->update(['phone' => '+989120000154']);
        $persian = $this->publishedBook($admin, 'Regional Zulu Persian', 0, self::samplePdf(2000), 0)['id'];
        $translated = $this->publishedBook($admin, 'Regional Yankee English', 0, self::samplePdf(2000), 0)['id'];
        $english = $this->publishedBook($admin, 'Regional Alpha English', 0, self::samplePdf(2000), 0)['id'];
        DB::table('books')->where('id', $persian)->update(['language' => 'fa']);
        DB::table('books')->whereIn('id', [$translated, $english])->update(['language' => 'en', 'titles' => null]);
        DB::table('books')->where('id', $english)->update(['sort_order' => 1]);
        $this->post("/v1/admin/books/{$translated}/editions", [
            'language' => 'fa', 'title' => 'ترجمهٔ فارسی', 'file' => self::file('fa.pdf', self::samplePdf(2100)),
        ], $this->h($admin, ['Accept' => 'application/json']))->assertOk();

        $headers = ['X-Device-Country' => 'US'];
        $authenticated = $this->h($reader, $headers);
        $this->getJson('/v1/books?q=Regional&size=1&page=2', $authenticated)->assertOk()->assertJsonPath('items.0.id', $english);
        $items = $this->getJson('/v1/books?q=Regional&size=2', $authenticated)->assertOk()->json('items');
        $this->assertEqualsCanonicalizing([$persian, $translated], array_column($items, 'id'));
        $this->assertEqualsCanonicalizing([$persian, $translated],
            array_column($this->getJson('/v1/books?q=Regional&size=2', $headers)->assertOk()->json('items'), 'id'));
        $this->getJson('/v1/books?q=Regional&sort=TITLE&size=1', $authenticated)->assertOk()->assertJsonPath('items.0.id', $english);
    }
}
