<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class AndroidReleaseController
{
    private static function directory(): string
    {
        return storage_path('app/android-releases');
    }

    public static function current(): ?array
    {
        $file = self::directory().'/current.json';
        return is_file($file) ? json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function info()
    {
        return response()->json([
            'release' => self::current(),
            'downloadUrl' => route('site.download.apk'),
        ])->header('Cache-Control', 'no-store');
    }

    public function download()
    {
        $r = self::current();
        abort_unless($r, 404);
        return response()->download(self::directory().'/'.$r['sha256'].'.apk', 'Varagh-'.$r['version'].'.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function publish(Request $request)
    {
        $data = $request->validate([
            'apk' => 'required|file|max:65536',
            'code' => 'required|integer|min:1|max:2100000000',
            'version' => ['required', 'regex:/\A[0-9]+(?:\.[0-9]+){1,3}\z/', 'max:40'],
        ]);
        $file = $request->file('apk');
        $hash = hash_file('sha256', $file->getRealPath());
        $code = (int) $data['code'];
        $version = $data['version'];
        $signature = base64_decode((string) $request->header('X-Apk-Signature'), true);
        abort_unless($signature && openssl_verify("varagh-apk:$code:$version:$hash", $signature,
            File::get(storage_path('app/deploy-public.pem')), OPENSSL_ALGO_SHA256) === 1, 403);

        $dir = self::directory();
        File::ensureDirectoryExists($dir);
        $lock = fopen($dir.'/publish.lock', 'c');
        try {
            abort_unless(flock($lock, LOCK_EX), 503);
            $current = self::current();
            if ($current && $current['sha256'] === $hash && $current['code'] === $code) {
                return response()->json($current);
            }
            abort_if($current && $current['code'] >= $code, 409);
            $release = ['code'=>$code, 'version'=>$version, 'sha256'=>$hash,
                'bytes'=>$file->getSize(), 'publishedAt'=>now()->toIso8601String()];
            $file->move($dir, $hash.'.apk');
            abort_unless(hash_file('sha256', "$dir/$hash.apk") === $hash, 500);
            File::replace($dir.'/current.json', json_encode($release, JSON_THROW_ON_ERROR));
            return response()->json($release);
        } finally {
            fclose($lock);
        }
    }
}
