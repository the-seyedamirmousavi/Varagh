@extends('panel.layout')
@section('title', 'کاربر')
@section('heading', ($u['displayName'] ?? null) ?: $u['username'])
@section('subheading', ($u['email'] ?? '').($u['phone'] ?? '' ? ' · '.$u['phone'] : ''))
@section('actions')<a class="btn ghost" href="{{ route('panel.users') }}">همهٔ کاربران</a>
<a class="btn" href="{{ route('panel.push', ['user' => $u['id']]) }}">{!! \App\Support\Icons::svg('bell') !!} اعلان به این کاربر</a>@endsection
@section('content')
<section class="card"><h3>پروفایل و تماس</h3>
@if($phone)<p>شمارهٔ ثبت‌شده <bdi>{{ $phone }}</bdi> · <a href="sms:{{ $phone }}">نوشتن پیامک</a></p>@else<p>شماره‌ای ثبت نشده است.</p>@endif
@if($profile['bio'])<p>{{ $profile['bio'] }}</p>@endif
<p>{{ $profile['isPublic'] ? 'پروفایل عمومی' : 'پروفایل خصوصی' }}</p>
@if($lastActivity)<p>آخرین فعالیت ثبت‌شده <bdi>{{ \Carbon\Carbon::parse($lastActivity, 'UTC')->setTimezone('Asia/Tehran')->format('Y-m-d H:i') }}</bdi></p>@endif
<h3>کتاب‌های پرتکرار در جلسات مطالعه</h3>
@forelse($readTitles as $book)<p>{{ $book->title }} · {{ $book->sessions }} جلسه</p>@empty<p>جلسهٔ مطالعه‌ای با عنوان کتاب ثبت نشده است.</p>@endforelse
<h3>دسته‌های صوتی بر اساس زمان شنیدن</h3>
@forelse($listening as $category)<p>{{ $category->category }} · {{ \App\Support\EventLabels::duration($category->duration_ms / 1000) }}</p>@empty<p>شنیدنی برای این حساب ثبت نشده است.</p>@endforelse
</section>
<section class="card"><h3>تاریخچهٔ فعالیت ثبت‌شدهٔ حساب</h3>
<div class="tablewrap"><table><thead><tr><th>زمان تهران</th><th>فعالیت</th><th>جزئیات</th></tr></thead><tbody>
@forelse($events as $event)
<tr><td dir="ltr">{{ \Carbon\Carbon::parse($event->client_time, 'UTC')->setTimezone('Asia/Tehran')->format('Y-m-d H:i') }}</td>
<td>{{ \App\Support\EventLabels::event($event->name) }}</td><td>{{ \App\Support\EventLabels::describe(['name' => $event->name, 'screen' => $event->screen, 'props' => array_filter(json_decode($event->props ?? '{}', true) ?: [], 'is_scalar')]) }}</td></tr>
@empty<tr><td colspan="3">رویدادی برای این حساب ثبت نشده است.</td></tr>@endforelse
</tbody></table></div>
@if($events->previousPageUrl())<a href="{{ $events->previousPageUrl() }}">فعالیت‌های جدیدتر</a>@endif
@if($events->nextPageUrl())<a href="{{ $events->nextPageUrl() }}">فعالیت‌های قدیمی‌تر</a>@endif
</section>
@php($label = ['ACTIVE' => 'دسترسی دارد', 'BLOCKED' => 'بسته‌شده توسط مدیر', 'REVOKED' => 'لغو شده (بازپرداخت)'])
@php($sourceLabel = ['PURCHASE' => 'خرید', 'FREE' => 'رایگان', 'ADMIN_GRANT' => 'هدیهٔ مدیر', 'ADMIN_BLOCK' => 'بستن دستی'])
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>اشتراک طلایی</span><b style="font-size:20px">@if($gold['active']){{ $gold['lifetime'] ? '👑 همیشگی' : '👑 تا '.\App\Support\EventLabels::when(\App\Support\Util::ms($gold['endsAt']), 'Y-m-d') }}@else ندارد @endif</b><em class="ltr">{{ '@'.$u['username'] }}</em></div>
<div class="kpi"><span>کتاب‌های در دسترس</span><b>{{ $u['purchases'] }}</b></div>
<div class="kpi"><span>وضعیت حساب</span><b style="font-size:20px">{{ $u['enabled'] ? 'فعال' : 'غیرفعال' }}</b></div>
<div class="kpi"><span>ثبت‌نام</span><b style="font-size:18px" class="ltr">{{ \App\Support\EventLabels::when($u['createdAt'], 'Y-m-d') }}</b></div>
</div>

<div class="card"><h3>👑 اشتراک طلایی</h3>
<form method="post" action="{{ route('panel.premium.grant') }}" class="row">@csrf<input type="hidden" name="userId" value="{{ $u['id'] }}">
<select name="days" style="max-width:160px"><option value="30">یک ماه</option><option value="90">سه ماه</option><option value="365">یک سال</option><option value="">همیشگی</option></select>
<input type="text" name="note" maxlength="200" placeholder="یادداشت (اختیاری)" style="max-width:240px">
<button class="btn">{{ $gold['active'] ? 'تمدید طلایی' : 'طلایی کن' }}</button></form>
<p class="hint">اگر الان طلایی باشد، مدت تازه به انتهای اشتراکش اضافه می‌شود.</p>
@if(count($memberships))
@php($sources = ['ADMIN' => 'از پنل', 'PURCHASE' => 'خرید', 'GIFT' => 'هدیهٔ نصب', 'REFERRAL' => 'دعوت دوستان'])
<div class="tablewrap"><table><thead><tr><th>از راه</th><th>شروع</th><th>پایان</th><th>وضعیت</th><th></th></tr></thead><tbody>
@foreach($memberships as $m)
<tr><td>{{ $sources[$m['source']] ?? $m['source'] }} @if($m['note'])<span class="muted">· {{ $m['note'] }}</span>@endif</td>
<td class="ltr">{{ \App\Support\EventLabels::when(\App\Support\Util::ms($m['startsAt']), 'Y-m-d') }}</td>
<td class="ltr">{{ $m['endsAt'] ? \App\Support\EventLabels::when(\App\Support\Util::ms($m['endsAt']), 'Y-m-d') : 'همیشگی' }}</td>
<td>@if($m['revokedAt'])<span class="badge b-FAILED">لغو شده</span>@elseif($m['active'])<span class="badge b-PAID">فعال</span>@elseif($m['startsAt']->isFuture())<span class="badge b-PENDING">در نوبت</span>@else<span class="badge b-ARCHIVED">تمام‌شده</span>@endif</td>
<td>@if(! $m['revokedAt'] && ($m['active'] || $m['startsAt']->isFuture()))<form method="post" action="{{ route('panel.premium.revoke', $m['id']) }}" onsubmit="return confirm('این اشتراک لغو شود؟')">@csrf<button class="btn bad sm">لغو</button></form>@endif</td></tr>
@endforeach</tbody></table></div>
@endif</div>

<div class="card"><h3>کتاب‌های این کاربر <small>«پس گرفتن هدیه»: هدیهٔ مدیر برداشته می‌شود؛ کتاب رایگان، یا کتاب طلایی برای عضو طلایی، همچنان باز است · «بستن کامل»: دیگر به هیچ شکل نمی‌خواند</small></h3>
<div class="tablewrap"><table><thead><tr><th>کتاب</th><th>وضعیت</th><th>منبع</th><th>تاریخ</th><th>دلیل</th><th></th></tr></thead><tbody>
@forelse($rows as $r)
<tr><td><b>{{ $r['title'] ?? '—' }}</b></td>
<td><span class="badge b-{{ $r['status'] }}">{{ $label[$r['status']] ?? $r['status'] }}</span></td>
<td class="muted">{{ $sourceLabel[$r['source']] ?? $r['source'] }}</td>
<td class="muted ltr">{{ \App\Support\EventLabels::when($r['status'] === 'ACTIVE' ? $r['grantedAt'] : ($r['revokedAt'] ?? $r['grantedAt'])) }}</td>
<td class="muted">{{ $r['reason'] }}</td>
<td>
@if($r['status'] === 'BLOCKED')
<form method="post" action="{{ route('panel.users.unblock', $u['id']) }}">@csrf<input type="hidden" name="bookId" value="{{ $r['bookId'] }}"><button class="btn ok sm">باز کردن دسترسی</button></form>
@else
<div class="row">
@if($r['status'] === 'ACTIVE')
<form method="post" action="{{ route('panel.users.revoke', $u['id']) }}" onsubmit="return confirm('هدیهٔ «{{ addslashes($r['title'] ?? '') }}» از این کاربر پس گرفته شود؟')">@csrf<input type="hidden" name="bookId" value="{{ $r['bookId'] }}"><button class="btn ghost sm" title="هدیه برداشته می‌شود؛ دسترسی رایگان یا طلایی سر جایش می‌ماند">پس گرفتن هدیه</button></form>
@endif
<form method="post" action="{{ route('panel.users.block', $u['id']) }}" class="row" onsubmit="return confirm('دسترسی این کاربر به «{{ addslashes($r['title'] ?? '') }}» کاملاً بسته شود؟')">@csrf<input type="hidden" name="bookId" value="{{ $r['bookId'] }}"><input type="text" name="reason" placeholder="دلیل (اختیاری)" style="width:130px"><button class="btn bad sm">بستن کامل</button></form></div>
@endif
</td></tr>
@empty<tr><td colspan="6" class="empty">این کاربر هنوز به هیچ کتابی دسترسی ندارد.</td></tr>@endforelse
</tbody></table></div></div>

<div class="grid g2">
<form method="post" action="{{ route('panel.users.block', $u['id']) }}" class="card">@csrf
<h3>بستن دسترسی به یک کتاب دیگر</h3>
<p class="muted" style="margin-top:0">برای کتابی که کاربر هنوز نگرفته، مثلاً یک کتاب رایگان: جلوی گرفتنش را می‌گیرد.</p>
<div class="grid" style="gap:10px"><select name="bookId" required>@foreach($books as $b)<option value="{{ $b->id }}">{{ $b->title }}{{ $b->price_amount === 0 ? ' (رایگان)' : '' }}</option>@endforeach</select>
<input type="text" name="reason" placeholder="دلیل (اختیاری)"><div><button class="btn bad">بستن دسترسی</button></div></div></form>
<form method="post" action="{{ route('panel.users.grant', $u['id']) }}" class="card">@csrf
<h3>دادن یک کتاب به این کاربر</h3>
<p class="muted" style="margin-top:0">هدیه یا پشتیبانی؛ اگر پیش‌تر بسته یا لغو شده باشد دوباره باز می‌شود (بستهٔ دستی را باید از جدول بالا باز کنید).</p>
<div class="grid" style="gap:10px"><select name="bookId" required>@foreach($books as $b)<option value="{{ $b->id }}">{{ $b->title }}</option>@endforeach</select>
<div><button class="btn">دادن کتاب</button></div></div></form>
</div>
<p class="muted" style="margin-top:6px">برای اینکه کتابی برای هیچ‌کس در دسترس نباشد، آن را از صفحهٔ خود کتاب «از فروشگاه بردارید».</p>
@endsection
