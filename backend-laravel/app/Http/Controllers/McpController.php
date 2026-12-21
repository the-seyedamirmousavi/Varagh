<?php

namespace App\Http\Controllers;

use App\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** POST /v1/mcp: the MCP endpoint for Claude (developer token required; origins: McpOrigin). No server-sent events. */
class McpController extends Controller
{
    public function handle(Request $request, McpServer $server): JsonResponse|Response
    {
        $body = json_decode($request->getContent(), true);
        if ($body === null && json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }
        if (is_array($body) && array_is_list($body)) { // a batch, from older clients
            $out = array_values(array_filter(array_map(fn ($m) => $server->handle($m), $body)));

            return $out === [] ? response()->noContent(202) : response()->json($out);
        }
        $out = $server->handle($body);

        return $out === null ? response()->noContent(202) : response()->json($out, 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** No event stream is offered (spec: answer GET with 405). */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }
}
