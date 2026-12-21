<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use App\Services\Developer\DeveloperTokenService;
use Tests\TestCase;

/** The developer's MCP server: tokens from the panel, the protocol, and the store's books (free or gold) in conversation. */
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
        $this->assertStringContainsString('set_book_access', $init['instructions']);
        $this->assertSame('2025-06-18', $this->rpc($token, 'initialize', ['protocolVersion' => '1999-01-01'])->json('result.protocolVersion'));

        $this->rpc($token, 'notifications/initialized', [], null)->assertStatus(202);
        $this->rpc($token, 'ping')->assertOk()->assertJsonPath('id', 1);
        $names = array_column($this->rpc($token, 'tools/list')->json('result.tools'), 'name');
        $this->assertSame(['create_ai_profile', 'configure_ai_profile', 'ai_profile_action', 'store_overview', 'list_categories', 'search_books', 'set_book_access', 'gold_views', 'usage_summary', 'request_log'], $names);
        $this->assertSame(-32601, $this->rpc($token, 'nonsense/method')->json('error.code'));
        $this->assertSame(-32602, $this->rpc($token, 'tools/call', ['name' => 'no_such_tool'])->json('error.code'));
        $this->get('/v1/mcp', ['Authorization' => "Bearer $token"])->assertStatus(405);
        $this->postJson('/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => "Bearer $token", 'Origin' => 'https://evil.example'])->assertForbidden();
    }

    public function test_claude_in_the_browser_and_desktop_may_connect_and_others_may_not(): void
    {
        [, $token] = $this->token();
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        foreach (['https://claude.ai', 'https://www.claude.ai', 'https://claude.com', 'http://localhost:6274'] as $origin) {
            $this->postJson('/v1/mcp', $ping, ['Authorization' => "Bearer $token", 'Origin' => $origin])
                ->assertOk()->assertHeader('Access-Control-Allow-Origin', $origin);
        }
        // the browser asks first, without the token
        $this->call('OPTIONS', '/v1/mcp', [], [], [], ['HTTP_ORIGIN' => 'https://claude.ai', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'https://claude.ai')
            ->assertHeader('Access-Control-Allow-Headers');
        $this->call('OPTIONS', '/v1/mcp', [], [], [], ['HTTP_ORIGIN' => 'https://claude.ai.evil.example'])->assertForbidden();
        $this->postJson('/v1/mcp', $ping, ['Authorization' => "Bearer $token", 'Origin' => 'https://notclaude.ai'])->assertForbidden();

        // more sites from the configuration, or any
        config(['varagh.mcp.origins' => ['*.my-tools.dev']]);
        $this->postJson('/v1/mcp', $ping, ['Authorization' => "Bearer $token", 'Origin' => 'https://inspector.my-tools.dev'])->assertOk();
        $this->postJson('/v1/mcp', $ping, ['Authorization' => "Bearer $token", 'Origin' => 'https://claude.ai'])->assertForbidden();
        config(['varagh.mcp.origins' => ['*']]);
        $this->postJson('/v1/mcp', $ping, ['Authorization' => "Bearer $token", 'Origin' => 'https://anything.example'])->assertOk();
    }

    public function test_the_token_may_come_in_the_address(): void
    {
        [, $token] = $this->token();
        $ping = ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping'];
        $this->postJson('/v1/mcp?token='.urlencode($token), $ping, ['Origin' => 'https://claude.ai'])->assertOk()->assertJsonPath('id', 7);
        $tools = $this->postJson("/v1/mcp?token=$token", ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->json('result.tools');
        $this->assertNotEmpty($tools);
        $this->postJson('/v1/mcp?token=vrg_wrong', $ping)->assertUnauthorized();
        $this->postJson('/v1/mcp?token=', $ping)->assertUnauthorized();
        // a header wins over the address
        $this->postJson("/v1/mcp?token=$token", $ping, ['Authorization' => 'Bearer vrg_wrong'])->assertUnauthorized();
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

    public function test_motivational_books_become_gold_in_conversation_and_their_gold_views_are_read(): void
    {
        [$admin, $token] = $this->token();
        $this->postJson('/v1/admin/categories', ['slug' => 'motivational', 'nameFa' => 'انگیزشی', 'nameEn' => 'Motivational'], $this->h($admin))->assertCreated();
        $book = $this->publishedBook($admin, self::unique('Habits'), 'FREE', self::samplePdf(2048), 0)['id'];
        $b = $this->getJson("/v1/admin/books/$book", $this->h($admin))->json();
        $this->putJson("/v1/admin/books/$book", ['title' => $b['title'], 'access' => 'FREE', 'categories' => ['motivational']], $this->h($admin))->assertOk();

        $overview = $this->tool($token, 'store_overview')['structuredContent'];
        $this->assertContains('motivational', array_column($overview['categories'], 'slug'));
        $this->assertSame(0, $overview['books']['gold']);
        $found = $this->tool($token, 'search_books', ['category' => 'motivational', 'access' => 'free'])['structuredContent']['books'];
        $this->assertSame([$book, 'FREE'], [$found[0]['id'], $found[0]['access']]);
        $this->assertSame([], $this->tool($token, 'search_books', ['category' => 'motivational', 'access' => 'gold'])['structuredContent']['books']);

        $changed = $this->tool($token, 'set_book_access', ['bookIds' => [$book], 'access' => 'GOLD'])['structuredContent']['changed'];
        $this->assertSame('GOLD', $changed[0]['access']);
        $this->assertSame('GOLD', Book::find($book)->access);

        // a gold member reads it: a gold view the tool reports
        $member = $this->register();
        app(\App\Services\Commerce\PremiumService::class)->grant($admin->userId, null, $member->userId, 30, null);
        $start = \Carbon\Carbon::now()->subMinutes(20)->getTimestampMs();
        $this->postJson('/v1/sessions', [['bookId' => $book, 'startedAt' => $start, 'endedAt' => $start + 12 * 60_000, 'pagesRead' => 5]], $this->h($member))->assertNoContent();
        $views = $this->tool($token, 'gold_views')['structuredContent']['titles'];
        $this->assertSame([$book, 'book', 12, 1], [$views[0]['id'], $views[0]['type'], $views[0]['goldMinutes'], $views[0]['goldReaders']]);
        $this->assertSame([], $this->tool($token, 'gold_views', ['month' => '2020-01'])['structuredContent']['titles']);
        $this->assertArrayHasKey('readingMinutes', $this->tool($token, 'usage_summary', ['days' => 7])['structuredContent']);

        // a refusal comes back as a tool error the model can read and fix, not as a protocol failure
        $bad = $this->tool($token, 'set_book_access', ['bookIds' => [$book], 'access' => 'PAID']);
        $this->assertTrue($bad['isError']);
        $this->assertStringContainsString('FREE or GOLD', $bad['content'][0]['text']);
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('audit_log')->where('action', 'BOOKS_ACCESS_SET')->count());
    }

    public function test_the_panel_makes_tokens_shows_them_once_with_the_claude_code_command_and_revokes_them(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get('/admin/developer')->assertOk()->assertSee('هنوز توکنی نساخته‌اید')->assertSee('claude mcp add --transport http varagh', false)->assertSee('/v1/mcp?token=YOUR_TOKEN', false);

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

    public function test_the_request_log_tells_why_a_request_failed(): void
    {
        [, $token] = $this->token();
        $this->getJson('/v1/books/no-such-book')->assertNotFound();
        $this->getJson('/v1/config')->assertOk();
        $log = $this->tool($token, 'request_log', ['path' => 'books']);
        $this->assertArrayHasKey('upload_max_filesize', $log['structuredContent']['php'] ?? json_decode($log['content'][0]['text'], true)['php']);
        $requests = $log['structuredContent']['requests'] ?? json_decode($log['content'][0]['text'], true)['requests'];
        $this->assertSame('GET /v1/books/no-such-book', $requests[0]['request']);
        $this->assertSame(404, $requests[0]['status']);
        $this->assertNotEmpty($requests[0]['error']);
        // errors only by default; the tool's own calls are left out
        $all = $this->tool($token, 'request_log', ['errorsOnly' => false]);
        $paths = array_column($all['structuredContent']['requests'] ?? json_decode($all['content'][0]['text'], true)['requests'], 'request');
        $this->assertContains('GET /v1/config', $paths);
        $this->assertNotContains('POST /v1/mcp', $paths);
    }
}
