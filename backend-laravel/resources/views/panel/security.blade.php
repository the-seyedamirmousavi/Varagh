@extends('panel.layout')
@section('title', 'امنیت')
@section('heading', 'امنیت · سپر در برابر حمله')
@section('subheading', 'درخواست‌های بیش از حد از یک نشانی، پیش از رسیدن به برنامه برگردانده می‌شوند')
@section('content')
<div class="grid g4">
<div class="kpi"><span>سپر</span><b style="font-size:20px">{{ $enabled ? 'روشن' : 'خاموش' }}</b><em class="ltr">VARAGH_SHIELD</em></div>
<div class="kpi"><span>حد هر نشانی</span><b style="font-size:20px">{{ \App\Support\Fa::num($limits['per_minute']) }} در دقیقه</b><em>و {{ \App\Support\Fa::num($limits['per_10_seconds']) }} در ۱۰ ثانیه</em></div>
<div class="kpi"><span>بستن خودکار</span><b style="font-size:20px">{{ \App\Support\Fa::num($limits['ban_minutes']) }} دقیقه</b><em>پس از {{ \App\Support\Fa::num($limits['strikes_before_ban']) }} بار عبور از حد</em></div>
<div class="kpi"><span>نشانی‌های بسته</span><b>{{ \App\Support\Fa::num(count($bans)) }}</b></div>
</div>

<div class="card"><h3>نشانی‌های بسته‌شده</h3>
<div class="tablewrap"><table><thead><tr><th>نشانی</th><th>تا</th><th>درخواست در دقیقه</th><th>چرا</th><th></th></tr></thead><tbody>
@forelse($bans as $b)
<tr><td class="ltr">{{ $b['ip'] }}</td><td class="ltr muted">{{ \Carbon\Carbon::parse($b['until'])->setTimezone(\App\Support\LocalTime::zone())->format('Y-m-d H:i') }}</td>
<td>{{ $b['hits'] ? \App\Support\Fa::num($b['hits']) : '—' }}</td><td>{{ $b['reason'] === 'AUTO' ? 'خودکار' : 'به دست مدیر' }}</td>
<td><form method="post" action="{{ route('panel.security.unban') }}">@csrf<input type="hidden" name="ip" value="{{ $b['ip'] }}"><button class="btn ghost sm">باز کردن</button></form></td></tr>
@empty<tr><td colspan="5" class="empty">الان هیچ نشانی‌ای بسته نیست.</td></tr>@endforelse
</tbody></table></div></div>

<form method="post" action="{{ route('panel.security.ban') }}" class="card">@csrf
<h3>بستن دستی یک نشانی</h3>
<div class="row"><input type="text" name="ip" class="ltr" placeholder="203.0.113.7" required style="max-width:240px">
<input type="number" name="minutes" value="1440" min="1" max="43200" style="max-width:150px"><span class="muted">دقیقه</span>
<button class="btn bad">بستن</button></div></form>

<div class="card"><h3>نشانی شما از دید سرور</h3>
<p style="margin-top:0">نشانی شما: <b class="ltr">{{ $myIp }}</b> · REMOTE_ADDR: <span class="ltr">{{ $remoteAddr }}</span>@if($forwarded) · X-Forwarded-For: <span class="ltr">{{ $forwarded }}</span>@endif</p>
<p class="hint">اگر «نشانی شما» نشانی واقعی اینترنت شما نیست (مثلاً همیشه یک نشانی داخلی است)، سرور پشت پروکسی یا CDN است که هنوز معرفی نشده؛ بازه‌هایش را در <code class="ltr">VARAGH_TRUSTED_PROXIES</code> بگذارید. سرور فقط از پروکسی‌های شناخته‌شده نشانی واقعی را می‌پذیرد تا کسی نتواند با سرآیند جعلی از حد فرار کند.</p></div>

<div class="card"><h3>حمله‌های بزرگ (DDoS)</h3>
<p style="margin-top:0">این سپر جلوی رباتی را می‌گیرد که از چند نشانی پشت سر هم درخواست می‌فرستد، و جلوی حدس رمز و پیامک را حدهای جداگانه می‌گیرند. سیل درخواست از هزاران نشانی پیش از رسیدن به سرور پهنای باند را پر می‌کند و هیچ برنامه‌ای روی خود سرور جلویش را نمی‌گیرد. برای آن، دامنه را پشت یک CDN با محافظت DDoS بگذارید (مثلاً ابر آروان) و بازه‌های آن CDN را در <code class="ltr">VARAGH_TRUSTED_PROXIES</code> وارد کنید.</p></div>

@if($phpUpgrade)
<div class="card" style="border-color:#e6b7b7"><h3>PHP سرور</h3><p style="margin:0">PHP <span class="ltr">{{ PHP_VERSION }}</span> باگ امنیتی بحرانی دارد؛ از پنل هاست به <b class="ltr">{{ $phpUpgrade }}</b> یا جدیدتر ارتقا دهید.</p></div>
@endif
@endsection
