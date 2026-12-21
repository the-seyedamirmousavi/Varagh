@extends('panel.layout')
@section('title', 'چرا رفتند؟')
@section('heading', 'چرا رفتند؟')
@section('subheading', 'گوشی‌هایی که اپ را حذف کرده‌اند یا دیگر برنگشته‌اند: آخرین جلسه‌شان، خطاهایی که دیدند و علت احتمالی')
@section('content')
@include('panel._anav', ['tab' => 'churn'])
@php
  $C = \App\Services\Analytics\ChurnAnalysis::CAUSES;
  $fix = \App\Services\Analytics\ChurnAnalysis::FIXABLE;
  $D = fn ($s) => \App\Services\Analytics\ChurnAnalysis::describe($s);
  $S = fn ($n) => \App\Support\EventLabels::screen($n);
  $q = fn (array $over) => route('panel.analytics.churn', array_filter(array_merge(['days' => $days, 'kind' => $kind, 'cause' => $cause], $over), fn ($v) => $v !== null && $v !== ''));
@endphp
<form method="get" class="row" style="margin-bottom:14px">
<select name="days" onchange="this.form.submit()" style="max-width:160px">@foreach([7 => '۷ روز اخیر', 14 => '۱۴ روز اخیر', 30 => '۳۰ روز اخیر', 90 => '۹۰ روز اخیر', 365 => 'یک سال'] as $d => $l)<option value="{{ $d }}" @selected($days === $d)>{{ $l }}</option>@endforeach</select>
<select name="kind" onchange="this.form.submit()" style="max-width:260px"><option value="">حذف‌شده‌ها و برنگشته‌ها</option><option value="REMOVED" @selected($kind === 'REMOVED')>فقط حذف‌شده (نسخهٔ تازه، بررسی روزانه قطع شد)</option><option value="LEFT" @selected($kind === 'LEFT')>فقط برنگشته (نسخهٔ قدیمی، ۷ روز دیده نشده)</option></select>
@if($cause)<input type="hidden" name="cause" value="{{ $cause }}"><a class="btn ghost sm" href="{{ $q(['cause' => null]) }}">همهٔ علت‌ها ✕</a>@endif
</form>

<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>رفته‌ها در این بازه</span><b>{{ number_format($r['total']) }}</b><em>{{ $r['removed'] }} حذف‌شده · {{ $r['left'] }} برنگشته</em></div>
<div class="kpi"><span>با مشکلی که می‌شود درستش کرد</span><b style="color:var(--bad)">{{ $r['fixableShare'] }}٪</b><em>{{ number_format($r['fixable']) }} گوشی: کرش، خطای سرور، اینترنت یا خطای اپ</em></div>
<div class="kpi"><span>فقط یک بار باز کردند</span><b>{{ number_format($r['byCause']['FIRST_LOOK'] ?? 0) }}</b><em>بدون خطا؛ اولین تجربه راضی‌شان نکرد</em></div>
<div class="kpi"><span>هیچ کتابی نخواندند</span><b>{{ number_format($r['byCause']['NEVER_READ'] ?? 0) }}</b><em>چند بار آمدند ولی کتابی باز نکردند</em></div>
</div>

<div class="card" style="margin-bottom:18px"><h3>رفته‌ها در هر روز <small>روز آخرین نشانهٔ زندگی هر گوشی</small></h3>
@include('panel._flow', ['upLabel' => 'بدون خطا', 'downLabel' => 'با خطا یا کرش', 'points' => array_map(fn ($d) => ['label' => $d['day'], 'up' => $d['total'] - $d['fixable'], 'down' => $d['fixable'], 'final' => true], $r['daily'])])
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>علت احتمالی <small>روی هر کدام بزنید</small></h3>
@forelse($r['byCause'] as $c => $n)
<a href="{{ $q(['cause' => $c]) }}" style="text-decoration:none;display:block">@include('panel._hbars', ['alt' => in_array($c, $fix, true), 'rows' => [['t' => ($C[$c] ?? $c), 'n' => $n, 'sub' => round($n / max(1, $r['total']) * 100).'٪']]])</a>
@empty<p class="empty">در این بازه گوشی‌ای نرفته است.</p>@endforelse
</div>
<div class="card"><h3>آخرین صفحه پیش از رفتن</h3>
@include('panel._hbars', ['rows' => array_map(fn ($s, $n) => ['t' => $S($s), 'n' => $n], array_keys($r['byScreen']), $r['byScreen'])])</div>
<div class="card"><h3>چند بار اپ را باز کرده بودند</h3>
@include('panel._hbars', ['rows' => array_map(fn ($b, $n) => ['t' => $b.' بار', 'n' => $n], array_keys($r['byOpens']), $r['byOpens'])])
<h3 style="margin-top:16px">نسخهٔ اپ</h3>
@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($v, $n) => ['t' => $v ?: 'نامشخص', 'n' => $n], array_keys($r['byVersion']), $r['byVersion'])])</div>
</div>

<div class="card" style="margin-bottom:18px"><h3>خطاهایی که رفته‌ها دیدند <small>در برابر گوشی‌هایی که ماندند</small></h3>
<p class="hint" style="margin-top:-6px">اگر سهم یک خطا در میان رفته‌ها خیلی بیشتر از ماندگارها باشد، احتمالاً همان خطا آدم‌ها را فراری داده است.</p>
<div class="tablewrap"><table class="churn"><thead><tr><th>خطا</th><th class="num">گوشیِ رفته</th><th class="num">سهم در رفته‌ها</th><th class="num">سهم در ماندگارها</th><th class="num">چند برابر</th></tr></thead><tbody>
@forelse($r['errors'] as $e)
@php($ratio = $e['stayedShare'] ? round($e['leftShare'] / $e['stayedShare'], 1) : null)
<tr><td>{{ $D($e['sig']) }}<br><span class="muted ltr" style="font-size:12px">{{ $e['sig'] }}</span></td><td class="num">{{ $e['left'] }}</td><td class="num">{{ $e['leftShare'] }}٪</td>
<td class="num">{{ $e['stayedShare'] === null ? '—' : $e['stayedShare'].'٪' }}</td>
<td class="num">@if($ratio === null && $e['left'] > 0)<b style="color:var(--bad)">فقط رفته‌ها</b>@elseif($ratio !== null)<b style="color:{{ $ratio >= 2 ? 'var(--bad)' : 'inherit' }}">×{{ $ratio }}</b>@endif</td></tr>
@empty<tr><td colspan="5" class="empty">رفته‌ها در آخرین جلسه‌شان خطایی ندیده بودند.</td></tr>@endforelse
</tbody></table></div></div>

<div class="card"><h3>تک‌تک رفته‌ها @if($cause)<small>{{ $C[$cause] ?? $cause }}</small>@endif</h3>
<div class="tablewrap"><table class="churn"><thead><tr><th>گوشی</th><th>رفت</th><th>علت احتمالی</th><th>آخرین جلسه</th></tr></thead><tbody>
@forelse($r['list'] as $x)
<tr>
<td style="white-space:nowrap"><a href="{{ route('panel.analytics.install', $x['installId']) }}">{{ $x['deviceModel'] ?? 'نامشخص' }}</a> <span class="muted ltr">{{ substr($x['installId'], 0, 6) }}</span>
<br><span class="muted">{{ $x['openCount'] }} بار باز کرد · {{ $x['daysUsed'] }} روز · {{ $x['appVersion'] ?? '—' }}</span>
@if($x['userId'])<br><a class="muted" href="{{ route('panel.users.show', $x['userId']) }}">حساب کاربری</a>@endif</td>
<td class="muted ltr" style="white-space:nowrap">{{ \App\Support\EventLabels::when($x['lastAliveAt'], 'm-d H:i') }}<br>{{ $x['kind'] === 'REMOVED' ? 'حذف' : 'برنگشت' }}</td>
<td><span class="chip {{ in_array($x['cause'], $fix, true) ? '' : 'gray' }}" @if(in_array($x['cause'], $fix, true)) style="background:var(--bad-soft);color:var(--bad)" @endif>{{ $C[$x['cause']] ?? $x['cause'] }}</span>
@if($x['detail'])<br><span style="font-size:12px">{{ $D($x['detail']) }}</span>@endif
@if($x['feedback'])<br><span style="font-size:12px">💬 @if($x['feedback']['rating']){{ str_repeat('★', (int) $x['feedback']['rating']) }}@endif {{ \Illuminate\Support\Str::limit((string) $x['feedback']['message'], 80) }}</span>@endif</td>
<td style="font-size:12.5px;line-height:2">
@foreach(array_slice($x['journey'], -14) as $st)
@php([$name] = explode(' · ', $st['v'], 2))
@if($st['k'] === 'screen')<span class="chip gray">{{ $S($st['v']) }}</span>
@elseif($st['k'] === 'event')<span>{{ \App\Support\EventLabels::event($name) }}{{ str_contains($st['v'], ' · ') ? ' «'.explode(' · ', $st['v'], 2)[1].'»' : '' }}</span>
@else<span class="chip" style="background:var(--bad-soft);color:var(--bad)" title="{{ $st['v'] }}">⚠ {{ $D($st['v']) }}</span>@endif
@if(! $loop->last) ← @endif
@endforeach
@if($x['journey'] === [])<span class="muted">رویدادی از آخرین جلسه نرسیده است</span>@endif
</td></tr>
@empty<tr><td colspan="4" class="empty">در این بازه گوشی‌ای نرفته است.</td></tr>@endforelse
</tbody></table></div>
<p class="hint">«حذف‌شده»: نسخه‌ای از اپ که هر روز به سرور سر می‌زند و {{ \App\Support\Fa::num(\App\Services\Analytics\Retention::silentDays()) }} روز است سر نزده. «برنگشته»: نسخهٔ قدیمی‌تر که ۷ روز است دیده نشده (شاید هنوز نصب باشد). اگر گوشی‌ای دوباره پیدا شود، از این فهرست بیرون می‌رود.
خطاهای سرور از «لاگ درخواست‌ها» برداشته می‌شود؛ برای همین هر ساعت آخرین جلسهٔ رفته‌ها ثبت و نگه داشته می‌شود.</p>
</div>
@endsection
