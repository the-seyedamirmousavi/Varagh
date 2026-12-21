<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TranslationReservationController extends Controller
{
    public function claim(Request $request): JsonResponse
    {
        $data = $request->validate([
            'gutenbergId' => ['required', 'integer', 'min:1'],
            'queueId' => ['required', 'uuid'],
            'publicKey' => ['required', 'string', 'max:2048'],
            'title' => ['required', 'string', 'max:1000'],
        ]);
        $publicKey = openssl_pkey_get_public(self::pem($data['publicKey']));
        abort_unless($publicKey && openssl_pkey_get_details($publicKey)['type'] === OPENSSL_KEYTYPE_RSA, 422);
        $claims = DB::table('translation_reservations');
        $claims->insertOrIgnore([
            'gutenberg_id' => $data['gutenbergId'],
            'queue_id' => $data['queueId'],
            'public_key' => $data['publicKey'],
            'title' => $data['title'],
            'created_at' => now(),
        ]);
        $owner = $claims->where('gutenberg_id', $data['gutenbergId'])->first();
        abort_if($owner === null, 503);
        if ($owner->queue_id !== $data['queueId'] || $owner->public_key !== $data['publicKey']) {
            return response()->json(['reserved' => false], 409);
        }
        return response()->json(['reserved' => true, 'queueId' => $owner->queue_id, 'gutenbergId' => (int) $data['gutenbergId']]);
    }

    private static function pem(string $key): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public function upload(Request $request, int $id): JsonResponse
    {
        $raw = $request->getContent();
        $signature = (string) $request->header('X-Studio-Signature');
        $claim = DB::table('translation_reservations')->where('gutenberg_id', $id)->first();
        abort_unless($claim, 404);
        abort_unless(openssl_verify($raw, base64_decode($signature, true) ?: '', self::pem($claim->public_key), OPENSSL_ALGO_SHA256) === 1, 403);
        $data = $request->validate([
            'translationSourceId' => ['required', 'integer', 'in:'.$id],
            'translationModel' => ['required', 'string', 'max:500'],
            'translationSystem' => ['required', 'array'],
            'editions.fa' => ['required', 'array'],
        ]);
        $hash = hash('sha256', $raw);
        return DB::transaction(function () use ($id, $raw, $data, $signature, $hash) {
            $query = DB::table('translation_reservations')->where('gutenberg_id', $id);
            $record = $query->lockForUpdate()->first();
            if ($record->sha256 !== null) {
                abort_unless(hash_equals($record->sha256, $hash), 409);
            } else {
                $path = "translation-queue/$id/$hash.json";
                abort_unless(Storage::disk('local')->put($path, $raw), 503);
                $query->update(['sha256' => $hash, 'artifact_path' => $path, 'signature' => $signature,
                    'model' => $data['translationModel'], 'system_info' => json_encode($data['translationSystem'], JSON_THROW_ON_ERROR),
                    'uploaded_at' => now()]);
            }
            return response()->json(['sha256' => $hash]);
        });
    }
}
