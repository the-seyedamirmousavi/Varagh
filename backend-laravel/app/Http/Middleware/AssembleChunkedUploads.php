<?php

namespace App\Http\Middleware;

use App\Support\ChunkedUploads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns "<field>__upload" tokens (files sent in pieces, see [ChunkedUploads]) back into ordinary uploaded files
 * under "<field>", so controllers, validation and services see a normal upload. The joined files are deleted once
 * the response is sent (the services have copied them into storage by then).
 */
class AssembleChunkedUploads
{
    /** @var list<string> */
    private array $used = [];

    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->request->all() as $key => $value) {
            if (! is_string($key) || ! str_ends_with($key, '__upload')) {
                continue;
            }
            $field = substr($key, 0, -strlen('__upload'));
            if (is_array($value)) {
                $files = [];
                foreach ($value as $i => $token) {
                    if (($file = ChunkedUploads::file($token)) !== null) {
                        $files[$i] = $file;
                        $this->used[] = $token;
                    }
                }
                if ($files !== []) {
                    $request->files->set($field, $files);
                }
            } elseif (($file = ChunkedUploads::file($value)) !== null) {
                $request->files->set($field, $file);
                $this->used[] = $value;
            }
            $request->request->remove($key);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        foreach ($this->used as $token) {
            ChunkedUploads::discard($token);
        }
    }
}
