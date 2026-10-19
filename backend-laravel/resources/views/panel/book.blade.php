@extends('panel.layout')
@php($editing = $book !== null)
@php($pdf = $book['pdf'] ?? null)
@section('title', $editing ? 'ویرایش کتاب' : 'کتاب جدید')
@section('content')
<div class="row" style="justify-content:space-between;margin-bottom:12px">
<h2 style="margin:0">{{ $editing ? 'ویرایش: '.$book['title'] : 'کتاب جدید' }}</h2>
<div class="row"><a class="btn ghost" href="{{ route('panel.books') }}">بازگشت به فهرست</a>
@if($editing)<span class="badge b-{{ $book['status'] }}">{{ ['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'][$book['status']] }}</span>@endif</div></div>

<form method="post" action="{{ $editing ? route('panel.books.update', $book['id']) : route('panel.books.store') }}" class="card">@csrf
<h3>مشخصات و قیمت</h3>
<div class="grid g2">
<div><label>عنوان *</label><input type="text" name="title" value="{{ old('title', $book['title'] ?? '') }}" required maxlength="300"></div>
<div><label>نویسنده</label><input type="text" name="author" value="{{ old('author', $book['author'] ?? '') }}" maxlength="200"></div>
<div><label>قیمت (ریال، ۰ = رایگان)</label><input type="text" name="priceAmount" value="{{ old('priceAmount', $book['priceAmount'] ?? 0) }}" inputmode="numeric">
<div class="hint">برای تومان، یک صفر اضافه کنید: ۵۰ هزار تومان = 500000 ریال</div></div>
<div><label>واحد پول</label><input type="text" name="priceCurrency" value="{{ old('priceCurrency', $book['priceCurrency'] ?? config('varagh.store.default_currency')) }}" maxlength="3" class="ltr"></div>
<div><label>زبان</label><input type="text" name="language" value="{{ old('language', $book['language'] ?? 'fa') }}" maxlength="3" class="ltr"></div>
<div><label>تعداد صفحه</label><input type="number" name="pageCount" min="1" value="{{ old('pageCount', $book['pageCount'] ?? '') }}"></div>
</div>
<div style="margin-top:14px"><label>توضیحات</label><textarea name="description">{{ old('description', $book['description'] ?? '') }}</textarea></div>
<div style="margin-top:14px"><label>دسته‌ها</label><div class="checks">
@php($chosen = old('categories', $book['categories'] ?? []))
@forelse($categories as $c)<label><input type="checkbox" name="categories[]" value="{{ $c->slug }}" @checked(in_array($c->slug, $chosen, true))> {{ $c->name_fa }}</label>@empty<span class="muted">هنوز دسته‌ای ندارید؛ از بخش «دسته‌ها» بسازید.</span>@endforelse
</div></div>
<div class="grid g2" style="margin-top:14px">
<div><label>برچسب‌ها (با ویرگول جدا کنید)</label><input type="text" name="tags" value="{{ old('tags', implode(', ', $book['tags'] ?? [])) }}"></div>
<div class="checks" style="align-items:flex-end">
<label><input type="checkbox" name="featured" value="1" @checked(old('featured', $book['featured'] ?? false))> کتاب ویژه (در صفحهٔ اول فروشگاه)</label>
@if($editing)<input type="hidden" name="audiobook_present" value="1"><label><input type="checkbox" name="audiobookEnabled" value="1" @checked(old('audiobookEnabled', $book['audiobookEnabled'] ?? false))> نسخهٔ صوتی فعال باشد</label>@endif
</div></div>
<div class="row" style="margin-top:16px"><button class="btn" type="submit">{{ $editing ? 'ذخیرهٔ تغییرات' : 'ساخت کتاب (پیش‌نویس)' }}</button></div>
</form>

@if($editing)
<div class="card"><h3>انتشار</h3>
<div class="row">
@if($book['status'] !== 'PUBLISHED')<form method="post" action="{{ route('panel.books.status', [$book['id'], 'publish']) }}">@csrf<button class="btn ok">انتشار در فروشگاه</button></form>@endif
@if($book['status'] === 'PUBLISHED')<form method="post" action="{{ route('panel.books.status', [$book['id'], 'unpublish']) }}">@csrf<button class="btn ghost">برداشتن از فروشگاه</button></form>@endif
@if($book['status'] !== 'ARCHIVED')<form method="post" action="{{ route('panel.books.status', [$book['id'], 'archive']) }}">@csrf<button class="btn ghost">بایگانی</button></form>@endif
<form method="post" action="{{ route('panel.books.delete', $book['id']) }}" onsubmit="return confirm('این کتاب برای همیشه حذف شود؟ (فقط کتاب‌هایی که هیچ‌وقت فروخته نشده‌اند حذف می‌شوند)')">@csrf<button class="btn bad">حذف کتاب</button></form>
</div>
<p class="hint">برای انتشار، کتاب باید دست‌کم یک فایل PDF یا یک نسخهٔ صوتی فعال داشته باشد. کتاب برداشته‌شده یا بایگانی‌شده برای خریداران قبلی در دسترس می‌ماند.</p></div>

<div class="grid g2">
<div class="card"><h3>فایل PDF</h3>
@if($pdf)<p>نسخهٔ {{ $book['contentVersion'] }} · {{ number_format($pdf['sizeBytes'] / 1048576, 2) }} مگابایت<br><span class="muted ltr">SHA-256: {{ $pdf['sha256'] }}</span></p>@else<p class="muted">هنوز فایلی بارگذاری نشده است.</p>@endif
<form method="post" action="{{ route('panel.books.pdf', $book['id']) }}" enctype="multipart/form-data">@csrf
<input type="file" name="file" accept="application/pdf" required><div class="row" style="margin-top:10px"><button class="btn">{{ $pdf ? 'جایگزینی فایل' : 'بارگذاری PDF' }}</button></div></form>
@if($pdf)<form method="post" action="{{ route('panel.books.pdf.remove', $book['id']) }}" style="margin-top:8px" onsubmit="return confirm('فایل PDF حذف شود؟')">@csrf<button class="btn ghost sm">حذف فایل</button></form>@endif
</div>
<div class="card"><h3>جلد</h3>
<div class="row">@if($book['hasCover'])<img class="cover" src="{{ route('panel.books.cover.show', $book['id']) }}?v={{ $book['version'] }}" alt="">@else<div class="cover"></div>@endif
<form method="post" action="{{ route('panel.books.cover', $book['id']) }}" enctype="multipart/form-data" style="flex:1">@csrf
<input type="file" name="file" accept="image/jpeg,image/png,image/webp" required><div class="hint">JPEG، PNG یا WebP؛ حداکثر ۵ مگابایت</div>
<div class="row" style="margin-top:10px"><button class="btn">بارگذاری جلد</button></div></form></div>
<form method="post" action="{{ route('panel.books.cover.generate', $book['id']) }}" style="margin-top:12px">@csrf<button class="btn ghost sm">🎨 ساخت جلد تصادفی (گرادیان و حباب‌ها)</button>
<div class="hint">اگر جلدی بارگذاری نکنید، خودکار یکی ساخته می‌شود؛ با هر بار زدن این دکمه یک طرح تازه می‌گیرید.</div></form></div>
</div>

<div class="card"><h3>نسخهٔ صوتی ({{ count($book['tracks']) }} بخش · {{ gmdate('H:i:s', intdiv($book['audioTotalDurationMs'] ?? 0, 1000)) }})</h3>
@if(count($book['tracks']))
<form method="post" action="{{ route('panel.books.tracks.order', $book['id']) }}">@csrf
<table><tr><th style="width:80px">ترتیب</th><th>عنوان</th><th>مدت</th><th>حجم</th><th>فصل‌ها</th><th></th></tr>
@foreach($book['tracks'] as $t)
<tr><td><input type="number" name="position[{{ $t['id'] }}]" value="{{ $t['position'] }}" style="width:70px"></td>
<td>{{ $t['title'] }}</td><td class="ltr">{{ gmdate('H:i:s', intdiv($t['durationMs'], 1000)) }}</td><td>{{ number_format($t['sizeBytes'] / 1048576, 1) }} MB</td><td>{{ count($t['chapters']) }}</td>
<td><button class="btn ghost sm" form="del-{{ $t['id'] }}" type="submit" onclick="return confirm('این بخش حذف شود؟')">حذف</button></td></tr>
@endforeach</table>
<div class="row" style="margin-top:10px"><button class="btn ghost">ذخیرهٔ ترتیب</button></div></form>
@foreach($book['tracks'] as $t)<form id="del-{{ $t['id'] }}" method="post" action="{{ route('panel.books.tracks.delete', [$book['id'], $t['id']]) }}">@csrf</form>@endforeach
@else<p class="muted">کتاب صوتی ندارد.</p>@endif
<h3 style="margin-top:18px">افزودن بخش صوتی</h3>
<form method="post" action="{{ route('panel.books.tracks.add', $book['id']) }}" enctype="multipart/form-data">@csrf
<div class="grid g2"><div><label>فایل صوتی (MP3، M4A، OGG، FLAC یا WAV)</label><input type="file" name="file" accept="audio/*" required></div>
<div><label>عنوان بخش</label><input type="text" name="title" required maxlength="200"></div>
<div class="row"><div><label>مدت (دقیقه)</label><input type="number" name="minutes" min="0" value="0" style="width:110px"></div><div><label>ثانیه</label><input type="number" name="seconds" min="0" max="59" value="0" style="width:100px"></div></div>
<div><label>فصل‌ها (اختیاری)</label><textarea name="chapters" placeholder="00:00 مقدمه&#10;12:30 فصل اول"></textarea><div class="hint">هر خط: زمان شروع و عنوان فصل</div></div></div>
<div class="row" style="margin-top:10px"><button class="btn">افزودن</button></div></form></div>
<div class="card"><h3>کاربران این کتاب <small>همه کسانی که خریده‌اند، هدیه گرفته‌اند یا دسترسی‌شان بسته شده</small></h3>
<div class="tablewrap"><table><thead><tr><th>کاربر</th><th>وضعیت</th><th>منبع</th><th>دلیل</th><th></th></tr></thead><tbody>
@php($statusLabel = ['ACTIVE' => 'دسترسی دارد', 'BLOCKED' => 'بسته‌شده توسط مدیر', 'REVOKED' => 'لغو شده (بازپرداخت)'])
@php($sourceLabel = ['PURCHASE' => 'خرید', 'FREE' => 'رایگان', 'ADMIN_GRANT' => 'هدیهٔ مدیر', 'ADMIN_BLOCK' => 'بستن دستی'])
@forelse($access as $a)
<tr><td class="ltr"><a href="{{ route('panel.users.show', $a['userId']) }}">{{ $a['user'] ?? $a['userId'] }}</a></td>
<td><span class="badge b-{{ $a['status'] }}">{{ $statusLabel[$a['status']] ?? $a['status'] }}</span></td>
<td class="muted">{{ $sourceLabel[$a['source']] ?? $a['source'] }}</td><td class="muted">{{ $a['reason'] }}</td>
<td>@if($a['status'] === 'BLOCKED')
<form method="post" action="{{ route('panel.users.unblock', $a['userId']) }}">@csrf<input type="hidden" name="bookId" value="{{ $book['id'] }}"><button class="btn ok sm">باز کردن دسترسی</button></form>
@else
<form method="post" action="{{ route('panel.users.block', $a['userId']) }}" class="row" onsubmit="return confirm('دسترسی این کاربر به این کتاب بسته شود؟')">@csrf<input type="hidden" name="bookId" value="{{ $book['id'] }}"><input type="text" name="reason" placeholder="دلیل (اختیاری)" style="width:150px"><button class="btn bad sm">بستن دسترسی</button></form>
@endif</td></tr>
@empty<tr><td colspan="5" class="empty">هنوز کسی این کتاب را نخریده یا نگرفته است.</td></tr>@endforelse
</tbody></table></div>
<p class="hint">برای بستن دسترسی کاربری که کتاب را ندارد (مثلاً کتاب رایگان)، از صفحهٔ خود کاربر در بخش «کاربران» استفاده کنید.</p></div>
@endif
@endsection
