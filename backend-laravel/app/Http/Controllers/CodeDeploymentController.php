<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

final class CodeDeploymentController
{
    public function __invoke(Request $request): JsonResponse
    {
        $publicKey = storage_path('app/deploy-public.pem');
        abort_unless(is_file($publicKey), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > 8 * 1024 * 1024, 413);
        $signature = base64_decode((string) $request->header('X-Deploy-Signature'), true);
        abort_unless($signature !== false && openssl_verify($body, $signature, File::get($publicKey), OPENSSL_ALGO_SHA256) === 1, 403);
        $data = $request->validate([
            'issuedAt' => ['required', 'integer'],
            'nonce' => ['required', 'uuid'],
            'files' => ['required', 'array', 'min:1', 'max:100'],
            'files.*.path' => ['required', 'string', 'distinct', 'max:240'],
            'files.*.content' => ['required', 'string'],
        ]);
        abort_if(abs(time() - $data['issuedAt']) > 300, 403);

        return Cache::store('file')->lock('varagh-code-deployment', 300)->block(5, function () use ($data) {
            abort_unless(Cache::store('file')->add('deploy:'.$data['nonce'], true, 601), 409);
            $files = [];
            foreach ($data['files'] as $entry) {
                $relative = $entry['path'];
                abort_unless(preg_match('~\A(?:app|routes|database/migrations)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php\z~D', $relative), 422);
                abort_if($relative === 'app/Http/Controllers/CodeDeploymentController.php', 422);

                $target = base_path($relative);
                // Reject symlinks anywhere below the application root.
                for ($path = $target; $path !== base_path(); $path = dirname($path)) {
                    abort_if(is_link($path), 422);
                }
                abort_if(file_exists($target) && !is_file($target), 422);
                $content = base64_decode($entry['content'], true);
                abort_unless($content !== false && str_starts_with($content, '<?php'), 422);
                try {
                    token_get_all($content, TOKEN_PARSE);
                } catch (\ParseError) {
                    abort(422, 'Invalid PHP in '.$relative);
                }
                $files[$target] = $content;
            }

            $previous = [];
            try {
                foreach ($files as $target => $content) {
                    File::ensureDirectoryExists(dirname($target));
                    $previous[$target] = is_file($target) ? File::get($target) : null;
                    $this->replace($target, $content);
                }
                $routeCache = app()->getCachedRoutesPath();
                if (is_file($routeCache) && !unlink($routeCache)) {
                    throw new \RuntimeException('Could not clear route cache');
                }
            } catch (\Throwable $error) {
                foreach (array_reverse($previous, true) as $target => $content) {
                    if ($content === null) {
                        if (is_file($target)) {
                            unlink($target);
                        }
                    } else {
                        $this->replace($target, $content);
                    }
                }
                throw $error;
            }

            return response()->json(['updated' => count($files)]);
        });
    }

    private function replace(string $target, string $content): void
    {
        File::replace($target, $content);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($target, true);
        }
    }
}
