<?php

namespace App\Services\Media;

/** Cached, screen-sized WebP rendition of an already authorized image. */
final class BookImagePreview
{
    public function make(array $file, int $maxWidth, int $maxHeight): array
    {
        if (! function_exists('imagewebp') || ! preg_match('/^[a-f0-9]{64}$/iD', $file['sha256'] ?? '')) {
            return $file;
        }

        $key = hash('sha256', "webp-v1:{$maxWidth}x{$maxHeight}:{$file['sha256']}");
        $directory = rtrim((string) config('varagh.storage.root'), '/\\').'/.image-previews';
        $preview = $directory.'/'.$key.'.webp';
        if (! is_file($preview) && ! $this->render($file['path'], $preview, $maxWidth, $maxHeight)) {
            return $file;
        }

        return array_replace($file, ['path' => $preview, 'contentType' => 'image/webp', 'sha256' => $key]);
    }

    private function render(string $source, string $preview, int $maxWidth, int $maxHeight): bool
    {
        $size = @getimagesize($source);
        $bytes = @filesize($source);
        if ($size === false || $bytes === false || $bytes > 20_000_000 || $size[0] * $size[1] > 12_000_000) {
            return false;
        }
        $data = @file_get_contents($source);
        $image = $data === false ? false : @imagecreatefromstring($data);
        if ($image === false) {
            return false;
        }

        $scale = min(1, $maxWidth / $size[0], $maxHeight / $size[1]);
        if ($scale < 1) {
            $image = imagescale($image, max(1, (int) round($size[0] * $scale)), max(1, (int) round($size[1] * $scale)));
            if ($image === false) {
                return false;
            }
        }
        if (! imagepalettetotruecolor($image)) {
            return false;
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $directory = dirname($preview);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return false;
        }
        $temporary = @tempnam($directory, 'preview-');
        if ($temporary === false) {
            return false;
        }

        try {
            if (! @imagewebp($image, $temporary, 75)) {
                return false;
            }
            $previewBytes = filesize($temporary);
            if (! $previewBytes || $previewBytes >= $bytes) {
                return false;
            }

            return @rename($temporary, $preview) || is_file($preview);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
