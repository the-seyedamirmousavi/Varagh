@extends('panel.layout')
@section('title', $d ? 'ویرایش تخفیف' : 'تخفیف جدید')
@section('heading', $d ? 'ویرایش: '.$d['name'] : 'تخفیف جدید')
@section('subheading', 'زمان‌ها به وقت تهران است')
@section('actions')<a class="btn ghost" href="{{ route('panel.discounts') }}">همهٔ تخفیف‌ها</a>@endsection
@section('content')
@php($val = fn ($k, $default = '') => $v[$k] ?? $default)
@php($chosenCats = (array) $val('categories', []))
@php($chosenBooks = (array) $val('bookIds', []))
@if($preview)
<div class="card" style="border-color:var(--accent)"><h3>پیش‌نمایش <small>هنوز ذخیره نشده</small></h3>
<p style="margin:0 0 6px"><b>{{ $preview['summary'] }}</b></p>
<p class="muted" style="margin:0">{{ $preview['books']['count'] }} کتاب پولی را پوشش می‌دهد: {{ implode('، ', $preview['books']['sample']) }}{{ $preview['books']['count'] > count($preview['books']['sample']) ? '، ...' : '' }}</p></div>
@endif
@if($d)
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>وضعیت</span><b style="font-size:20px">{{ ['RUNNING' => 'در جریان', 'SCHEDULED' => 'زمان‌بندی‌شده', 'ENDED' => 'تمام‌شده', 'OFF' => 'خاموش'][$d['status']] }}</b><em>{{ $d['createdVia'] === 'MCP' ? 'ساخته‌شده با MCP' : 'ساخته‌شده در پنل' }}</em></div>
<div class="kpi"><span>استفاده‌کننده (نفر)</span><b>{{ $d['people'] }}</b><em>{{ $d['uses'] }} بار</em></div>
<div class="kpi"><span>جای خالی</span><b>{{ $d['remaining'] ?? '∞' }}</b><em>{{ $d['maxRedemptions'] ? 'از '.$d['maxRedemptions'].' نفر' : 'بدون سقف نفر' }}</em></div>
<div class="kpi"><span>کتاب‌های تحت پوشش</span><b>{{ $d['books']['count'] }}</b><em>کتاب پولی منتشرشده</em></div>
</div>
<div class="card"><p style="margin:0">{{ $d['summary'] }}</p></div>
@endif

<form method="post" action="{{ $d ? route('panel.discounts.update', $d['id']) : route('panel.discounts.store') }}" class="card" id="discount-form">@csrf
@if($d)<input type="hidden" name="id" value="{{ $d['id'] }}">@endif
<h3>چه تخفیفی</h3>
<div class="grid g3">
<div><label>نام (برای کاربر دیده می‌شود) *</label><input type="text" name="name" value="{{ $val('name') }}" required maxlength="200" placeholder="تخفیف شب یلدا"></div>
<div><label>مناسبت</label><input type="text" name="occasion" value="{{ $val('occasion') }}" maxlength="120" placeholder="شب یلدا"></div>
<div><label>درصد تخفیف *</label><input type="number" name="percent" min="1" max="100" value="{{ $val('percent', 100) }}" required><div class="hint">۱۰۰ یعنی رایگان</div></div>
</div>

<h3 style="margin-top:20px">روی کدام کتاب‌ها</h3>
<div class="checks" style="margin-bottom:10px">
@foreach(['all' => 'همهٔ کتاب‌های پولی', 'categories' => 'کتاب‌های چند دسته', 'books' => 'کتاب‌های مشخص'] as $k => $l)
<label><input type="radio" name="scope" value="{{ $k }}" @checked($val('scope', 'all') === $k)> {{ $l }}</label>
@endforeach
</div>
<div class="grid g2">
<div><label>دسته‌ها (برای «کتاب‌های چند دسته»)</label><div class="checks">@forelse($categories as $c)<label><input type="checkbox" name="categories[]" value="{{ $c->slug }}" @checked(in_array($c->slug, $chosenCats, true))> {{ $c->name_fa }}</label>@empty<span class="muted">دسته‌ای ندارید.</span>@endforelse</div></div>
<div><label>کتاب‌ها (برای «کتاب‌های مشخص»؛ با Ctrl چند تا انتخاب کنید)</label><select name="bookIds[]" multiple size="6">@foreach($books as $b)<option value="{{ $b->id }}" @selected(in_array($b->id, $chosenBooks, true))>{{ $b->title }} — {{ number_format($b->price_amount) }}</option>@endforeach</select></div>
</div>

<h3 style="margin-top:20px">برای چه کسانی</h3>
<div class="checks" style="margin-bottom:10px">
<label><input type="radio" name="audience" value="everyone" @checked($val('audience', 'everyone') === 'everyone')> همه</label>
<label><input type="radio" name="audience" value="first_installs" @checked($val('audience') === 'first_installs')> فقط نصب‌های اول اپ (از زمان شروع تخفیف)</label>
</div>
<div class="grid g3">
<div><label>چند نصب اول</label><input type="number" name="firstInstalls" min="1" value="{{ $val('firstInstalls') }}" placeholder="100"><div class="hint">برای «نصب‌های اول»</div></div>
<div><label>تا چند روز پس از نصب</label><input type="number" name="installWindowDays" min="1" value="{{ $val('installWindowDays') }}" placeholder="30"><div class="hint">خالی = تا پایان تخفیف</div></div>
<div><label>فقط برای چند نفر اولی که استفاده کنند</label><input type="number" name="maxRedemptions" min="1" value="{{ $val('maxRedemptions') }}" placeholder="100"><div class="hint">خالی = بدون سقف</div></div>
</div>

<h3 style="margin-top:20px">چه زمانی</h3>
<div class="grid g3">
<div><label>شروع</label><input type="datetime-local" name="startsAt" value="{{ $val('startsAt') }}"><div class="hint">خالی = همین حالا</div></div>
<div><label>پایان</label><input type="datetime-local" name="endsAt" value="{{ $val('endsAt') }}"><div class="hint">خالی = بدون پایان</div></div>
<div class="checks" style="align-items:flex-end"><input type="hidden" name="active" value="0"><label><input type="checkbox" name="active" value="1" @checked(filter_var($val('active', true), FILTER_VALIDATE_BOOL))> روشن باشد</label></div>
</div>
<div><label style="margin-top:14px">توضیح (فقط برای شما)</label><textarea name="description" style="min-height:70px">{{ $val('description') }}</textarea></div>

<div class="row" style="margin-top:16px">
<button class="btn">{{ $d ? 'ذخیرهٔ تغییرات' : 'ساخت تخفیف' }}</button>
<button class="btn ghost" formaction="{{ route('panel.discounts.preview') }}">پیش‌نمایش (بدون ذخیره)</button>
</div>
</form>

@if($d)
<div class="row" style="margin-bottom:18px">
<form method="post" action="{{ route('panel.discounts.toggle', $d['id']) }}">@csrf<button class="btn {{ $d['active'] ? 'ghost' : 'ok' }}">{{ $d['active'] ? 'خاموش کردن' : 'روشن کردن' }}</button></form>
<form method="post" action="{{ route('panel.discounts.delete', $d['id']) }}" onsubmit="return confirm('تخفیف و سابقهٔ استفاده‌اش حذف شود؟ (خاموش کردن سابقه را نگه می‌دارد)')">@csrf<button class="btn bad">حذف</button></form>
</div>
<div class="card"><h3>چه کسانی استفاده کردند <small>جدیدترین بالا</small></h3>
<div class="tablewrap"><table><thead><tr><th>زمان</th><th>کتاب</th><th>چه کسی</th><th class="num">قیمت اصلی</th><th class="num">پرداختی</th></tr></thead><tbody>
@forelse($uses as $u)
<tr><td class="muted ltr">{{ \App\Support\EventLabels::when($u['at']) }}</td><td>{{ $u['title'] ?? '—' }}</td>
<td>@if($u['installId'])<a class="ltr" href="{{ route('panel.analytics.install', $u['installId']) }}">گوشی {{ substr($u['installId'], 0, 8) }}</a>@elseif($u['userId'])<a href="{{ route('panel.users.show', $u['userId']) }}">حساب کاربری</a>@endif</td>
<td class="num">{{ number_format($u['before']) }}</td><td class="num">{{ number_format($u['after']) }}</td></tr>
@empty<tr><td colspan="5" class="empty">هنوز کسی از این تخفیف استفاده نکرده است.</td></tr>@endforelse
</tbody></table></div></div>
@endif
@endsection
