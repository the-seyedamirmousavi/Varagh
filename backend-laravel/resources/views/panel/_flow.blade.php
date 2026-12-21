{{--
  Installs above the line, removals below it, on one scale. $points: list of
  ['label' => 'YYYY-MM-DD', 'up' => int, 'down' => int, 'final' => bool] (oldest first); a day that is not final yet
  (its phones have not been silent long enough) shows its removals faded. $upLabel / $downLabel name the two series.
--}}
@php
  $n = count($points);
  $ups = array_map(fn ($p) => (int) $p['up'], $points);
  $downs = array_map(fn ($p) => (int) $p['down'], $points);
  $ticks = \App\Support\ChartScale::ticks(max(1, $n ? max(max($ups), max($downs)) : 1));
  $step = max(1, $ticks[1] ?? 1);
  $upTop = max($step, (int) (ceil(($n ? max($ups) : 0) / $step) * $step));
  $downTop = max($step, (int) (ceil(($n ? max($downs) : 0) / $step) * $step));
  $span = $upTop + $downTop;
  $base = $downTop / $span * 100; // the zero line, from the bottom
  $last = $n - 1;
  $every = max(1, (int) ceil($n / ($labels ?? 6)));
  $peakUp = $n && max($ups) > 0 ? array_search(max($ups), $ups, true) : -1;
  $peakDown = $n && max($downs) > 0 ? array_search(max($downs), $downs, true) : -1;
  $upL = $upLabel ?? 'نصب تازه';
  $downL = $downLabel ?? 'حذف (تخمینی)';
  $unsettled = collect($points)->contains(fn ($p) => ! $p['final']);
@endphp
<div class="legend"><span><i class="sw c1"></i>{{ $upL }}</span><span><i class="sw c2"></i>{{ $downL }}</span>@if($unsettled)<span class="muted"><i class="sw c2 soft"></i>هنوز قطعی نیست</span>@endif</div>
<div class="chart flow" role="img" aria-label="{{ $upL }} و {{ $downL }} در هر روز: {{ implode('، ', array_map(fn ($p) => substr($p['label'], 5).' +'.$p['up'].' −'.$p['down'], $points)) }}">
  <div class="plot" style="height:190px">
    @for($v = $step; $v <= $upTop; $v += $step)
    <div class="gl" style="bottom:{{ round($base + $v / $span * 100, 2) }}%"><span>{{ \App\Support\ChartScale::short($v) }}</span></div>
    @endfor
    @for($v = $step; $v <= $downTop; $v += $step)
    <div class="gl" style="bottom:{{ round($base - $v / $span * 100, 2) }}%"><span>−{{ \App\Support\ChartScale::short($v) }}</span></div>
    @endfor
    <div class="gl zero" style="bottom:{{ round($base, 2) }}%"><span>0</span></div>
    <div class="cols">
      @foreach($points as $k => $p)
      <div class="col" tabindex="0">
        <div class="half up" style="height:{{ round(100 - $base, 2) }}%">
          <div class="bar c1" style="height:{{ $p['up'] > 0 ? max(2, round($p['up'] / $upTop * 100, 2)) : 0 }}%">@if($p['up'] > 0 && ($k === $peakUp || $k === $last))<b class="v">{{ $p['up'] }}</b>@endif</div>
        </div>
        <div class="half down" style="height:{{ round($base, 2) }}%">
          <div class="bar c2{{ $p['final'] ? '' : ' soft' }}" style="height:{{ $p['down'] > 0 ? max(2, round($p['down'] / $downTop * 100, 2)) : 0 }}%">@if($p['down'] > 0 && $k === $peakDown)<b class="v">{{ $p['down'] }}</b>@endif</div>
        </div>
        <div class="tip"><span>{{ $p['label'] }}</span><br>{{ $upL }} <b>{{ $p['up'] }}</b> · {{ $downL }} <b>{{ $p['down'] }}</b>@unless($p['final'])<br><small>این روز هنوز قطعی نیست</small>@endunless</div>
      </div>
      @endforeach
    </div>
  </div>
  <div class="xl">
    @foreach($points as $k => $p)<span>{{ ($last - $k) % $every === 0 ? substr($p['label'], 5) : '' }}</span>@endforeach
  </div>
</div>
