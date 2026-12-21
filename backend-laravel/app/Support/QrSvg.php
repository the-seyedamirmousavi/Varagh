<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Support\Facades\Cache;

/**
 * A QR code as an inline SVG: one path of square modules, dark on transparent (the page puts it on a white
 * tile with a quiet zone). Pure PHP, no image extension needed; the result is cached per text.
 */
final class QrSvg
{
    public static function render(string $text, string $color = '#1E2329'): string
    {
        return Cache::remember('site.qr.v2.'.hash('sha256',$color.'|'.$text), 86400, function () use ($text, $color) {
            $matrix = Encoder::encode($text, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
            $n = $matrix->getWidth();
            $d = '';
            for ($y = 0; $y < $n; $y++) {
                for ($x = 0; $x < $n; $x++) {
                    if ($matrix->get($x, $y) === 1) {
                        $d .= "M{$x} {$y}h1v1h-1z";
                    }
                }
            }

            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$n.' '.$n.'" shape-rendering="crispEdges" role="img" aria-label="QR">'
                .'<path fill="'.e($color).'" d="'.$d.'"/></svg>';
        });
    }
}
