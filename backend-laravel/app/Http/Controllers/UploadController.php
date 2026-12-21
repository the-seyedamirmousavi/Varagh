<?php

namespace App\Http\Controllers;

use App\Support\ApiException;
use App\Support\ChunkedUploads;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Big files from the app in pieces: POST /v1/uploads/chunk?upload=<the app's id>&index=&total=&name= with the raw
 * piece as the body. A lost connection costs one piece, not the whole recording: the piece is sent again, and a piece
 * that already arrived is accepted without writing it twice. When all pieces are in, the app sends its form with
 * "file__upload" = the returned token.
 *
 * The token is the app's id mixed with the reader's: nobody else can add to, or use, someone's upload.
 */
class UploadController extends Controller
{
    public function chunk(Request $request): JsonResponse
    {
        $upload = (string) $request->query('upload', '');
        if (! preg_match('/^[A-Za-z0-9-]{16,64}$/', $upload)) {
            throw ApiException::invalid('BAD_CHUNK', 'upload must be the app\'s id of this file (16-64 letters, digits or dashes)');
        }
        $token = substr(hash('sha256', CurrentUser::requireId().':'.$upload), 0, 32);
        $max = max((int) config('varagh.storage.max_audio_bytes'), (int) config('varagh.storage.max_image_bytes', 0));
        $body = $request->getContent(true); // a stream of the raw body, never read into memory as a whole
        try {
            $received = ChunkedUploads::append($token, (int) $request->query('index'), (int) $request->query('total'),
                (string) $request->query('name', 'upload'), $body, $max);
        } catch (ApiException $e) {
            if ($e->errorCode === 'CHUNK_OUT_OF_ORDER') {
                // tell the app where to go on from (e.g. after the app itself was closed halfway)
                return response()->json(['code' => 'CHUNK_OUT_OF_ORDER', 'message' => $e->getMessage(), 'received' => (int) preg_replace('/\D/', '', $e->getMessage()), 'token' => $token], 409);
            }
            throw $e;
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }

        return response()->json(['received' => $received, 'token' => $token]);
    }
}
