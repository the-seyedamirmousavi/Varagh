{{-- Vertical bar chart. $points: list of ['label' => 'YYYY-MM-DD', 'value' => int]; $title: tooltip noun --}}
@php($max = max(1, ...array_map(fn ($p) => (int) $p['value'], $points ?: [['value' => 0]])))
@php($step = max(1, (int) ceil(count($points) / 8)))
<div class="bars" role="img" aria-label="{{ $title ?? '' }}">
@foreach($points as $i => $p)
<div class="col" title="{{ $p['label'] }} — {{ $p['value'] }} {{ $title ?? '' }}">
<div class="val">{{ $p['value'] > 0 ? $p['value'] : '' }}</div>
<div class="bar" style="height:{{ max(2, round($p['value'] / $max * 100)) }}%;{{ $p['value'] === 0 ? 'opacity:.25' : '' }}"></div>
<div class="lab">{{ $i % $step === 0 || $i === count($points) - 1 ? substr($p['label'], 5) : '' }}</div>
</div>
@endforeach
</div>
