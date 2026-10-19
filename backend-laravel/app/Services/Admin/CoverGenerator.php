<?php

namespace App\Services\Admin;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Makes a book cover when nobody supplies one: a dark colour gradient with soft translucent circles ("bokeh"),
 * different for every seed (the book's id) so a shelf of generated covers does not look uniform. Pure PHP (no GD
 * or Imagick needed on the server): the picture is computed pixel by pixel and written as a PNG.
 */
final class CoverGenerator
{
    public const WIDTH = 360;

    public const HEIGHT = 540;

    /** PNG bytes for [$seed]; the same seed always gives the same picture. */
    public static function png(string $seed): string
    {
        $rng = new Randomizer(new Mt19937(crc32($seed)));
        $w = self::WIDTH;
        $h = self::HEIGHT;

        $hue = $rng->getInt(0, 359);
        $sat = $rng->getInt(32, 52) / 100;
        $top = self::hsl($hue, $sat, $rng->getInt(26, 36) / 100);
        $bottom = self::hsl(($hue + $rng->getInt(10, 40)) % 360, min(0.6, $sat + 0.08), $rng->getInt(7, 12) / 100);
        $glow = self::hsl(($hue + $rng->getInt(-25, 25) + 360) % 360, 0.55, 0.78);

        $circles = [];
        for ($i = $rng->getInt(6, 11), $n = 0; $n < $i; $n++) {
            $r = $rng->getInt(28, 120);
            $circles[] = [
                'x' => $rng->getInt(0, $w), 'y' => $rng->getInt((int) ($h * 0.05), $h), 'r' => $r,
                'a' => $rng->getInt(10, 34) / 100, 'ring' => $rng->getInt(8, 22) / 100,
            ];
        }

        $raw = '';
        for ($y = 0; $y < $h; $y++) {
            $t = $y / ($h - 1);
            $near = array_filter($circles, fn ($c) => abs($y - $c['y']) <= $c['r']);
            $row = [];
            for ($x = 0; $x < $w; $x++) {
                $shade = $t + ($x / $w - 0.5) * 0.12; // a slight diagonal so the gradient is not a flat ramp
                $shade = min(1.0, max(0.0, $shade));
                $px = [
                    $top[0] + ($bottom[0] - $top[0]) * $shade,
                    $top[1] + ($bottom[1] - $top[1]) * $shade,
                    $top[2] + ($bottom[2] - $top[2]) * $shade,
                ];
                foreach ($near as $c) {
                    $d = sqrt(($x - $c['x']) ** 2 + ($y - $c['y']) ** 2) / $c['r'];
                    if ($d >= 1.0) {
                        continue;
                    }
                    $a = $c['a'] * (1 - self::smooth(0.55, 1.0, $d)) + $c['ring'] * exp(-((($d - 0.9) / 0.05) ** 2));
                    for ($k = 0; $k < 3; $k++) {
                        $px[$k] += ($glow[$k] - $px[$k]) * $a;
                    }
                }
                $row[] = (int) round($px[0]);
                $row[] = (int) round($px[1]);
                $row[] = (int) round($px[2]);
            }
            // PNG "Sub" filter: each byte minus the one a pixel to the left. Smooth pictures compress far better.
            $filtered = [1];
            foreach ($row as $i => $v) {
                $filtered[] = ($v - ($i >= 3 ? $row[$i - 3] : 0)) & 0xFF;
            }
            $raw .= pack('C*', ...$filtered);
        }

        return "\x89PNG\r\n\x1a\n"
            .self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
            .self::chunk('IDAT', gzcompress($raw, 6))
            .self::chunk('IEND', '');
    }

    private static function smooth(float $edge0, float $edge1, float $x): float
    {
        $t = min(1.0, max(0.0, ($x - $edge0) / ($edge1 - $edge0)));

        return $t * $t * (3 - 2 * $t);
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /** @return array{float, float, float} RGB 0-255 */
    private static function hsl(int $h, float $s, float $l): array
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (intdiv($h, 60) % 6) {
            0 => [$c, $x, 0], 1 => [$x, $c, 0], 2 => [0, $c, $x], 3 => [0, $x, $c], 4 => [$x, 0, $c], default => [$c, 0, $x],
        };

        return [($r + $m) * 255, ($g + $m) * 255, ($b + $m) * 255];
    }
}
