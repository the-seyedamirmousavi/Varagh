@extends('panel.layout')
@section('title', 'افزودن خودکار')
@section('content')
<h2>افزودن خودکار کتاب</h2>
<form method="post" action="{{ route('panel.import.run') }}" enctype="multipart/form-data" class="card">@csrf
<p class="muted" style="margin-top:0">برای هر PDF یک کتاب ساخته می‌شود؛ عنوان، نویسنده و تعداد صفحه از خود فایل خوانده می‌شود (اگر نبود، از نام فایل). فایل‌های تکراری ردّ می‌شوند، پس اجرای دوباره بی‌خطر است. بعد از ساخته شدن، هر کتاب را می‌توانید ویرایش کنید.</p>
<div class="grid g2">
<div><label>چند فایل PDF را یک‌جا انتخاب کنید</label><input type="file" name="files[]" accept="application/pdf" multiple></div>
<div><label>یا مسیر یک پوشه روی همین سرور</label><input type="text" name="folder" class="ltr" placeholder="C:\Books\Output" value="{{ old('folder') }}"><div class="hint">همهٔ PDFهای داخل پوشه (تا دو سطح زیرپوشه) وارد می‌شوند. اگر کنار هر PDF تصویری هم‌نام یا cover.jpg باشد، جلد همان می‌شود.</div></div>
<div><label>قیمت همهٔ کتاب‌ها (ریال، ۰ = رایگان)</label><input type="text" name="price" value="0" inputmode="numeric"></div>
<div><label>نویسنده (اگر در فایل نبود)</label><input type="text" name="author" maxlength="200"></div>
</div>
<div style="margin-top:14px"><label>دسته‌ها</label><div class="checks">@foreach($categories as $c)<label><input type="checkbox" name="categories[]" value="{{ $c->slug }}"> {{ $c->name_fa }}</label>@endforeach</div></div>
<div class="checks" style="margin-top:14px"><label><input type="checkbox" name="publish" value="1"> بعد از ساخت، فوراً منتشر شوند</label></div>
<div class="row" style="margin-top:16px"><button class="btn">شروع افزودن</button></div>
</form>
@if(!empty($results))
<div class="card"><h3>نتیجه</h3>
<table><tr><th>فایل</th><th>عنوان</th><th>نتیجه</th></tr>
@foreach($results as $r)
<tr><td class="ltr">{{ $r['file'] }}</td><td>@if($r['bookId'])<a href="{{ route('panel.books.edit', $r['bookId']) }}">{{ $r['title'] }}</a>@else{{ $r['title'] }}@endif</td>
<td><span class="badge b-{{ ['created'=>'PUBLISHED','skipped'=>'PENDING','failed'=>'FAILED'][$r['status']] }}">{{ ['created'=>'ساخته شد','skipped'=>'تکراری، ردّ شد','failed'=>'ناموفق'][$r['status']] }}</span> <span class="muted">{{ $r['message'] }}</span></td></tr>
@endforeach</table></div>
@endif
<div class="card"><h3>از طریق API</h3>
<p class="muted">همین کار با API هم ممکن است: <code class="ltr">POST /v1/admin/books/import</code> (فایل‌ها در <code>files[]</code>) و <code class="ltr">POST /v1/admin/books/import-folder</code>. قیمت‌گذاری گروهی: <code class="ltr">POST /v1/admin/books/prices</code>.</p></div>
@endsection
