@extends('panel.layout')
@section('title', 'آمار و رفتار کاربران')
@section('heading', 'آمار و رفتار کاربران')
@section('subheading', 'همه‌چیز دربارهٔ اینکه کاربران با اپ چه می‌کنند')
@section('actions')
<form method="get" class="row"><select name="days" onchange="this.form.submit()" style="width:auto">@foreach([7=>'۷ روز',30=>'۳۰ روز',90=>'۹۰ روز',365=>'یک سال'] as $d=>$l)<option value="{{ $d }}" @selected($days===$d)>{{ $l }} اخیر</option>@endforeach</select></form>
<a class="btn ghost" href="{{ route('panel.analytics.export') }}">دانلود لاگ کامل (CSV)</a>
@endsection
@section('content')
@include('panel._anav')
<section class="card"><h3>رویدادهای تبلیغاتی</h3>
<form class="row" method="post" action="{{ route('panel.analytics.campaigns.add') }}">@csrf
<label>عنوان <input required maxlength="120" name="title" value="{{ old('title') }}" placeholder="شروع تبلیغ تلگرام"></label>
<label>شروع به وقت تهران <input type="datetime-local" name="start" value="{{ old('start') }}"></label>
<button class="btn">ثبت رویداد</button></form><p class="hint">زمان خالی یعنی همین لحظه. برای کمپین‌های هم‌زمان، هر کدام را جدا ثبت کنید.</p>
@if($campaigns->isNotEmpty())
<div class="tablewrap"><table><thead><tr><th>کمپین</th><th>شروع به وقت تهران</th><th>مدت هر بازه (ساعت)</th><th>نصب قبل</th><th>نصب بعد</th><th>تغییر نصب</th></tr></thead><tbody>
@foreach($campaigns as $c)<tr><td>{{ $c->title }}</td><td dir="ltr">{{ \Carbon\Carbon::parse($c->started_at,'UTC')->tz('Asia/Tehran')->format('Y-m-d H:i') }}</td><td>{{ $c->hours }}</td><td>{{ $c->before }}</td><td>{{ $c->after }}</td><td dir="ltr">{{ sprintf('%+d', $c->after - $c->before) }}</td></tr>@endforeach
</tbody></table></div><p class="hint">دو بازهٔ هم‌مدت قبل و بعد از شروع، هر کدام تا ۷ روز. آمار کل ورق است؛ سهم کانال‌های هم‌زمان از این مقایسه مشخص نمی‌شود. روزهای نمودار بر اساس UTC هستند.</p>@endif</section>
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>نصب (کل)</span><b>{{ number_format($s['installsTotal']) }}</b><em>تازه در این بازه: {{ number_format($s['installsNew']) }}</em></div>
<div class="kpi"><span>فعال ۱ / ۷ / ۳۰ روز</span><b>{{ $s['active1d'] }} / {{ $s['active7d'] }} / {{ $s['active30d'] }}</b><em>گوشی‌هایی که اپ را باز کرده‌اند</em></div>
<div class="kpi"><span>دفعات باز کردن اپ</span><b>{{ number_format($s['opensTotal']) }}</b><em>میانگین {{ $s['opensPerInstall'] }} بار برای هر نصب</em></div>
<div class="kpi"><span>برگشتی‌ها</span><b>{{ $s['returningInstalls'] }}</b><em>بیش از یک بار اپ را باز کرده‌اند</em></div></div>
<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>کاربران فعال در هر روز</h3>@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['activeInstalls']], $s['daily']), 'title' => 'کاربر فعال'])</div>
<div class="card"><h3>نصب تازه در هر روز</h3>@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['newInstalls']], $s['daily']), 'title' => 'نصب'])</div></div>
<div class="grid g2">
<div class="card"><h3>هر گوشی چند بار اپ را باز کرده</h3>@include('panel._hbars', ['rows' => array_map(fn ($b) => ['t' => $b['label'].' بار', 'n' => $b['installs']], $s['openCountBuckets'])])</div>
<div class="card"><h3>کاربر تازه در اولین بار چه کرد؟</h3>@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::event($r['name']), 'n' => $r['count'], 'sub' => $r['installs'].' کاربر'], $s['firstSessionActions'])])</div>
<div class="card"><h3>صفحه‌های پربازدید <a class="btn ghost sm" href="{{ route('panel.analytics.screens') }}">جزئیات</a></h3>@include('panel._hbars', ['rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::screen($r['name']), 'n' => $r['count'], 'sub' => $r['installs'].' گوشی'], $s['topScreens'])])</div>
<div class="card"><h3>جستجوهای کاربران</h3>@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => $r['detail'], 'n' => $r['count']], $s['topSearches'])])</div>
<div class="card"><h3>کتاب‌های اضافه‌شده، بازشده و دانلودشده</h3><div class="tablewrap"><table><thead><tr><th>کتاب</th><th>نوع</th><th class="num">دفعات</th><th class="num">گوشی</th></tr></thead><tbody>@forelse($s['topBooks'] as $r)<tr><td>{{ $r['detail'] }}</td><td>{{ \App\Support\EventLabels::event($r['name']) }}</td><td class="num">{{ $r['count'] }}</td><td class="num">{{ $r['installs'] }}</td></tr>@empty<tr><td colspan="4" class="empty">—</td></tr>@endforelse</tbody></table></div></div>
<div class="card"><h3>ژانرهای موردعلاقه</h3><div class="tablewrap"><table><thead><tr><th>ژانر</th><th>رویداد</th><th class="num">دفعات</th></tr></thead><tbody>@forelse($s['topGenres'] as $r)<tr><td>{{ $r['detail'] }}</td><td>{{ \App\Support\EventLabels::event($r['name']) }}</td><td class="num">{{ $r['count'] }}</td></tr>@empty<tr><td colspan="3" class="empty">—</td></tr>@endforelse</tbody></table></div></div>
</div>
@endsection
