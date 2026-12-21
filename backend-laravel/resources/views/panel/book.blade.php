@extends('panel.layout')
@php($editing = $book !== null)
@php($pdf = $book['pdf'] ?? null)
@section('title', $editing ? 'ویرایش کتاب' : 'کتاب جدید')
@section('content')
<div class="row" style="justify-content:space-between;margin-bottom:12px">
<h2 style="margin:0">{{ $editing ? 'ویرایش: '.$book['title'] : 'کتاب جدید' }}</h2>
<div class="row"><a class="btn ghost" href="{{ route('panel.books') }}">بازگشت به فهرست</a>
@if($editing)<span class="badge b-{{ $book['status'] }}">{{ ['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'][$book['status']] }}</span>@endif</div></div>

{{-- what was typed comes back only after this form's own failed save, never another form's (an edition's title or language) --}}
@php($old = fn ($key, $default = null) => old('_form') === 'book' ? old($key, $default) : $default)
<form method="post" action="{{ $editing ? route('panel.books.update', $book['id']) : route('panel.books.store') }}" class="card">@csrf<input type="hidden" name="_form" value="book">
<h3>مشخصات و دسترسی</h3>
<div class="grid g2">
<div><label>عنوان *</label><input type="text" name="title" value="{{ $old('title', $book['title'] ?? '') }}" required maxlength="300"></div>
<div><label>نویسنده</label><input type="text" name="author" value="{{ $old('author', $book['author'] ?? '') }}" maxlength="200"></div>
@php($bookAccess = $old('access', $book['access'] ?? 'FREE'))
<div><label>چه کسانی بخوانند؟</label><div class="row" style="gap:16px;margin-top:6px">
<label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="access" value="FREE" @checked($bookAccess === 'FREE') style="width:auto"> رایگان برای همه</label>
<label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="access" value="GOLD" @checked($bookAccess === 'GOLD') style="width:auto"> 👑 فقط اعضای طلایی</label></div>
<div class="hint">کتاب‌ها فروخته نمی‌شوند. دقیقه‌هایی که اعضای طلایی کتاب طلایی را می‌خوانند یا گوش می‌دهند «بازدید طلایی» ثبت می‌شود.</div></div>
@php($lang = $old('language', $book['language'] ?? 'fa'))
<div><label>زبان اصلی کتاب</label><select name="language">
@foreach(\App\Support\Languages::NAMES as $code => $name)<option value="{{ $code }}" @selected($lang === $code)>{{ $name }}</option>@endforeach
@if(! array_key_exists($lang, \App\Support\Languages::NAMES))<option value="{{ $lang }}" selected>{{ $lang }}</option>@endif
</select><div class="hint">زبانِ همان «فایل PDF» اصلی. ترجمه‌ها را بعد از ذخیره، در بخش «زبان‌های دیگر این کتاب» اضافه کنید.</div></div>
<div><label>تعداد صفحه</label><input type="number" name="pageCount" min="1" value="{{ $old('pageCount', $book['pageCount'] ?? '') }}"></div>
</div>
<div style="margin-top:14px"><label>توضیحات</label><textarea name="description">{{ $old('description', $book['description'] ?? '') }}</textarea></div>
<div style="margin-top:14px"><label>دسته‌ها</label><div class="checks">
@php($chosen = $old('categories', $book['categories'] ?? []))
@forelse($categories as $c)<label><input type="checkbox" name="categories[]" value="{{ $c->slug }}" @checked(in_array($c->slug, $chosen, true))> {{ $c->name_fa }}</label>@empty<span class="muted">هنوز دسته‌ای ندارید؛ از بخش «دسته‌ها» بسازید.</span>@endforelse
</div></div>
<div class="grid g2" style="margin-top:14px">
<div><label>برچسب‌ها (با ویرگول جدا کنید)</label><input type="text" name="tags" value="{{ $old('tags', implode(', ', $book['tags'] ?? [])) }}"></div>
<div class="checks" style="align-items:flex-end">
<label><input type="checkbox" name="featured" value="1" @checked($old('featured', $book['featured'] ?? false))> کتاب ویژه (در صفحهٔ اول فروشگاه)</label>
@if($editing)<input type="hidden" name="audiobook_present" value="1"><label><input type="checkbox" name="audiobookEnabled" value="1" @checked($old('audiobookEnabled', $book['audiobookEnabled'] ?? false))> نسخهٔ صوتی فعال باشد</label>@endif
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
<p class="hint">برای انتشار، کتاب باید دست‌کم یک فایل PDF یا یک نسخهٔ صوتی فعال داشته باشد. کتاب برداشته‌شده یا بایگانی‌شده برای کسانی که پیش‌تر آن را داشتند در دسترس می‌ماند.</p></div>

<div class="grid g2">
<div class="card"><h3>فایل PDF</h3>
@if($pdf)<p>نسخهٔ {{ $book['contentVersion'] }} · {{ number_format($pdf['sizeBytes'] / 1048576, 2) }} مگابایت</p>@else<p class="muted">هنوز فایلی بارگذاری نشده است.</p>@endif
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

@php($posters = collect($book['posters'] ?? [])->keyBy('language'))
<div class="card"><h3>🖼 پوسترهای بنر</h3>
<p class="hint">این تصویرها در بنر بالای فروشگاه اپ نشان داده می‌شوند. هر بازدیدکننده پوستر زبان کشور خودش را می‌بیند (از روی IP):
ایران، افغانستان و تاجیکستان ← فارسی؛ روسیه، بلاروس، قزاقستان و قرقیزستان ← روسی؛ بقیه ← انگلیسی. اگر پوستر آن زبان نباشد، انگلیسی و بعد فارسی نشان داده می‌شود.
اندازهٔ پیشنهادی ۱۲۰۰×۶۰۰ (افقی، نسبت ۲ به ۱)، JPEG یا PNG یا WebP تا ۸ مگابایت.</p>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:14px">
@foreach(array_unique(array_merge(['fa', 'en', 'ru'], $posters->keys()->all())) as $lang)
  @php($p = $posters->get($lang))
  <div style="border:1px solid var(--line);border-radius:14px;padding:12px">
    <b>{{ \App\Support\Languages::name($lang) }}</b>
    @if($p)<img src="{{ route('panel.books.posters.show', [$book['id'], $lang]) }}?v={{ $p['version'] }}" alt="" style="display:block;width:100%;aspect-ratio:2;object-fit:cover;border-radius:10px;margin:8px 0">
    @else<div class="muted" style="width:100%;aspect-ratio:2;border-radius:10px;margin:8px 0;background:var(--soft);display:flex;align-items:center;justify-content:center;font-size:13px">هنوز پوستری ندارد</div>@endif
    <form method="post" action="{{ route('panel.books.posters', $book['id']) }}" enctype="multipart/form-data">@csrf
      <input type="hidden" name="language" value="{{ $lang }}">
      <input type="file" name="file" accept="image/jpeg,image/png,image/webp" required>
      <div class="row" style="margin-top:8px"><button class="btn sm">{{ $p ? 'جایگزینی' : 'بارگذاری' }}</button></div>
    </form>
    @if($p)<form method="post" action="{{ route('panel.books.posters.remove', [$book['id'], $lang]) }}" style="margin-top:6px" onsubmit="return confirm('این پوستر حذف شود؟')">@csrf<button class="btn ghost sm">حذف</button></form>@endif
  </div>
@endforeach
</div>
<form method="post" action="{{ route('panel.books.posters', $book['id']) }}" enctype="multipart/form-data" style="margin-top:12px" class="row">@csrf
  <select name="language" required style="max-width:220px"><option value="">پوستر برای زبان دیگر…</option>
  @foreach(\App\Support\Languages::NAMES as $code => $name)@if(! in_array($code, ['fa', 'en', 'ru'], true))<option value="{{ $code }}">{{ $name }}</option>@endif @endforeach</select>
  <input type="file" name="file" accept="image/jpeg,image/png,image/webp" required style="max-width:260px">
  <button class="btn ghost sm">افزودن</button>
</form>
<div class="hint" style="margin-top:8px">کشور بازدیدکننده با پایگاه دادهٔ «IP to Country Lite» از <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a> تشخیص داده می‌شود.</div>
</div>

@php($editions = $book['editions'] ?? [])
@php($original = $book['language'] ?? 'fa')
<div class="card"><h3>🌐 زبان‌های دیگر این کتاب</h3>
<p class="hint">هر کسی که به کتاب دسترسی دارد، می‌تواند در اپ زبان دلخواهش را انتخاب کند و همان را دانلود کند. زبان اصلی کتاب
«{{ \App\Support\Languages::name($original) }}» است و فایلش همان «فایل PDF» بالاست؛ اینجا نسخه‌های زبان‌های دیگر را اضافه کنید.</p>
@if($editions === [])<p class="muted">هنوز نسخه‌ای به زبان دیگر اضافه نشده است.</p>@else
<div class="tablewrap"><table><thead><tr><th>زبان</th><th>عنوان در این زبان</th><th>صفحه</th><th>حجم</th><th></th></tr></thead><tbody>
@foreach($editions as $e)
<tr><td>{{ \App\Support\Languages::name($e['language']) }} <span class="muted ltr">{{ $e['language'] }}</span></td>
<td>{{ $e['title'] ?? '—' }}</td><td>{{ $e['pageCount'] ?? '—' }}</td><td>{{ number_format($e['sizeBytes'] / 1048576, 2) }} مگابایت</td>
<td>
<form method="post" action="{{ route('panel.books.cover', $book['id']) }}" enctype="multipart/form-data">@csrf
<input type="hidden" name="language" value="{{ $e['language'] }}">
<input type="file" name="file" accept="image/png,image/jpeg,image/webp" aria-label="جلد {{ $e['language'] }}" required>
<button class="btn ghost sm">بارگذاری جلد این زبان</button>
</form>
<form method="post" action="{{ route('panel.books.editions.remove', [$book['id'], $e['language']]) }}" onsubmit="return confirm('نسخهٔ این زبان حذف شود؟')">@csrf<button class="btn ghost sm">حذف</button></form></td></tr>
@endforeach
</tbody></table></div>@endif
<form method="post" action="{{ route('panel.books.editions', $book['id']) }}" enctype="multipart/form-data" style="margin-top:12px">@csrf
<div class="grid g2">
<div><label>زبان</label><select name="language" required onchange="this.form.language_other.style.display = this.value === 'other' ? '' : 'none'">
<option value="">انتخاب کنید…</option>
@foreach(\App\Support\Languages::NAMES as $code => $name)@if($code !== $original)<option value="{{ $code }}">{{ $name }}</option>@endif @endforeach
<option value="other">زبان دیگر (کد را بنویسید)</option></select>
<input type="text" name="language_other" placeholder="مثلاً pt-BR" class="ltr" style="display:none;margin-top:6px" maxlength="12"></div>
<div><label>عنوان کتاب در این زبان (اختیاری)</label><input type="text" name="title" maxlength="300" placeholder="مثلاً One Hundred Years of Solitude"></div>
</div>
<div><label for="edition-author">نام نویسنده در این زبان</label><input id="edition-author" name="author" maxlength="200"></div>
<div><label for="edition-description">معرفی در این زبان</label><textarea id="edition-description" name="description" maxlength="20000"></textarea></div>
<input type="file" name="file" accept="application/pdf" required style="margin-top:10px">
<div class="hint">اگر این زبان قبلاً اضافه شده باشد، فایلش جایگزین می‌شود.</div>
<div class="row" style="margin-top:10px"><button class="btn">افزودن نسخهٔ این زبان</button></div></form>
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
<form method="post" action="{{ route('panel.books.tracks.add', $book['id']) }}" enctype="multipart/form-data" id="track-form">@csrf
<div class="grid g2"><div><label>فایل صوتی (MP3، M4A، OGG، FLAC یا WAV)</label><input type="file" name="file" accept="audio/*" required></div>
<div><label>عنوان بخش</label><input type="text" name="title" required maxlength="200" placeholder="از نام فایل پر می‌شود"></div>
<div class="row"><div><label>مدت (دقیقه)</label><input type="number" name="minutes" min="0" value="0" style="width:110px"></div><div><label>ثانیه</label><input type="number" name="seconds" min="0" max="59" value="0" style="width:100px"></div><div class="hint" style="align-self:end">بعد از انتخاب فایل خودکار پر می‌شود</div></div>
<div><label>فصل‌ها (اختیاری)</label><textarea name="chapters" placeholder="00:00 مقدمه&#10;12:30 فصل اول"></textarea><div class="hint">هر خط: زمان شروع و عنوان فصل</div></div></div>
<div class="row" style="margin-top:10px"><button class="btn">افزودن</button></div></form>
<script>
// The part's title from the file name and its length from the file itself: nothing to look up by hand.
(function () {
  const form = document.getElementById('track-form');
  if (!form) return;
  form.file.addEventListener('change', function () {
    const f = this.files && this.files[0];
    if (!f) return;
    const t = form.elements['title'];
    if (!t.value) t.value = f.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ');
    const audio = new Audio();
    audio.preload = 'metadata';
    audio.onloadedmetadata = function () {
      const s = Math.round(audio.duration || 0);
      if (s > 0) { form.minutes.value = Math.floor(s / 60); form.seconds.value = s % 60; }
      URL.revokeObjectURL(audio.src);
    };
    audio.src = URL.createObjectURL(f);
  });
})();
</script></div>
<div class="card"><h3>کاربران این کتاب <small>کسانی که کتاب را هدیه گرفته‌اند، پیش‌تر خریده بودند یا دسترسی‌شان بسته شده</small></h3>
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
@empty<tr><td colspan="5" class="empty">هنوز دسترسی جداگانه‌ای برای این کتاب ثبت نشده است.</td></tr>@endforelse
</tbody></table></div>
<p class="hint">برای بستن دسترسی کاربری که کتاب را ندارد (مثلاً کتاب رایگان)، از صفحهٔ خود کاربر در بخش «کاربران» استفاده کنید.</p></div>
@endif
@endsection
