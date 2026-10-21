@extends('panel.layout')
@section('title', 'توسعه‌دهنده')
@section('heading', 'توسعه‌دهنده · سرور MCP')
@section('subheading', 'با Claude Code به فروشگاه وصل شوید و تخفیف‌ها را با گفت‌وگو بسازید و مدیریت کنید')
@section('content')
@php($cmd = 'claude mcp add --transport http varagh '.$mcpUrl.' --scope user --header "Authorization: Bearer '.($newToken ?? 'YOUR_TOKEN').'"')
@if($newToken)
<div class="card" style="border-color:var(--accent)">
<h3>توکن تازهٔ شما <small>فقط همین یک بار نشان داده می‌شود</small></h3>
<div class="row"><input type="text" readonly value="{{ $newToken }}" class="ltr" id="new-token" style="max-width:520px;font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('new-token').value);this.textContent='کپی شد'">کپی</button></div>
<p class="hint">این توکن مثل رمز پنل است: هر کسی داشته باشد می‌تواند تخفیف بسازد و آمار را ببیند. جایی منتشرش نکنید؛ اگر لو رفت، همین‌جا باطلش کنید.</p>
</div>
@endif

<div class="card"><h3>۱. ساخت توکن</h3>
<form method="post" action="{{ route('panel.developer.tokens.create') }}" class="row">@csrf
<input type="text" name="name" placeholder="نام (مثلاً لپ‌تاپ من)" required maxlength="100" style="max-width:260px">
<input type="number" name="days" min="1" max="3650" placeholder="اعتبار (روز، خالی = همیشه)" style="max-width:220px">
<button class="btn">ساخت توکن</button></form>
<p class="hint">فقط مدیران می‌توانند توکن بسازند، و توکن فقط تا وقتی کار می‌کند که صاحبش مدیرِ فعال باشد.</p></div>

<div class="card"><h3>۲. اضافه کردن به Claude Code</h3>
<p style="margin-top:0">در ترمینال (هر پوشه‌ای) این را اجرا کنید{{ $newToken ? '؛ توکن تازه داخلش گذاشته شده' : ' و به‌جای YOUR_TOKEN توکن خودتان را بگذارید' }}:</p>
<div class="row"><input type="text" readonly value="{{ $cmd }}" class="ltr" id="mcp-cmd" style="font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('mcp-cmd').value);this.textContent='کپی شد'">کپی</button></div>
<ul style="line-height:2;padding-right:18px;margin-bottom:0">
<li><code class="ltr">--scope user</code> یعنی در همهٔ پروژه‌ها در دسترس باشد؛ بدون آن فقط در پوشهٔ فعلی.</li>
<li>در Claude Code دستور <code class="ltr">/mcp</code> را بزنید؛ باید <b class="ltr">varagh</b> را «connected» با ۱۱ ابزار نشان دهد.</li>
<li>برای حذف: <code class="ltr">claude mcp remove varagh --scope user</code></li>
<li>آدرس سرور: <code class="ltr">{{ $mcpUrl }}</code> (فقط با HTTPS استفاده کنید).</li>
</ul></div>

<div class="card"><h3>۳. چه بگویید</h3>
<ul style="line-height:2.1;padding-right:18px;margin:0">
<li>«به مناسبت شب یلدا کتاب‌های انگیزشی را برای ۱۰۰ نفر اول رایگان کن.»</li>
<li>«۵۰ درصد تخفیف روی همهٔ رمان‌ها از اول دی تا آخر دی.»</li>
<li>«۱۰۰ نفر اولی که اپ را نصب می‌کنند تا یک ماه همهٔ کتاب‌ها را رایگان بگیرند.»</li>
<li>«تخفیف‌های در جریان را نشان بده و بگو هرکدام چند نفر استفاده کرده‌اند.» · «تخفیف یلدا را خاموش کن.»</li>
</ul>
<p class="hint">Claude اول پیش‌نمایش را نشانتان می‌دهد (چه کتاب‌هایی، برای چه کسانی، تا کی) و بعد از تأیید شما می‌سازد. هر تخفیفی که این‌طور ساخته شود در صفحهٔ «تخفیف‌ها» با برچسب «ساخته‌شده با MCP» دیده می‌شود.</p></div>

<div class="card"><h3>توکن‌ها</h3>
<div class="tablewrap"><table><thead><tr><th>نام</th><th>شروع توکن</th><th>صاحب</th><th>ساخت</th><th>آخرین استفاده</th><th>اعتبار تا</th><th>وضعیت</th><th></th></tr></thead><tbody>
@forelse($tokens as $t)
<tr><td>{{ $t['name'] }}</td><td class="ltr" style="font-family:monospace">{{ $t['prefix'] }}…</td><td class="ltr">{{ $t['owner'] }}</td>
<td class="muted ltr">{{ $t['createdAt']?->format('Y-m-d') }}</td><td class="muted ltr">{{ $t['lastUsedAt']?->format('Y-m-d H:i') ?? '—' }}</td><td class="muted ltr">{{ $t['expiresAt']?->format('Y-m-d') ?? 'همیشه' }}</td>
<td><span class="badge b-{{ ['ACTIVE' => 'ACTIVE', 'REVOKED' => 'REVOKED', 'EXPIRED' => 'EXPIRED'][$t['state']] }}">{{ ['ACTIVE' => 'فعال', 'REVOKED' => 'باطل‌شده', 'EXPIRED' => 'منقضی'][$t['state']] }}</span></td>
<td>@if($t['state'] === 'ACTIVE')<form method="post" action="{{ route('panel.developer.tokens.revoke', $t['id']) }}" onsubmit="return confirm('این توکن باطل شود؟')">@csrf<button class="btn bad sm">باطل کردن</button></form>@endif</td></tr>
@empty<tr><td colspan="8" class="empty">هنوز توکنی نساخته‌اید.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
