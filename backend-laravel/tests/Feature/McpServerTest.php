<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Models\User;
use App\Services\Developer\DeveloperTokenService;
use Tests\TestCase;

/** The developer's MCP server: tokens from the panel, the protocol, and discounts made in conversation. */
class McpServerTest extends TestCase
{
    private function token(): array
    {
        $admin = $this->registerAdmin();

        return [$admin, app(DeveloperTokenService::class)->create($admin->userId, 'laptop', null)['token']];
    }

    private function rpc(string $token, string $method, array $params = [], int|string|null $id = 1)
    {
        $body = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params] + ($id === null ? [] : ['id' => $id]);

        return $this->postJson('/v1/mcp', $body, ['Authorization' => "Bearer $token", 'Accept' => 'application/json, text/event-stream']);
    }

    private function tool(string $token, string $name, array $args = [])
    {
        return $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
    }

    public function test_handshake_tool_list_and_protocol_details(): void
    {
        [, $token] = $this->token();
        $init = $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'claude-code', 'version' => '2']])
            ->assertOk()->json('result');
        $this->assertSame('2025-06-18', $init['protocolVersion']);
        $this->assertSame('varagh', $init['serverInfo']['name']);
        $this->assertArrayHasKey('tools', $init['capabilities']);
        $this->assertStringContainsString('preview_discount', $init['instructions']);
        $this->assertSame('2025-06-18', $this->rpc($token, 'initialize', ['protocolVersion' => '1999-01-01'])->json('result.protocolVersion'));

        $this->rpc($token, 'notifications/initialized', [], null)->assertStatus(202);
        $this->rpc($token, 'ping')->assertOk()->assertJsonPath('id', 1);
        $names = array_column($this->rpc($token, 'tools/list')->json('result.tools'), 'name');
        foreach (['store_overview', 'preview_discount', 'create_discount', 'set_discount_active', 'discount_uses', 'usage_summary'] as $n) {
            $this->assertContains($n, $names);
        }
        $this->assertSame(-32601, $this->rpc($token, 'nonsense/method')->json('error.code'));
        $this->assertSame(-32602, $this->rpc($token, 'tools/call', ['name' => 'no_such_tool'])->json('error.code'));
        $this->get('/v1/mcp', ['Authorization' => "Bearer $token"])->assertStatus(405);
        $this->postJson('/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => "Bearer $token", 'Origin' => 'https://evil.example'])->assertForbidden();
    }

    public function test_only_valid_developer_tokens_of_enabled_admins_get_in(): void
    {
        [$admin, $token] = $this->token();
        $this->postJson('/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertUnauthorized();
        $this->rpc('vrg_wrong', 'ping')->assertUnauthorized();
        $this->rpc($admin->accessToken, 'ping')->assertUnauthorized(); // an app login is not a developer token
        $this->rpc($token, 'ping')->assertOk();

        User::whereKey($admin->userId)->update(['roles' => 'USER']);
        $this->rpc($token, 'ping')->assertUnauthorized();
        User::whereKey($admin->userId)->update(['roles' => 'USER,ADMIN']);
        $this->rpc($token, 'ping')->assertOk();

        $id = \App\Models\DeveloperToken::first()->id;
        app(DeveloperTokenService::class)->revoke($admin->userId, $id);
        $this->rpc($token, 'ping')->assertUnauthorized();
    }

    public function test_a_yalda_discount_is_previewed_then_created_in_conversation(): void
    {
        [$admin, $token] = $this->token();
        $this->postJson('/v1/admin/categories', ['slug' => 'motivational', 'nameFa' => 'انگیزشی', 'nameEn' => 'Motivational'], $this->h($admin))->assertCreated();
        $book = $this->publishedBook($admin, self::unique('Habits'), 90000, self::samplePdf(2048), 0)['id'];
        $b = $this->getJson("/v1/admin/books/$book", $this->h($admin))->json();
        $this->putJson("/v1/admin/books/$book", ['title' => $b['title'], 'priceAmount' => 90000, 'priceCurrency' => 'IRR', 'categories' => ['motivational']], $this->h($admin))->assertOk();

        $overview = $this->tool($token, 'store_overview')['structuredContent'];
        $this->assertContains('motivational', array_column($overview['categories'], 'slug'));
        $found = $this->tool($token, 'search_books', ['category' => 'motivational', 'priced' => 'paid'])['structuredContent']['books'];
        $this->assertSame($book, $found[0]['id']);

        $spec = ['name' => 'تخفیف شب یلدا', 'occasion' => 'شب یلدا', 'percent' => 100, 'scope' => 'categories', 'categories' => ['motivational'],
            'maxRedemptions' => 100, 'startsAt' => '2026-12-21 18:00', 'endsAt' => '2026-12-22'];
        $preview = $this->tool($token, 'preview_discount', $spec);
        $this->assertFalse($preview['isError']);
        $this->assertStringContainsString('انگیزشی', $preview['structuredContent']['summary']);
        $this->assertSame(1, $preview['structuredContent']['books']['count']);
        $this->assertSame(0, Discount::count());

        $created = $this->tool($token, 'create_discount', $spec)['structuredContent']['created'];
        $this->assertSame('MCP', Discount::find($created['id'])->created_via);
        $this->assertSame('SCHEDULED', $created['status']);
        $this->assertStringContainsString('«انگیزشی»', $created['summary'], 'the stored discount names its category, not raw JSON');

        $this->assertSame(50, $this->tool($token, 'update_discount', ['id' => $created['id'], 'percent' => 50])['structuredContent']['updated']['percent']);
        $this->assertFalse($this->tool($token, 'set_discount_active', ['id' => $created['id'], 'active' => false])['structuredContent']['discount']['active']);
        $this->assertCount(1, $this->tool($token, 'list_discounts')['structuredContent']['discounts']);
        $this->assertSame([], $this->tool($token, 'discount_uses', ['id' => $created['id']])['structuredContent']['uses']);
        $this->assertArrayHasKey('readingMinutes', $this->tool($token, 'usage_summary', ['days' => 7])['structuredContent']);

        // a refusal comes back as a tool error the model can read and fix, not as a protocol failure
        $bad = $this->tool($token, 'create_discount', ['name' => 'x', 'percent' => 50, 'scope' => 'categories', 'categories' => ['motivation']]);
        $this->assertTrue($bad['isError']);
        $this->assertStringContainsString('motivation', $bad['content'][0]['text']);

        $this->tool($token, 'delete_discount', ['id' => $created['id']]);
        $this->assertSame(0, Discount::count());
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('audit_log')->where('action', 'DISCOUNT_CREATED')->where('details', 'like', '%via=MCP%')->count());
    }

    public function test_the_panel_makes_tokens_shows_them_once_with_the_claude_code_command_and_revokes_them(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get('/admin/developer')->assertOk()->assertSee('هنوز توکنی نساخته‌اید')->assertSee('claude mcp add --transport http varagh', false);

        $this->post('/admin/developer/tokens', ['name' => 'my laptop', 'days' => 90])->assertRedirect(route('panel.developer'));
        $page = $this->get('/admin/developer')->assertOk()->assertSee('توکن تازهٔ شما');
        preg_match('/vrg_[A-Za-z0-9]{40}/', $page->getContent(), $m);
        $this->assertNotEmpty($m, 'the token is on the page once');
        $this->assertStringContainsString('Authorization: Bearer '.$m[0], html_entity_decode($page->getContent()));
        $this->get('/admin/developer')->assertOk()->assertDontSee($m[0]); // never again
        $this->rpc($m[0], 'ping')->assertOk();

        $id = \App\Models\DeveloperToken::first()->id;
        $this->post("/admin/developer/tokens/$id/revoke")->assertSessionHas('ok');
        $this->rpc($m[0], 'ping')->assertUnauthorized();
        $this->get('/admin/developer')->assertOk()->assertSee('باطل‌شده');
    }
}
