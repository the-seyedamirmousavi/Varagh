{{-- Horizontal bars. $rows: list of ['t' => label, 'n' => value, 'sub' => optional text]; $alt: second colour --}}
@php($max = max(1, ...array_map(fn ($r) => (int) $r['n'], $rows ?: [['n' => 0]])))
@forelse($rows as $r)
<div class="hbar" title="{{ $r['sub'] ?? '' }}">
<div class="t">{{ $r['t'] }}</div>
<div class="track"><div class="fill {{ !empty($alt) ? 'alt' : '' }}" style="width:{{ max(2, round($r['n'] / $max * 100)) }}%"></div></div>
<div class="n">{{ number_format($r['n']) }}</div>
</div>
@empty
<div class="empty">هنوز داده‌ای ثبت نشده است.</div>
@endforelse
