{{-- A bar chart in SVG. $points: [['label' => '…', 'value' => int, 'muted' => bool]]; $format: fn(int) => string --}}
@php
$w = 720; $h = 250; $pad = 40; $n = max(1, count($points));
$max = max(1, max(array_map(fn ($p) => $p['value'], $points ?: [['value' => 0]])));
$slot = ($w - 12) / $n; $bw = max(6, $slot * 0.58);
@endphp
<svg class="chart" viewBox="0 0 {{ $w }} {{ $h }}" role="img" aria-label="{{ $title ?? '' }}">
<defs><linearGradient id="g{{ $id }}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="{{ $from ?? '#B8A6FF' }}"/><stop offset="1" stop-color="{{ $to ?? '#6C4BF4' }}"/></linearGradient></defs>
@foreach([0.25, 0.5, 0.75, 1] as $f)
<line x1="0" x2="{{ $w }}" y1="{{ $h - $pad - ($h - $pad - 14) * $f }}" y2="{{ $h - $pad - ($h - $pad - 14) * $f }}" stroke="currentColor" stroke-opacity=".08"/>
@endforeach
@foreach($points as $i => $p)
@php($bh = ($h - $pad - 14) * $p['value'] / $max)
@php($x = $w - 6 - $slot * ($i + 1) + ($slot - $bw) / 2)
<rect x="{{ round($x, 1) }}" y="{{ round($h - $pad - $bh, 1) }}" width="{{ round($bw, 1) }}" height="{{ round(max($bh, $p['value'] > 0 ? 2 : 0), 1) }}" rx="6"
fill="url(#g{{ $id }})" fill-opacity="{{ ($p['muted'] ?? false) ? '.45' : '1' }}"><title>{{ $p['label'] }}: {{ $format($p['value']) }}</title></rect>
@if($n <= 6 || ($n - 1 - $i) % ($n > 12 ? 5 : 2) === 0)
<text x="{{ round($x + $bw / 2, 1) }}" y="{{ $h - 10 }}" text-anchor="middle" font-size="19" fill="currentColor" fill-opacity=".55">{{ $p['label'] }}</text>
@endif
@endforeach
<text x="{{ $w - 4 }}" y="16" text-anchor="end" font-size="17" fill="currentColor" fill-opacity=".55">{{ $format($max) }}</text>
</svg>
