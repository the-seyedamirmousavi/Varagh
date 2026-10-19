@extends('panel.layout')
@section('title', 'کاربر')
@section('heading', ($u['displayName'] ?? null) ?: $u['username'])
@section('subheading', ($u['email'] ?? '').($u['phone'] ?? '' ? ' · '.$u['phone'] : ''))
@section('actions')<a class="btn ghost" href="{{ route('panel.users') }}">همهٔ کاربران</a>@endsection
@section('content')
@php($label = ['ACTIVE' => 'دسترسی دارد', 'BLOCKED' => 'بسته‌شده توسط مدیر', 'REVOKED' => 'لغو شده (بازپرداخت)'])
@php($sourceLabel = ['PURCHASE' => 'خرید', 'FREE' => 'رایگان', 'ADMIN_GRANT' => 'هدیهٔ مدیر', 'ADMIN_BLOCK' => 'بستن دستی'])
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>نام کاربری</span><b style="font-size:20px">{{ $u['username'] }}</b></div>
<div class="kpi"><span>کتاب‌های در دسترس</span><b>{{ $u['purchases'] }}</b></div>
<div class="kpi"><span>وضعیت حساب</span><b style="font-size:20px">{{ $u['enabled'] ? 'فعال' : 'غیرفعال' }}</b></div>
<div class="kpi"><span>ثبت‌نام</span><b style="font-size:18px" class="ltr">{{ \App\Support\EventLabels::when($u['createdAt'], 'Y-m-d') }}</b></div>
</div>

<div class="card"><h3>کتاب‌های این کاربر <small>«لغو تا دوباره بخرد»: کتاب از او گرفته می‌شود و می‌تواند دوباره بخرد · «بستن کامل»: دیگر نه می‌خواند و نه می‌تواند بخرد</small></h3>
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
<form method="post" action="{{ route('panel.users.revoke', $u['id']) }}" onsubmit="return confirm('دسترسی کاربر به «{{ addslashes($r['title'] ?? '') }}» لغو شود تا دوباره بخرد؟')">@csrf<input type="hidden" name="bookId" value="{{ $r['bookId'] }}"><button class="btn ghost sm" title="کتاب از او گرفته می‌شود، ولی می‌تواند دوباره بخرد">لغو تا دوباره بخرد</button></form>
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
<p class="muted" style="margin-top:6px">کتاب رایگان با «لغو» دوباره رایگان است، مگر اینکه اول برایش قیمت بگذارید. کاربرانی که بدون حساب کتاب رایگان را دانلود می‌کنند شناسه‌ای ندارند که بشود بست؛ برای بستن یک کتاب رایگان برای همه، آن را از صفحهٔ کتاب «از فروشگاه بردارید».</p>
@endsection
