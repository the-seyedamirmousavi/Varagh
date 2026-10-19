@extends('panel.layout')
@section('title', 'جزئیات گوشی')
@section('heading', ($d['deviceModel'] ?? 'گوشی').' · '.substr($d['installId'], 0, 8))
@section('subheading', 'نسخهٔ اپ '.($d['appVersion'] ?? '—').' · Android '.($d['osVersion'] ?? '—').' · زبان '.($d['locale'] ?? '—'))
@section('actions')
<a class="btn ghost" href="{{ route('panel.analytics.installs') }}">همهٔ گوشی‌ها</a>
<a class="btn ghost" href="{{ route('panel.analytics.events', ['installId' => $d['installId']]) }}">رویدادهای خام</a>
@endsection
@section('content')
@include('panel._anav', ['tab' => 'installs'])
@php($S = fn ($n) => \App\Support\EventLabels::screen($n))
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>دفعات باز کردن اپ</span><b>{{ $d['openCount'] }}</b><em>اولین بار: {{ \App\Support\EventLabels::when($d['firstSeenAt']) }}</em></div>
<div class="kpi"><span>آخرین فعالیت</span><b style="font-size:20px">{{ \App\Support\EventLabels::when($d['lastSeenAt']) }}</b><em>{{ $d['userId'] ? 'وارد حساب شده' : 'بدون حساب' }}</em></div>
<div class="kpi"><span>تعداد رویدادها</span><b>{{ number_format($d['eventCount']) }}</b><em>در {{ count($d['launches']) }} اجرا</em></div>
<div class="kpi"><span>شناسهٔ کامل</span><b style="font-size:12px;direction:ltr;text-align:left;word-break:break-all">{{ $d['installId'] }}</b></div>
</div>
<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>هر صفحه چند بار دیده شد</h3>@include('panel._hbars', ['rows' => array_map(fn ($sc, $n) => ['t' => $S($sc), 'n' => $n], array_keys($d['screenVisits']), $d['screenVisits'])])</div>
<div class="card"><h3>تب‌ها چند بار زده شد</h3>@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($sc, $n) => ['t' => $S($sc), 'n' => $n], array_keys($d['tabTaps']), $d['tabTaps'])])</div>
<div class="card"><h3>نوع رویدادها</h3>@include('panel._hbars', ['rows' => array_map(fn ($k, $n) => ['t' => \App\Support\EventLabels::event($k), 'n' => $n], array_keys($d['eventKinds']), $d['eventKinds'])])</div>
</div>
<div class="card"><h3>مطالعهٔ روزانهٔ این گوشی <small>۶۰ روز اخیر · کل {{ round($reading['totalSeconds'] / 60) }} دقیقه در {{ $reading['perInstall'][0]['activeDays'] ?? 0 }} روز</small></h3>
@include('panel._bars', ['points' => array_map(fn ($x) => ['label' => $x['day'], 'value' => $x['minutes']], $reading['perDay']), 'title' => 'دقیقه مطالعه'])
@if(count($reading['perInstall']))
<div class="tablewrap" style="margin-top:12px"><table><thead><tr><th>روز</th><th class="num">دقیقه</th><th class="num">جلسه</th><th class="num">صفحه</th></tr></thead><tbody>
@foreach(array_reverse(array_values(array_filter($reading['perDay'], fn ($x) => $x['seconds'] > 0))) as $x)
<tr><td class="ltr">{{ $x['day'] }}</td><td class="num">{{ round($x['seconds'] / 60, 1) }}</td><td class="num">{{ $x['sessions'] }}</td><td class="num">{{ $x['pages'] }}</td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">این گوشی در ۶۰ روز اخیر مطالعه‌ای نداشته است.</p>@endif</div>
<div class="card"><h3>خط زمان، به تفکیک هر بار اجرای اپ <small>جدیدترین اجرا بالاست</small></h3>
@forelse($d['launches'] as $i => $l)
<details class="launch" @if($i === 0) open @endif>
<summary><b>{{ $l['openIndex'] ? 'اجرای شمارهٔ '.$l['openIndex'] : 'رویدادهای بدون شمارهٔ اجرا' }}</b><span class="muted ltr">{{ \App\Support\EventLabels::when($l['startedAt'], 'Y-m-d H:i:s') }}</span><span class="chip gray">{{ count($l['events']) }} رویداد</span><span class="chip">{{ \App\Support\EventLabels::duration(intdiv($l['endedAt'] - $l['startedAt'], 1000)) }}</span></summary>
<div class="body"><ul class="timeline">
@foreach($l['events'] as $e)
<li><time>{{ \App\Support\EventLabels::when($e['time'], 'H:i:s') }}</time><div><b>{{ \App\Support\EventLabels::event($e['name']) }}</b>@if($e['screen'] && ! in_array($e['name'], ['screen_view', 'tab_select'], true)) <span class="chip gray">{{ $S($e['screen']) }}</span>@endif <span class="muted">{{ \App\Support\EventLabels::describe($e) }}</span></div></li>
@endforeach
</ul></div></details>
@empty<div class="empty">رویدادی ثبت نشده است.</div>@endforelse
</div>
@endsection
