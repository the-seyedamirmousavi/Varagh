{{-- Lines over time in SVG, right to left (the newest at the left edge, as Persian reads). $series: [['name', 'color', 'values' => [int]]]; $labels: [string] --}}
@php
$w = 720; $h = 250; $pad = 40; $n = max(2, count($labels));
$max = max(1, ...array_map(fn ($s) => max($s['values'] ?: [0]), $series));
$x = fn ($i) => round($w - 8 - ($w - 16) * $i / ($n - 1), 1);
$y = fn ($v) => round($h - $pad - ($h - $pad - 14) * $v / $max, 1);
@endphp
<svg class="chart" viewBox="0 0 {{ $w }} {{ $h }}" role="img" aria-label="{{ $title ?? '' }}">
@foreach([0.25, 0.5, 0.75, 1] as $f)
<line x1="0" x2="{{ $w }}" y1="{{ $h - $pad - ($h - $pad - 14) * $f }}" y2="{{ $h - $pad - ($h - $pad - 14) * $f }}" stroke="currentColor" stroke-opacity=".08"/>
@endforeach
@foreach($series as $k => $s)
@php($pts = collect($s['values'])->map(fn ($v, $i) => $x($i).','.$y($v))->implode(' '))
@if($k === 0)<polygon points="{{ $x(0) }},{{ $h - $pad }} {{ $pts }} {{ $x(count($s['values']) - 1) }},{{ $h - $pad }}" fill="{{ $s['color'] }}" fill-opacity=".12"/>@endif
<polyline points="{{ $pts }}" fill="none" stroke="{{ $s['color'] }}" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>
@endforeach
@foreach($labels as $i => $l)
@if((count($labels) - 1 - $i) % (count($labels) > 12 ? 5 : 2) === 0)
<text x="{{ $x($i) }}" y="{{ $h - 10 }}" text-anchor="middle" font-size="19" fill="currentColor" fill-opacity=".55">{{ $l }}</text>
@endif
@endforeach
<text x="{{ $w - 4 }}" y="16" text-anchor="end" font-size="17" fill="currentColor" fill-opacity=".55">{{ \App\Support\Fa::num($max) }}</text>
</svg>
<div class="legend">@foreach($series as $s)<span><i style="background:{{ $s['color'] }}"></i>{{ $s['name'] }}</span>@endforeach</div>
