<?php

namespace App\Mcp;

use App\Support\ApiException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A Model Context Protocol server (JSON-RPC 2.0 over "Streamable HTTP", answered as plain JSON, without sessions)
 * so that Claude Code can manage the store in conversation: "for Yalda night make motivational books free for
 * the first 100 people". Methods: initialize, ping, tools/list, tools/call; notifications are accepted silently.
 */
class McpServer
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const INSTRUCTIONS = <<<'TXT'
        Varagh (ورق) is a Persian e-book app. Books are not sold: each is free for everyone (FREE) or for gold members
        only (GOLD). These tools read the store and its numbers, change who may read books, and show gold views.
        To make books gold-only or free: find them with search_books (or a category from list_categories), show the
        titles to the user, and only after they agree call set_book_access. "gold views" are the minutes gold members
        spend on gold content (gold_views). When something fails on the server (an upload, a sign-in), request_log
        shows the newest failed API requests with their reason and the host's PHP upload limits. Answer the user in Persian.
        TXT;

    public function __construct(private readonly VaraghTools $tools)
    {
    }

    /** One JSON-RPC message in, its response out (null for notifications, which get no response). */
    public function handle(mixed $message): ?array
    {
        if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return $this->error($message['id'] ?? null, -32600, 'Invalid Request');
        }
        $isNotification = ! array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled...
        }

        return match ($message['method']) {
            'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'varagh', 'title' => 'Varagh store (free and gold books)', 'version' => '1.2.0'],
                'instructions' => self::INSTRUCTIONS,
            ]),
            'ping' => $this->result($id, new \stdClass()),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitions()]),
            'tools/call' => $this->call($id, $params),
            default => $this->error($id, -32601, 'Method not found: '.$message['method']),
        };
    }

    private function call(mixed $id, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        if (! $this->tools->has($name)) {
            return $this->error($id, -32602, "Unknown tool: {$name}");
        }
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            $out = $this->tools->call($name, $args);

            return $this->result($id, [
                'content' => [['type' => 'text', 'text' => json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                'structuredContent' => $out,
                'isError' => false,
            ]);
        } catch (ApiException|ValidationException $e) {
            // A refusal the model should read and act on (wrong category, end before start...), not a protocol failure.
            return $this->result($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
        } catch (Throwable $e) {
            report($e);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => 'Internal error while running '.$name]], 'isError' => true]);
        }
    }

    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
