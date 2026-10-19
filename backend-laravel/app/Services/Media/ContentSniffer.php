<?php

namespace App\Services\Media;

/**
 * Identifies uploads by their magic bytes. The client-declared Content-Type and file name are never
 * trusted; the stored content type always comes from here.
 */
final class ContentSniffer
{
    public const MIME = [
        'PDF' => 'application/pdf',
        'MP3' => 'audio/mpeg',
        'AAC' => 'audio/aac',
        'M4A' => 'audio/mp4',
        'OGG' => 'audio/ogg',
        'FLAC' => 'audio/flac',
        'WAV' => 'audio/wav',
        'JPEG' => 'image/jpeg',
        'PNG' => 'image/png',
        'WEBP' => 'image/webp',
    ];

    public const AUDIO = ['MP3', 'AAC', 'M4A', 'OGG', 'FLAC', 'WAV'];

    public const IMAGE = ['JPEG', 'PNG', 'WEBP'];

    /** @return string|null one of the MIME keys */
    public static function sniff(string $head): ?string
    {
        $n = strlen($head);
        if ($n < 4) {
            return null;
        }
        $pdfAt = strpos(substr($head, 0, 1024), '%PDF-');
        if ($pdfAt !== false && $pdfAt < 1024) {
            return 'PDF';
        }
        $b = static fn (int $i): int => ord($head[$i]);
        if ($b(0) === 0xFF && $b(1) === 0xD8 && $b(2) === 0xFF) {
            return 'JPEG';
        }
        if ($n >= 8 && substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") {
            return 'PNG';
        }
        if ($n >= 12 && substr($head, 0, 4) === 'RIFF') {
            if (substr($head, 8, 4) === 'WEBP') {
                return 'WEBP';
            }
            if (substr($head, 8, 4) === 'WAVE') {
                return 'WAV';
            }
        }
        if (substr($head, 0, 4) === 'OggS') {
            return 'OGG';
        }
        if (substr($head, 0, 4) === 'fLaC') {
            return 'FLAC';
        }
        if ($n >= 8 && substr($head, 4, 4) === 'ftyp') {
            return 'M4A';
        }
        if (substr($head, 0, 3) === 'ID3') {
            return 'MP3';
        }
        if ($b(0) === 0xFF && ($b(1) & 0xE0) === 0xE0) {
            $layer = ($b(1) >> 1) & 0x03;
            $version = ($b(1) >> 3) & 0x03;
            if ($layer === 0 && ($b(1) & 0xF0) === 0xF0) {
                return 'AAC'; // ADTS
            }
            if ($layer !== 0 && $version !== 1) {
                return 'MP3'; // raw MPEG audio frame
            }
        }

        return null;
    }
}
