<?php

use App\Support\Languages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public $withinTransaction = false;

    public function up(): void { $this->convert(false); }
    public function down(): void { $this->convert(true); }

    private function convert(bool $undo): void
    {
        DB::table('books')->select('id')->whereNotNull('studio_process_signatures')
            ->chunkById(100, function ($chunk) use ($undo) {
                DB::transaction(function () use ($chunk, $undo) {
                    $books = DB::table('books')->whereIn('id', $chunk->pluck('id'))->orderBy('id')
                        ->lockForUpdate()->get(['id','studio_process_signatures']);
                    foreach ($books as $book) {
                        $rows = json_decode($book->studio_process_signatures ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        if (!is_array($rows)) continue;
                        $updated = $rows;
                        foreach ($rows as $key => $row) {
                            if (!is_array($row) || ($row['bookId'] ?? null) !== $book->id
                                || ($row['signature'] ?? null) !== $key || !preg_match('/^[a-f0-9]{64}$/D', $key)
                                || !in_array($row['stage'] ?? null,['BUILD_COVER','BUILD_POSTER'],true)) continue;
                            if ($undo) {
                                $newKey = $row['legacyArtworkSignature'] ?? null;
                                if (!$newKey || isset($updated[$newKey])) continue;
                                unset($row['version'], $row['legacyArtworkSignature']);
                            } else {
                                if (isset($row['version']) || !is_string($row['language'] ?? null)
                                    || Languages::normalize($row['language']) !== $row['language']) continue;
                                $algorithm = $row['algorithm'] ?? '';
                                $name = $row['stage'] === 'BUILD_COVER' ? 'cover' : 'poster';
                                if (preg_match("/^varagh-standard-build-{$name}-v([1-9][0-9]{0,8})$/D", $algorithm, $m)) {
                                    $version = (int)$m[1];
                                } elseif ($name === 'cover' && in_array($algorithm, [
                                    'varagh-java-v2-cover-cover-standard-v1','varagh-java-v2-cover-10000',
                                ],true)) {
                                    $version = 1;
                                } else continue;
                                // Keep the original proof and timestamp, without claiming a fresh render.
                                $row['legacyArtworkSignature'] = $key;
                                $row['version'] = $version;
                                $payload = $row;
                                unset($payload['recordedAt'], $payload['signature']);
                                $secret = (string) config('app.key');
                                if ($secret === '') throw new RuntimeException('APP_KEY required for artwork migration');
                                // MySQL JSON may reorder keys. Reconstruct the original artwork payload before verification.
                                $original = $rows[$key];
                                unset($original['signature'], $original['recordedAt']);
                                $ordered = [];
                                foreach (['bookId','lease','edition','stage','language','algorithm','model','files','studio','provider'] as $field) {
                                    if (array_key_exists($field,$original)) $ordered[$field] = $original[$field];
                                }
                                if (is_array($ordered['files'] ?? null)) ksort($ordered['files']);
                                if (!hash_equals($key,hash_hmac('sha256',json_encode($original,JSON_THROW_ON_ERROR),$secret))
                                    && (count($ordered) !== count($original) ||
                                        !hash_equals($key,hash_hmac('sha256',json_encode($ordered,JSON_THROW_ON_ERROR),$secret)))) continue;
                                $newKey = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $secret);
                            }
                            unset($updated[$key]);
                            $row['signature'] = $newKey;
                            $updated[$newKey] = $row;
                        }
                        if ($updated !== $rows) DB::table('books')->where('id',$book->id)
                            ->update(['studio_process_signatures'=>json_encode($updated,JSON_THROW_ON_ERROR)]);
                    }
                }, 3);
            });
    }
};
