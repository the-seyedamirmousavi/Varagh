@extends('panel.layout')
@section('title', 'اشتراک طلایی')
@section('heading', 'اشتراک طلایی')
@section('subheading', 'عضو طلایی همهٔ کتاب‌های فروشگاه را رایگان می‌گیرد و نمایه‌اش در اپ طلایی است')
@section('content')
@php($fa = fn ($n) => strtr((string) $n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']))
@php($when = fn ($t) => $t ? $t->copy()->setTimezone(\App\Services\Commerce\DiscountService::timezone())->format('Y-m-d H:i') : '—')
@php($len = fn ($d) => $d === null ? 'همیشگی' : $fa($d).' روز')
@php($sources = ['ADMIN' => 'از پنل', 'PURCHASE' => 'خرید', 'GIFT' => 'هدیهٔ نصب', 'REFERRAL' => 'دعوت دوستان'])
@php($methodNames = ['CARD' => 'کارت بانکی', 'CRYPTO' => 'ارز دیجیتال'])

<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><div class="ico">{!! \App\Support\Icons::svg('crown') !!}</div><span>عضو طلایی فعال</span><b>{{ $fa($activeCount) }}</b><em>گوشی یا حساب</em></div>
<div class="kpi"><span>پلن فروش</span><b>{{ $fa(count(array_filter($plans, fn ($p) => $p['active']))) }}</b><em>{{ count(array_filter($plans, fn ($p) => $p['active'] && isset($p['priceUsd']))) }} با قیمت دلاری</em></div>
<div class="kpi"><span>راه‌های پرداخت</span><b style="font-size:20px">{{ $methods ? implode(' و ', array_map(fn ($m) => $methodNames[$m], $methods)) : 'خاموش' }}</b><em>{{ $purchaseSwitch ? 'خرید روشن است' : 'خرید خاموش است' }}</em></div>
</div>

<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>👑 طلایی کردن یک نفر</h3>
<form method="post" action="{{ route('panel.premium.grant') }}">@csrf
<label>شمارهٔ همراه، ایمیل یا نام کاربری<input type="text" name="who" required placeholder="09121234567" value="{{ old('who') }}" autocomplete="off" data-testid="grant-who"></label>
<div class="grid g2">
<label>چند روز<select name="days"><option value="30">یک ماه</option><option value="90">سه ماه</option><option value="365">یک سال</option><option value="">همیشگی</option></select></label>
<label>یادداشت (اختیاری)<input type="text" name="note" maxlength="200" placeholder="مثلاً دوست، همکار"></label>
</div>
<button class="btn" style="margin-top:10px">طلایی کن</button></form>
<p class="hint">همان شماره‌ای را بنویسید که دوستتان با آن وارد اپ شده (با ۰ یا +۹۸، فارسی یا انگلیسی فرقی ندارد). اگر الان طلایی باشد، این مدت به انتهای اشتراکش اضافه می‌شود. از صفحهٔ هر کاربر هم می‌شود طلایی‌اش کرد.</p></div>

<div class="card"><h3>💳 خرید از اپ</h3>
<ul style="margin:0;padding-right:18px;line-height:2">
<li><b>کارت بانکی:</b> از درگاه زرین‌پال، با قیمت ریالی پلن.</li>
<li><b>ارز دیجیتال:</b> از درگاه ارز دیجیتال، با قیمت دلاری پلن (USDT و ارزهای دیگر). پلنی که قیمت دلاری ندارد فقط با کارت فروخته می‌شود.</li>
<li>اشتراک فقط بعد از تأیید خود درگاه فعال می‌شود.</li>
</ul>
<p class="hint">روشن و خاموش کردن راه‌های پرداخت: صفحهٔ <a href="{{ route('panel.app-settings') }}">ورود و پرداخت</a>. درگاه ارز دیجیتال واقعی هنوز وصل نشده (فقط درگاه آزمایشی).</p></div>
</div>

<div class="card"><h3>🎁 هدیهٔ نصب <small>نصب‌های اول، خودکار طلایی می‌شوند</small></h3>
@forelse($gifts as $g)
<div class="row" style="justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--line)">
<div style="flex:1;min-width:240px">
<b>{{ $g['name'] }}</b>
@if(! $g['active'])<span class="badge b-FAILED">خاموش</span>@elseif($g['full'])<span class="badge b-ARCHIVED">تمام شد</span>@else<span class="badge b-PAID">در جریان</span>@endif
<div class="muted" style="font-size:13px;margin-top:4px">{{ $fa($g['maxInstalls']) }} نصب اول، هر کدام {{ $len($g['days']) }} طلایی · شمارش از {{ $when($g['startsAt']) }}</div>
<div style="margin-top:8px;height:10px;border-radius:6px;background:var(--soft);overflow:hidden;max-width:420px"><div style="height:100%;width:{{ min(100, round($g['granted'] * 100 / max(1, $g['maxInstalls']))) }}%;background:linear-gradient(90deg,#FFE7A6,#E2B85C,#A9792A)"></div></div>
</div>
<div class="kpi" style="min-width:120px;padding:10px 14px"><span>هدیه داده شده</span><b style="font-size:22px">{{ $fa($g['granted']) }}</b><em>از {{ $fa($g['maxInstalls']) }}</em></div>
<form method="post" action="{{ route('panel.premium.gifts.toggle', $g['id']) }}">@csrf<input type="hidden" name="active" value="{{ $g['active'] ? 0 : 1 }}"><button class="btn {{ $g['active'] ? 'ghost' : 'ok' }} sm">{{ $g['active'] ? 'خاموش کردن' : 'روشن کردن' }}</button></form>
</div>
@empty
<p class="empty">هدیه‌ای تعریف نشده است.</p>
@endforelse
<form method="post" action="{{ route('panel.premium.gifts') }}" class="row" style="margin-top:12px">@csrf
<input type="text" name="name" required maxlength="80" placeholder="نام (مثلاً جشنوارهٔ یلدا)" style="max-width:220px">
<input type="number" name="installs" min="1" required placeholder="چند نصب اول" style="max-width:150px">
<input type="number" name="days" min="1" required placeholder="چند روز طلایی" style="max-width:150px">
<button class="btn ghost">شروع هدیهٔ تازه</button></form>
<p class="hint">فقط نصب‌هایی شمرده می‌شوند که بعد از شروع هدیه اولین بار به سرور وصل شوند؛ گوشی‌هایی که قبلاً نصب کرده‌اند هدیه نمی‌گیرند (آن‌ها را می‌توانید دستی طلایی کنید). نصب دوباره روی همان گوشی، نصب تازه حساب می‌شود.</p></div>

<div class="card"><h3>پلن‌ها</h3>
@if(count($plans))
<div class="tablewrap"><table><thead><tr><th>نام</th><th>مدت</th><th class="num">کارت (ریال)</th><th class="num">ارز دیجیتال (دلار)</th><th>وضعیت</th><th></th></tr></thead><tbody>
@foreach($plans as $p)
<tr><td>{{ $p['name'] }}</td><td>{{ $len($p['days'] ?? null) }}</td><td class="num">{{ number_format($p['price']['amount']) }}</td>
<td class="num">{{ isset($p['priceUsd']) ? '$'.number_format($p['priceUsd']['amount'] / 100, 2) : '—' }}</td>
<td>{!! $p['active'] ? '<span class="badge b-PAID">فعال</span>' : '<span class="badge b-FAILED">خاموش</span>' !!}</td>
<td><form method="post" action="{{ route('panel.premium.plans.toggle', $p['id']) }}">@csrf<input type="hidden" name="active" value="{{ $p['active'] ? 0 : 1 }}"><button class="btn ghost sm">{{ $p['active'] ? 'خاموش کردن' : 'روشن کردن' }}</button></form></td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">هنوز پلنی نساخته‌اید.</p>@endif
<form method="post" action="{{ route('panel.premium.plans') }}" class="row" style="margin-top:12px">@csrf
<input type="text" name="name" required maxlength="80" placeholder="نام (مثلاً یک‌ماهه)" style="max-width:190px">
<input type="number" name="days" min="1" max="36500" placeholder="روز (خالی = همیشگی)" style="max-width:170px">
<input type="number" name="price" min="1" required placeholder="قیمت کارت (ریال)" style="max-width:170px">
<input type="number" name="priceUsd" min="0.01" step="0.01" placeholder="قیمت ارز دیجیتال (دلار)" style="max-width:190px">
<button class="btn ghost">افزودن پلن</button></form></div>

<div class="card"><h3>اعضا <small>{{ $q !== '' ? 'نتیجهٔ جستجو' : ($showAll ? 'همه، با تمام‌شده‌ها' : 'اشتراک‌های جاری') }}</small></h3>
<form method="get" action="{{ route('panel.premium') }}" class="row" style="margin-bottom:10px">
<input type="search" name="q" value="{{ $q }}" placeholder="شماره، ایمیل یا نام کاربری" style="max-width:280px">
<label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="all" value="1" @checked($showAll)> تمام‌شده‌ها هم</label>
<button class="btn ghost">نمایش</button></form>
@if(count($members))
<div class="tablewrap"><table><thead><tr><th>چه کسی</th><th>از راه</th><th>شروع</th><th>پایان</th><th>وضعیت</th><th></th></tr></thead><tbody>
@foreach($members as $m)
<tr>
<td>@if($m['userId'])<a href="{{ route('panel.users.show', $m['userId']) }}"><b>{{ $m['name'] ?? 'کاربر' }}</b></a>
<div class="muted" style="font-size:12px">@if($m['phone'])<span class="ltr">{{ $m['phone'] }}</span>@elseif($m['email'])<span class="ltr">{{ $m['email'] }}</span>@else<span class="ltr">{{ '@'.$m['username'] }}</span>@endif</div>
@elseif($m['installId'])<a href="{{ route('panel.analytics.install', $m['installId']) }}">📱 {{ $m['device'] ?? 'گوشی' }}</a><div class="muted" style="font-size:12px">هنوز روی این گوشی وارد نشده</div>@endif</td>
<td>{{ $sources[$m['source']] ?? $m['source'] }} @if($m['note'])<span class="muted">· {{ $m['note'] }}</span>@endif</td>
<td>{{ $when($m['startsAt']) }}</td><td>{{ $m['endsAt'] ? $when($m['endsAt']) : 'همیشگی' }}</td>
<td>@if($m['revokedAt'])<span class="badge b-FAILED">لغو شده</span>@elseif($m['active'])<span class="badge b-PAID">فعال</span>@elseif($m['startsAt']->isFuture())<span class="badge b-PENDING">در نوبت</span>@else<span class="badge b-ARCHIVED">تمام‌شده</span>@endif</td>
<td>@if(! $m['revokedAt'] && ($m['active'] || $m['startsAt']->isFuture()))<form method="post" action="{{ route('panel.premium.revoke', $m['id']) }}" onsubmit="return confirm('این اشتراک لغو شود؟')">@csrf<button class="btn bad sm">لغو</button></form>@endif</td>
</tr>
@endforeach</tbody></table></div>
@elseif($q !== '')<p class="empty">کسی با «{{ $q }}» پیدا نشد، یا اشتراکی ندارد.</p>
@else<p class="empty">{{ $showAll ? 'هنوز عضو طلایی‌ای نیست.' : 'الان کسی اشتراک جاری ندارد.' }}</p>@endif</div>
@endsection
