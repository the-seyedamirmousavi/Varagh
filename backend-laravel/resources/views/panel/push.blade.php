@extends('panel.layout')
@section('title', 'ارسال اعلان')
@section('heading', 'ارسال اعلان')
@section('subheading', 'پیام کوتاه روی گوشی خواننده‌ها: برای یک گوشی، یک کاربر یا یک گروه')
@section('content')
<div class="grid g21" style="margin-bottom:18px">
<form method="post" action="{{ route('panel.push.send') }}" class="card" onsubmit="this.querySelector('button').disabled=true">
@csrf
<h3>اعلان تازه</h3>
<label for="push-title">عنوان</label>
<input type="text" id="push-title" name="title" maxlength="80" required value="{{ old('title') }}" placeholder="کتاب تازه در ورق 📚">
<label for="push-body" style="margin-top:12px">متن</label>
<textarea id="push-body" name="body" maxlength="400" rows="3" required placeholder="«بوف کور» حالا در فروشگاه است؛ رایگان بخوانید.">{{ old('body') }}</textarea>

<label for="push-audience" style="margin-top:12px">برای چه کسانی</label>
@php($chosen = old('audience', $preset['audience']))
<select id="push-audience" name="audience" onchange="document.getElementById('push-detail-row').hidden=!['INSTALL','USER'].includes(this.value)">
@foreach($audiences as $key => $label)
<option value="{{ $key }}" @selected($chosen === $key)>{{ $label }}@isset($sizes[$key]) ({{ \App\Support\Fa::num($sizes[$key]) }} گوشی)@endisset</option>
@endforeach
</select>
<div id="push-detail-row" @if(! in_array($chosen, ['INSTALL', 'USER'], true)) hidden @endif style="margin-top:10px">
<label for="push-detail">شناسهٔ گوشی، یا کاربر (شماره موبایل، ایمیل یا نام کاربری)</label>
<input type="text" id="push-detail" name="detail" class="ltr" value="{{ old('detail', $preset['detail']) }}" placeholder="09121234567 · @username · شناسهٔ گوشی">
<p class="hint">شناسهٔ گوشی را در «آمار و رفتار کاربران ← گوشی‌ها» می‌بینید؛ دکمهٔ «اعلان به این گوشی» در صفحهٔ هر گوشی همین‌جا را پر می‌کند.</p>
</div>

<div class="grid g2" style="margin-top:12px;gap:12px">
<div><label for="push-book">با زدن روی اعلان، این کتاب باز شود <span class="muted">(اختیاری)</span></label>
<input type="text" id="push-book" name="book_id" class="ltr" value="{{ old('book_id') }}" placeholder="شناسهٔ کتاب، از صفحهٔ ویرایش کتاب"></div>
<div><label for="push-days">تا چند روز فرستاده شود</label>
<input type="number" id="push-days" name="days" min="1" max="30" value="{{ old('days', 7) }}">
<p class="hint">گوشی‌ای که در این مدت روشن نشود، اعلان را نمی‌گیرد.</p></div>
</div>
<div class="row" style="margin-top:14px"><button class="btn accent">{!! \App\Support\Icons::svg('bell') !!} فرستادن</button></div>
</form>

<div class="card">
<h3>چطور می‌رسد؟</h3>
<p style="margin-top:0">اپ (از نسخهٔ ۱.۳) روزی یک بار به سرور سر می‌زند (در پس‌زمینه، یا وقتی باز شود اگر آن روز هنوز سر نزده باشد). اعلان‌های تازه را همان موقع می‌گیرد و مثل هر اعلان اندروید نشان می‌دهد؛ پس رسیدن اعلان ممکن است تا یک روز طول بکشد.</p>
<p>به سرویس خارجی (مثل Firebase) نیازی نیست و روی گوشی‌های بدون سرویس‌های گوگل هم کار می‌کند.</p>
<p class="muted" style="margin-bottom:0">نسخه‌های قدیمی‌تر اپ اعلان را نمی‌گیرند؛ با به‌روزرسانی، اعلان‌های هنوز معتبر به آن‌ها هم می‌رسد. اندروید ۱۳ و بالاتر برای نشان دادن اعلان اجازهٔ خواننده را می‌خواهد.</p>
</div>
</div>

<div class="card"><h3>اعلان‌های فرستاده‌شده</h3>
<div class="tablewrap"><table><thead><tr><th>اعلان</th><th>برای</th><th class="num">گوشی</th><th class="num">رسید</th><th class="num">باز شد</th><th>زمان</th></tr></thead><tbody>
@forelse($history as $m)
<tr>
<td><b>{{ $m['title'] }}</b><br><span class="muted">{{ \Illuminate\Support\Str::limit($m['body'], 90) }}</span></td>
<td>{{ $m['audienceLabel'] }}@if($m['detail'])<br><span class="muted ltr">{{ \Illuminate\Support\Str::limit($m['detail'], 24) }}</span>@endif</td>
<td class="num">{{ number_format($m['recipients']) }}</td>
<td class="num">{{ number_format($m['delivered']) }}@if($m['recipients'])<br><span class="muted">{{ round($m['delivered'] / $m['recipients'] * 100) }}٪</span>@endif</td>
<td class="num">{{ number_format($m['opened']) }}@if($m['delivered'])<br><span class="muted">{{ round($m['opened'] / $m['delivered'] * 100) }}٪</span>@endif</td>
<td class="muted ltr" style="white-space:nowrap">{{ \App\Support\EventLabels::when($m['createdAt'], 'm-d H:i') }}@if($m['expiresAt'] < now()->getTimestampMs())<br>تمام شد@endif</td>
</tr>
@empty<tr><td colspan="6" class="empty">هنوز اعلانی فرستاده نشده است.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
