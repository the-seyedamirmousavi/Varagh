@extends('panel.layout')
@section('title', 'توسعه‌دهنده')
@section('heading', 'توسعه‌دهنده · API و MCP')
@section('subheading', 'با یک توکن، کتاب‌ها را با API بارگذاری و منتشر کنید، یا با Claude Code به فروشگاه وصل شوید')
@section('content')
@php($cmd = 'claude mcp add --transport http varagh '.$mcpUrl.' --scope user --header "Authorization: Bearer '.($newToken ?? 'YOUR_TOKEN').'"')
@if($newToken)
<div class="card" style="border-color:var(--accent)">
<h3>توکن تازهٔ شما <small>فقط همین یک بار نشان داده می‌شود</small></h3>
<div class="row"><input type="text" readonly value="{{ $newToken }}" class="ltr" id="new-token" style="max-width:520px;font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('new-token').value);this.textContent='کپی شد'">کپی</button></div>
<p class="hint">این توکن مثل رمز پنل است: هر کسی داشته باشد می‌تواند کتاب بارگذاری و منتشر کند و آمار را ببیند. جایی منتشرش نکنید؛ اگر لو رفت، همین‌جا باطلش کنید.</p>
</div>
@endif

<div class="card"><h3>۱. ساخت توکن</h3><p>همین توکن را در ورق استدیو وارد کنید. سطح ساده فقط تردها را نمایش می‌دهد و سطح پیشرفته داشبورد کامل را باز می‌کند.</p>
<form method="post" action="{{ route('panel.developer.tokens.create') }}" class="row">@csrf
<input type="text" name="name" placeholder="نام (مثلاً لپ‌تاپ من)" required maxlength="100" style="max-width:260px">
<input type="number" name="days" min="1" max="3650" placeholder="اعتبار (روز، خالی = همیشه)" style="max-width:220px">
<label>سطح دسترسی در ورق استدیو <select name="studio_ui" required><option value="normal" @selected(old('studio_ui', 'normal') === 'normal')>ساده</option><option value="full" @selected(old('studio_ui') === 'full')>پیشرفته</option></select></label>
<button class="btn">ساخت توکن</button></form>
<p class="hint">فقط مدیران می‌توانند توکن بسازند، و توکن فقط تا وقتی کار می‌کند که صاحبش مدیرِ فعال باشد.</p></div>

@php($api = rtrim($apiUrl, '/'))
@php($auth = 'Authorization: Bearer '.($newToken ?? 'YOUR_TOKEN'))
<div class="card"><h3>۲. بارگذاری کتاب با API</h3>
<p style="margin-top:0">با همین توکن، از هر برنامه یا اسکریپتی کتاب بسازید، فایل‌هایش را بفرستید و منتشرش کنید. هر درخواست header زیر را دارد{{ $newToken ? '؛ توکن تازه داخلش گذاشته شده' : ' (به‌جای YOUR_TOKEN توکن خودتان)' }}:</p>
<div class="row"><input type="text" readonly value="{{ $auth }}" class="ltr" style="font-family:monospace"></div>
<div class="tablewrap" style="margin-top:12px"><table class="ltr"><thead><tr><th>Request</th><th>Body</th><th style="direction:rtl;text-align:right">کار</th></tr></thead><tbody>
<tr><td><code>POST {{ $api }}/publish/books</code></td><td>JSON: title, author, description, language (fa), access (FREE|GOLD), categories[], tags[]</td><td style="direction:rtl;text-align:right">ساخت کتاب (پیش‌نویس)؛ id برمی‌گردد</td></tr>
<tr><td><code>POST …/publish/books/{id}/content</code></td><td>multipart: file (PDF)</td><td style="direction:rtl;text-align:right">فایل اصلی کتاب</td></tr>
<tr><td><code>POST …/publish/books/{id}/editions</code></td><td>multipart: file (PDF), language (en, ru, …), title</td><td style="direction:rtl;text-align:right">نسخهٔ زبان دیگر</td></tr>
<tr><td><code>POST …/publish/books/{id}/cover</code></td><td>multipart: file (JPEG/PNG/WebP)</td><td style="direction:rtl;text-align:right">جلد</td></tr>
<tr><td><code>POST …/publish/books/{id}/publish</code></td><td>—</td><td style="direction:rtl;text-align:right">انتشار در فروشگاه (و unpublish برای برداشتن)</td></tr>
<tr><td><code>GET …/publish/books?q=…</code> · <code>GET/PUT …/publish/books/{id}</code></td><td>JSON</td><td style="direction:rtl;text-align:right">جست‌وجو، دیدن و ویرایش اطلاعات کتاب</td></tr>
<tr><td><code>GET …/publish/categories</code></td><td>—</td><td style="direction:rtl;text-align:right">دسته‌ها (slug برای categories)</td></tr>
</tbody></table></div>
@php($curl = "curl -H \"{$auth}\" -H \"Content-Type: application/json\" -d '{\"title\":\"قمارباز\",\"author\":\"فیودور داستایفسکی\",\"language\":\"fa\",\"access\":\"FREE\"}' {$api}/publish/books")
<p style="margin-bottom:6px">مثال با curl:</p>
<div class="row"><input type="text" readonly value="{{ $curl }}" class="ltr" id="api-curl" style="font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('api-curl').value);this.textContent='کپی شد'">کپی</button></div>
<div class="row" style="margin-top:6px"><input type="text" readonly value='curl -H "{{ $auth }}" -F file=@book.pdf {{ $api }}/publish/books/BOOK_ID/content' class="ltr" style="font-family:monospace"></div>
<p class="hint">هر کاری که با توکن انجام شود در گزارش کارها به نام صاحب توکن ثبت می‌شود. این توکن فقط به کتاب‌ها دسترسی دارد، نه به کاربران و پرداخت‌ها.</p></div>

<div class="card"><h3>۳. اضافه کردن به Claude Code</h3>
<p style="margin-top:0">در ترمینال (هر پوشه‌ای) این را اجرا کنید{{ $newToken ? '؛ توکن تازه داخلش گذاشته شده' : ' و به‌جای YOUR_TOKEN توکن خودتان را بگذارید' }}:</p>
<div class="row"><input type="text" readonly value="{{ $cmd }}" class="ltr" id="mcp-cmd" style="font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('mcp-cmd').value);this.textContent='کپی شد'">کپی</button></div>
<ul style="line-height:2;padding-right:18px;margin-bottom:0">
<li><code class="ltr">--scope user</code> یعنی در همهٔ پروژه‌ها در دسترس باشد؛ بدون آن فقط در پوشهٔ فعلی.</li>
<li>در Claude Code دستور <code class="ltr">/mcp</code> را بزنید؛ باید <b class="ltr">varagh</b> را «connected» با ۱۱ ابزار نشان دهد.</li>
<li>برای حذف: <code class="ltr">claude mcp remove varagh --scope user</code></li>
<li>آدرس سرور: <code class="ltr">{{ $mcpUrl }}</code> (فقط با HTTPS استفاده کنید).</li>
</ul></div>

@php($connectorUrl = $mcpUrl.'?token='.($newToken ?? 'YOUR_TOKEN'))
<div class="card"><h3>یا: Claude در مرورگر و Claude Desktop</h3>
<p style="margin-top:0">در claude.ai: <b>Settings ← Connectors ← Add custom connector</b>؛ یک نام (مثلاً varagh) بگذارید و این آدرس را در URL بچسبانید{{ $newToken ? '' : ' (به‌جای YOUR_TOKEN توکن خودتان)' }}. همین آدرس در Claude Code هم بدون header کار می‌کند.</p>
<div class="row"><input type="text" readonly value="{{ $connectorUrl }}" class="ltr" id="mcp-url" style="font-family:monospace">
<button class="btn sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('mcp-url').value);this.textContent='کپی شد'">کپی</button></div>
<p class="hint">در این روش توکن داخل خود آدرس است، پس آدرس را مثل رمز نگه دارید و برای آن یک توکن جدا با نام روشن (مثلاً «claude.ai») بسازید تا هر وقت خواستید فقط همان را باطل کنید.</p></div>

<div class="card"><h3>۴. چه بگویید</h3>
<ul style="line-height:2.1;padding-right:18px;margin:0">
<li>«همهٔ رمان‌های روسی را فقط برای اعضای طلایی کن.»</li>
<li>«این ماه اعضای طلایی چند دقیقه کتاب خواندند و کدام صداها بیشتر شنیده شد؟»</li>
<li>«چرا آپلود صدای فلانی روی سرور خطا داد؟»</li>
</ul>
<p class="hint">Claude پیش از هر تغییری (مثل طلایی کردن کتاب‌ها) فهرست را نشانتان می‌دهد و بعد از تأیید شما انجامش می‌دهد.</p></div>

<div class="card"><h3>توکن‌ها</h3>
<div class="tablewrap"><table><thead><tr><th>نام</th><th>نمای استدیو</th><th>شروع توکن</th><th>صاحب</th><th>ساخت</th><th>آخرین استفاده</th><th>اعتبار تا</th><th>وضعیت</th><th></th></tr></thead><tbody>
@forelse($tokens as $t)
<tr><td>{{ $t['name'] }}</td><td>
@if($t['state'] === 'ACTIVE')
<form method="post" action="{{ route('panel.studio.computers.access', $t['id']) }}" class="row">
@csrf
<select name="studio_ui" aria-label="سطح دسترسی {{ $t['name'] }}">
<option value="normal" @selected($t['studioUi'] === 'normal')>ساده</option>
<option value="full" @selected($t['studioUi'] === 'full')>پیشرفته</option>
</select>
<button class="btn sm">ذخیره</button>
</form>
@else
{{ $t['studioUi'] === 'full' ? 'پیشرفته' : 'ساده' }}
@endif
</td><td class="ltr" style="font-family:monospace">{{ $t['prefix'] }}…</td><td class="ltr">{{ $t['owner'] }}</td>
<td class="muted ltr">{{ $t['createdAt']?->format('Y-m-d') }}</td><td class="muted ltr">{{ $t['lastUsedAt']?->format('Y-m-d H:i') ?? '—' }}</td><td class="muted ltr">{{ $t['expiresAt']?->format('Y-m-d') ?? 'همیشه' }}</td>
<td><span class="badge b-{{ ['ACTIVE' => 'ACTIVE', 'REVOKED' => 'REVOKED', 'EXPIRED' => 'EXPIRED'][$t['state']] }}">{{ ['ACTIVE' => 'فعال', 'REVOKED' => 'باطل‌شده', 'EXPIRED' => 'منقضی'][$t['state']] }}</span></td>
<td>@if($t['state'] === 'ACTIVE')<form method="post" action="{{ route('panel.developer.tokens.revoke', $t['id']) }}" onsubmit="return confirm('این توکن باطل شود؟')">@csrf<button class="btn bad sm">باطل کردن</button></form>@endif</td></tr>
@empty<tr><td colspan="9" class="empty">هنوز توکنی نساخته‌اید.</td></tr>@endforelse
</tbody></table></div></div>

@if(count($studioTokens) > 0)
<details class="card" id="studio"><summary>توکن‌های قدیمی استودیو</summary>
<p class="hint">توکن‌های قدیمی تا زمان انقضا یا ابطال معتبرند.</p>
<div class="tablewrap"><table><thead><tr><th>نام</th><th>شروع توکن</th><th>صاحب</th><th>ساخت</th><th>آخرین استفاده</th><th>اعتبار تا</th><th>وضعیت</th><th></th></tr></thead><tbody>
@forelse($studioTokens as $t)
<tr><td>{{ $t['name'] }}</td><td class="ltr" style="font-family:monospace">{{ $t['prefix'] }}…</td><td class="ltr">{{ $t['owner'] }}</td>
<td class="muted ltr">{{ $t['createdAt']?->format('Y-m-d H:i') }}</td><td class="muted ltr">{{ $t['lastUsedAt']?->format('Y-m-d H:i') ?? '—' }}</td><td class="muted ltr">{{ $t['expiresAt']?->format('Y-m-d') ?? 'همیشه' }}</td>
<td><span class="badge b-{{ $t['state'] }}">{{ ['ACTIVE' => 'فعال', 'REVOKED' => 'باطل‌شده', 'EXPIRED' => 'منقضی'][$t['state']] }}</span></td>
<td>@if($t['state'] === 'ACTIVE')<form method="post" action="{{ route('panel.developer.studio.revoke', $t['id']) }}" onsubmit="return confirm('این توکن استودیو باطل شود؟')">@csrf<button class="btn bad sm">باطل کردن</button></form>@endif</td></tr>
@empty<tr><td colspan="8" class="empty">هنوز توکن قدیمی ثبت نشده است.</td></tr>@endforelse
</tbody></table></div></details>
@endif

<div class="card"><h3>🔑 ورود با گوگل</h3>
<p class="muted" style="margin-top:0">برای تأیید هر ورود، سرور باید به گوگل (accounts.google.com) دسترسی داشته باشد. این دکمه همین را روی همین سرور امتحان می‌کند.</p>
<form method="post" action="{{ route('panel.developer.google') }}">@csrf<button class="btn ghost">آزمایش اتصال به گوگل</button></form></div>
@endsection
