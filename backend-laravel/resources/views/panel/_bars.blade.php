{{--
  Vertical bar chart with a real axis. $points: list of ['label' => 'YYYY-MM-DD', 'value' => int] (oldest first);
  $title: the noun in the tooltip; $head (default true): the line above the bars with the latest half of the period,
  as a daily average, its change against the half before, the latest day and the busiest one (averages, so counts
  of distinct users that cannot be added up read right too). Only the busiest and the latest bar carry
  their number; every bar shows its own on hover. The axis is rounded (0, 50, 100…), so a chart that reaches 40 no
  longer looks as tall as one that reaches 4000.
--}}
@php
  $vals = array_map(fn ($p) => (int) $p['value'], $points);
  $n = count($vals);
  $ticks = \App\Support\ChartScale::ticks($n ? max($vals) : 0);
  $top = max(1, end($ticks));
  $peak = $n ? array_search(max($vals), $vals, true) : -1;
  $last = $n - 1;
  $step = max(1, (int) ceil($n / ($labels ?? 5)));
  $trend = \App\Support\ChartScale::trend($vals);
  $unit = $title ?? '';
@endphp
@if($head ?? true)
@php($days = $trend['days'] ?: $n)
@php($recentAvg = $days ? ($trend['days'] ? $trend['recent'] : array_sum($vals)) / $days : 0)
<div class="chart-head">
  <span><b>{{ number_format($recentAvg, $recentAvg > 0 && $recentAvg < 10 ? 1 : 0) }}</b> {{ $unit }} در روز <small class="muted">میانگین {{ \App\Support\Fa::num($days) }} روز اخیر</small></span>
  @if($trend['percent'] !== null)
  <span class="trend {{ $trend['percent'] > 0 ? 'up' : ($trend['percent'] < 0 ? 'down' : '') }}" title="میانگین {{ \App\Support\Fa::num($trend['days']) }} روز پیش از آن: {{ number_format($trend['before'] / max(1, $trend['days']), 1) }}">{{ $trend['percent'] > 0 ? '▲' : ($trend['percent'] < 0 ? '▼' : '■') }} {{ $trend['percent'] > 0 ? '+' : '' }}{{ $trend['percent'] }}٪ <small>نسبت به {{ \App\Support\Fa::num($trend['days']) }} روز قبل</small></span>
  @endif
  <span class="muted">آخرین روز {{ number_format($n ? $vals[$last] : 0) }}@if($peak >= 0 && $vals[$peak] > 0) · بیشترین {{ number_format($vals[$peak]) }} ({{ substr($points[$peak]['label'], 5) }})@endif</span>
</div>
@endif
<div class="chart" role="img" aria-label="{{ $unit }}: {{ implode('، ', array_map(fn ($p) => substr($p['label'], 5).' '.$p['value'], $points)) }}">
  <div class="plot">
    @foreach($ticks as $t)
    <div class="gl" style="bottom:{{ round($t / $top * 100, 2) }}%"><span>{{ \App\Support\ChartScale::short($t) }}</span></div>
    @endforeach
    <div class="cols">
      @foreach($points as $k => $p)
      @php($v = (int) $p['value'])
      <div class="col" tabindex="0">
        @if(isset($markers[$p['label']]))<span style="position:absolute;top:0;border-inline-start:2px dashed currentColor;height:100%;pointer-events:none" aria-hidden="true"></span>@endif
        <div class="bar{{ $v === 0 ? ' zero' : '' }}{{ $k === $last ? ' now' : '' }}" style="height:{{ $v > 0 ? max(1.5, round($v / $top * 100, 2)) : 0 }}%">
          @if($v > 0 && ($k === $last || ($k === $peak && abs($peak - $last) > 1)))<b class="v">{{ \App\Support\ChartScale::short($v) }}</b>@endif
        </div>
        <div class="tip"><b>{{ number_format($v) }}</b> {{ $unit }}<br><span>{{ $p['label'] }}</span>@foreach(($markers[$p['label']] ?? []) as $marker)<br>{{ $marker->title }}@endforeach</div>
      </div>
      @endforeach
    </div>
  </div>
  <div class="xl">
    @foreach($points as $k => $p)<span>{{ ($last - $k) % $step === 0 ? substr($p['label'], 5) : '' }}</span>@endforeach
  </div>
</div>
