@extends('panel.layout')
@section('title', 'صفحه‌ها و مسیر حرکت')
@section('heading', 'صفحه‌ها و مسیر حرکت کاربران')
@section('subheading', 'هر صفحه چند بار دیده شده، چقدر ماندند و از کجا به کجا رفتند')
@section('actions')
<form method="get" class="row"><select name="days" onchange="this.form.submit()" style="width:auto">@foreach([7=>'۷ روز',30=>'۳۰ روز',90=>'۹۰ روز',365=>'یک سال'] as $d=>$l)<option value="{{ $d }}" @selected($days===$d)>{{ $l }} اخیر</option>@endforeach</select></form>
@endsection
@section('content')
@include('panel._anav')
@php($S = fn ($n) => \App\Support\EventLabels::screen($n))
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>میانگین زمان جلوی بودن اپ</span><b style="font-size:21px">{{ \App\Support\EventLabels::duration($f['session']['avgForegroundSeconds']) }}</b><em>در {{ $f['session']['foregroundCount'] }} نوبت</em></div>
<div class="kpi"><span>میانگین زمان پس‌زمینه</span><b style="font-size:21px">{{ \App\Support\EventLabels::duration($f['session']['avgBackgroundSeconds']) }}</b><em>تا برگشت به اپ ({{ $f['session']['backgroundCount'] }} بار)</em></div>
<div class="kpi"><span>نوع صفحه‌های دیده‌شده</span><b>{{ count($f['screens']) }}</b><em>صفحهٔ متفاوت</em></div>
<div class="kpi"><span>کل بازدید صفحه</span><b>{{ number_format(array_sum(array_column($f['screens'], 'visits'))) }}</b><em>در {{ $f['days'] }} روز اخیر</em></div>
</div>
<div class="card"><h3>هر صفحه چند بار دیده شده <small>«بیشترین» یعنی یک گوشی تنها چند بار به آن رفته است</small></h3>
<div class="tablewrap"><table><thead><tr><th>صفحه</th><th class="num">بازدید</th><th class="num">گوشی</th><th class="num">میانگین برای هر گوشی</th><th class="num">بیشترین (یک گوشی)</th><th class="num">میانگین ماندن</th></tr></thead><tbody>
@forelse($f['screens'] as $r)
<tr><td><b>{{ $S($r['screen']) }}</b> <span class="muted ltr">{{ $r['screen'] }}</span></td><td class="num">{{ number_format($r['visits']) }}</td><td class="num">{{ $r['installs'] }}</td><td class="num">{{ $r['visitsPerInstall'] }}</td><td class="num">{{ $r['maxByOneInstall'] }}</td><td class="num">{{ \App\Support\EventLabels::duration($r['avgSeconds']) }}</td></tr>
@empty<tr><td colspan="6" class="empty">هنوز بازدیدی ثبت نشده است.</td></tr>@endforelse
</tbody></table></div></div>
<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>تب‌های پایین چند بار زده شد</h3>
<div class="tablewrap"><table><thead><tr><th>تب</th><th class="num">زدن</th><th class="num">دوباره زدن همان تب</th><th class="num">گوشی</th></tr></thead><tbody>
@forelse($f['tabs'] as $r)<tr><td>{{ $S($r['tab']) }}</td><td class="num">{{ $r['taps'] }}</td><td class="num">{{ $r['reselects'] }}</td><td class="num">{{ $r['installs'] }}</td></tr>@empty<tr><td colspan="4" class="empty">—</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><h3>پرتکرارترین مسیرها (از ← به)</h3>
@include('panel._hbars', ['rows' => array_map(fn ($t) => ['t' => $S($t['from']).' ← '.$S($t['to']), 'n' => $t['count']], array_slice($f['transitions'], 0, 14))])</div>
</div>
<div class="card"><h3>هر گوشی چند بار به هر صفحه رفته <small>چند گوشی یک بار، چند گوشی ۲ تا ۳ بار و ...</small></h3>
<div class="tablewrap"><table><thead><tr><th>صفحه</th>@foreach(['1','2-3','4-10','11-30','31+'] as $b)<th class="num">{{ $b }} بار</th>@endforeach</tr></thead><tbody>
@foreach($f['visitBuckets'] as $screen => $buckets)<tr><td>{{ $S($screen) }}</td>@foreach($buckets as $b)<td class="num">{{ $b['installs'] ?: '·' }}</td>@endforeach</tr>@endforeach
</tbody></table></div></div>
@endsection
