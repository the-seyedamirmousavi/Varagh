<?php

namespace App\Services\Media;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Streaming responses. Symfony's BinaryFileResponse answers HTTP Range requests itself (206 +
 * Content-Range, 416 for unsatisfiable ranges, Accept-Ranges: bytes) and honours If-Range with the
 * ETag, reading straight from the file so large files are never loaded into memory.
 */
final class RangeFileResponse
{
    /**
     * Symfony ignores a range that starts past the end of the file and answers 200 with the whole body;
     * the contract (and every media player) expects 416 with a "bytes star/size" Content-Range.
     */
    public static function unsatisfiable(Request $request, string $path): ?Response
    {
        $header = (string) $request->header('Range', '');
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        $size = (int) filesize($path);
        $bad = $m[1] === '' ? (int) $m[2] === 0 : (int) $m[1] >= $size;

        return $bad ? new Response('', 416, ['Content-Range' => 'bytes */'.$size]) : null;
    }

    /** Private content: only the signed-in owner's client may cache it, and must revalidate. */
    public static function privateFile(string $path, string $contentType, string $sha256, ?string $filename): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ], false, null, false, false);
        $response->setEtag($sha256);
        $response->headers->set('Cache-Control', 'private, no-cache, no-transform');
        if ($filename !== null) {
            $response->headers->set('Content-Disposition',
                $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename, 'book.pdf'));
        }

        return $response;
    }

    /** Covers of store books are public and cacheable; the URL carries a version, so cache hard. */
    public static function publicImage(string $path, string $contentType, string $sha256): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ], true, null, false, false);
        $response->setEtag($sha256);
        $response->headers->set('Cache-Control', 'public, max-age=604800');

        return $response;
    }
}
