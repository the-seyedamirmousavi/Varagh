@extends('panel.layout')
@section('title', 'جزئیات گوشی')
@section('heading', ($d['deviceModel'] ?? 'گوشی').' · '.substr($d['installId'], 0, 8))
@section('subheading', 'نسخهٔ اپ '.($d['appVersion'] ?? '—').' · Android '.($d['osVersion'] ?? '—').' · زبان '.($d['locale'] ?? '—'))
@section('actions')
<a class="btn ghost" href="{{ route('panel.analytics.installs') }}">همهٔ گوشی‌ها</a>
<a class="btn ghost" href="{{ route('panel.analytics.events', ['installId' => $d['installId']]) }}">رویدادهای خام</a>
<a class="btn" href="{{ route('panel.push', ['install' => $d['installId']]) }}">{!! \App\Support\Icons::svg('bell') !!} اعلان به این گوشی</a>
@endsection
@section('content')
@include('panel._anav', ['tab' => 'installs'])
@php($S = fn ($n) => \App\Support\EventLabels::screen($n))
@php($premium = app(\App\Services\Commerce\PremiumService::class)->statusOfInstall($d['installId']))
<div class="card" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">
<div style="flex:1;min-width:220px"><h3 style="margin:0 0 4px">👑 اشتراک طلایی</h3>
<p class="muted" style="margin:0">@if($premium['active'])این گوشی عضو طلایی است — {{ $premium['lifetime'] ? 'همیشگی' : 'تا '.$premium['endsAt']->copy()->setTimezone(\App\Services\Commerce\DiscountService::timezone())->format('Y-m-d') }}@else این گوشی عضو طلایی نیست.@endif</p></div>
<form method="post" action="{{ route('panel.premium.grant') }}" class="row">@csrf<input type="hidden" name="installId" value="{{ $d['installId'] }}">
<input type="number" name="days" value="30" min="1" max="36500" style="max-width:110px" title="روز؛ خالی = همیشگی"><button class="btn sm">{{ $premium['active'] ? 'تمدید' : 'طلایی کردن' }}</button></form>
<a class="btn ghost sm" href="{{ route('panel.premium') }}">همهٔ اعضا</a>
</div>
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>دفعات باز کردن اپ</span><b>{{ $d['openCount'] }}</b><em>اولین بار: {{ \App\Support\EventLabels::when($d['firstSeenAt']) }}</em></div>
@php($ping = \Illuminate\Support\Facades\DB::table('analytics_installs')->where('install_id', $d['installId'])->value('last_ping_at'))
<div class="kpi"><span>آخرین فعالیت</span><b style="font-size:20px">{{ \App\Support\EventLabels::when($d['lastSeenAt']) }}</b><em>{{ $d['userId'] ? 'وارد حساب شده' : 'بدون حساب' }} · @if($ping)بررسی روزانه: {{ \App\Support\EventLabels::when(\Carbon\Carbon::parse($ping, 'UTC')->getTimestampMs()) }}@else نسخهٔ قدیمی (بدون بررسی روزانه)@endif</em></div>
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
@php($churn = \Illuminate\Support\Facades\DB::table('install_churn')->where('install_id', $d['installId'])->whereNull('returned_at')->first())
@php($serverErrors = \Illuminate\Support\Facades\DB::table('api_logs')->where('install_id', $d['installId'])->where('status', '>=', 400)->where(fn ($w) => $w->whereNull('error_code')->orWhere('error_code', '!=', 'TOKEN_EXPIRED'))->orderByDesc('id')->limit(30)->get())
@if($churn)
<div class="flash err" style="flex-direction:column;align-items:flex-start"><b>این گوشی {{ $churn->kind === 'REMOVED' ? 'اپ را حذف کرده است' : 'دیگر برنگشته است' }} — علت احتمالی: {{ \App\Services\Analytics\ChurnAnalysis::CAUSES[$churn->cause] ?? $churn->cause }}</b>
@if($churn->cause_detail)<span>{{ \App\Services\Analytics\ChurnAnalysis::describe($churn->cause_detail) }}</span>@endif
<a href="{{ route('panel.analytics.churn') }}">همهٔ رفته‌ها و علت‌ها ←</a></div>
@endif
<div class="card"><h3>خطاهای سرور برای این گوشی <small>تمدید عادی نشست حساب نشده · <a href="{{ route('panel.logs') }}">لاگ کامل</a></small></h3>
@if($serverErrors->isEmpty())<p class="empty">در دورهٔ نگه‌داری لاگ، این گوشی خطایی از سرور نگرفته است.</p>
@else<div class="tablewrap"><table><thead><tr><th>زمان</th><th>درخواست</th><th>نتیجه</th><th>دلیل</th></tr></thead><tbody>
@foreach($serverErrors as $e)
<tr><td class="ltr muted" style="white-space:nowrap">{{ \Carbon\Carbon::parse($e->created_at)->setTimezone(\App\Support\LocalTime::zone())->format('m-d H:i:s') }}</td>
<td class="ltr">{{ $e->method }} {{ $e->path }}</td><td><b style="color:{{ $e->status >= 500 ? 'var(--bad)' : 'var(--warn)' }}">{{ $e->status }}</b></td><td class="ltr">{{ $e->error_code }} {{ $e->error_message }}</td></tr>
@endforeach</tbody></table></div>@endif
</div>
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
