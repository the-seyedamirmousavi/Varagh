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
        Varagh (ورق) is a Persian e-book store. These tools manage its discounts and read its numbers.
        To turn a request such as "به مناسبت شب یلدا کتاب‌های انگیزشی رایگان برای ۱۰۰ نفر اول" into a discount:
        1) call store_overview (current Tehran time, categories, running discounts);
        2) map the words to fields: "رایگان" = percent 100, "۵۰ درصد" = percent 50; a category = scope categories + its slug
           (pick it from list_categories; ask the user if unsure); "۱۰۰ نفر اول" = maxRedemptions 100;
           "۱۰۰ نصب اول" = audience first_installs + firstInstalls 100; "تا یک ماه بعد از نصب" = installWindowDays 30;
           dates are Tehran time (Yalda night = 30 Azar = 21 December; use the year of the current date);
        3) call preview_discount and show its Persian summary and book count to the user;
        4) only after the user agrees, call create_discount.
        Answer the user in Persian. This app version has no accounts, so only 100% discounts are usable by readers today.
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
                'serverInfo' => ['name' => 'varagh', 'title' => 'Varagh store (discounts)', 'version' => '1.1.0'],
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
