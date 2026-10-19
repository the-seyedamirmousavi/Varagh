@extends('panel.layout')
@section('title', 'مطالعهٔ روزانه')
@section('heading', 'مطالعهٔ روزانه')
@section('subheading', 'هر گوشی هر روز چند دقیقه کتاب خوانده؛ روزها بر پایهٔ وقت ('.$r['timezone'].') شمرده می‌شوند')
@section('actions')
<form method="get" class="row"><select name="days" onchange="this.form.submit()" style="width:auto">@foreach([7=>'۷ روز',14=>'۱۴ روز',30=>'۳۰ روز',90=>'۹۰ روز',365=>'یک سال'] as $d=>$l)<option value="{{ $d }}" @selected($days===$d)>{{ $l }} اخیر</option>@endforeach</select></form>
<a class="btn ghost" href="{{ route('panel.analytics.reading.export') }}">دانلود همهٔ روزها (CSV)</a>
@endsection
@section('content')
@include('panel._anav')
@php($activeDays = count(array_filter($r['perDay'], fn ($d) => $d['seconds'] > 0)))
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>کل مطالعه</span><b>{{ number_format(round($r['totalSeconds'] / 60)) }}</b><em>دقیقه در {{ $r['days'] }} روز · {{ \App\Support\EventLabels::duration($r['totalSeconds']) }}</em></div>
<div class="kpi"><span>گوشی‌های مطالعه‌کننده</span><b>{{ $r['activeReaders'] }}</b><em>دست‌کم یک جلسه در این بازه</em></div>
<div class="kpi"><span>میانگین هر مطالعه‌کننده در روز</span><b>{{ $r['activeReaders'] && $activeDays ? round($r['totalSeconds'] / 60 / $r['activeReaders'] / $r['days'], 1) : 0 }}</b><em>دقیقه (روی همهٔ روزهای بازه)</em></div>
<div class="kpi"><span>روزهای دارای مطالعه</span><b>{{ $activeDays }}</b><em>از {{ $r['days'] }} روز</em></div>
</div>
<div class="card"><h3>دقیقه‌های مطالعه در هر روز <small>روی هر ستون بایستید تا روز و عدد را ببینید</small></h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['minutes']], $r['perDay']), 'title' => 'دقیقه مطالعه'])</div>
<div class="card"><h3>هر گوشی، در این بازه <small>برای دیدن مطالعهٔ روز به روز روی گوشی بزنید</small></h3>
<div class="tablewrap"><table><thead><tr><th>گوشی</th><th class="num">کل (دقیقه)</th><th class="num">روز فعال</th><th class="num">میانگین هر روز فعال</th><th class="num">جلسه</th><th class="num">صفحه</th><th>آخرین روز</th></tr></thead><tbody>
@forelse($r['perInstall'] as $i)
<tr onclick="location='{{ route('panel.analytics.install', $i['installId']) }}'" style="cursor:pointer"><td><a href="{{ route('panel.analytics.install', $i['installId']) }}"><b>{{ $i['deviceModel'] ?? 'نامشخص' }}</b></a> <span class="muted ltr">{{ substr($i['installId'], 0, 8) }}</span></td>
<td class="num">{{ number_format($i['minutes']) }}</td><td class="num">{{ $i['activeDays'] }}</td><td class="num">{{ $i['avgMinutesPerActiveDay'] }}</td><td class="num">{{ $i['sessions'] }}</td><td class="num">{{ $i['pages'] }}</td><td class="muted ltr">{{ $i['lastDay'] }}</td></tr>
@empty<tr><td colspan="7" class="empty">در این بازه مطالعه‌ای ثبت نشده است.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><h3>روز به روز</h3>
<div class="tablewrap"><table><thead><tr><th>روز</th><th class="num">مطالعه‌کننده</th><th class="num">دقیقه</th><th class="num">میانگین هر نفر</th><th class="num">جلسه</th><th class="num">صفحه</th></tr></thead><tbody>
@foreach(array_reverse($r['perDay']) as $d)
<tr><td class="ltr">{{ $d['day'] }}</td><td class="num">{{ $d['readers'] }}</td><td class="num">{{ $d['minutes'] }}</td><td class="num">{{ $d['readers'] ? round($d['seconds'] / 60 / $d['readers'], 1) : '—' }}</td><td class="num">{{ $d['sessions'] }}</td><td class="num">{{ $d['pages'] }}</td></tr>
@endforeach
</tbody></table></div></div>
@endsection
