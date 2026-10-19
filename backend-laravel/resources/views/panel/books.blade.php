@extends('panel.layout')
@section('title', 'کتاب‌ها')
@section('content')
<div class="row" style="justify-content:space-between;margin-bottom:12px"><h2 style="margin:0">کتاب‌ها</h2>
<div class="row"><a class="btn" href="{{ route('panel.books.create') }}">+ کتاب جدید</a><a class="btn ghost" href="{{ route('panel.import') }}">افزودن خودکار</a></div></div>
<form class="card row" method="get">
<input type="search" name="q" value="{{ $q }}" placeholder="جستجوی عنوان یا نویسنده" style="max-width:320px">
<select name="status" style="max-width:180px"><option value="">همه وضعیت‌ها</option>@foreach(['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'] as $v=>$l)<option value="{{ $v }}" @selected($status===$v)>{{ $l }}</option>@endforeach</select>
<button class="btn ghost" type="submit">فیلتر</button></form>

<form method="post" action="{{ route('panel.books.prices') }}" class="card">@csrf
<h3>قیمت‌گذاری گروهی</h3>
<p class="muted" style="margin-top:0">کتاب‌های موردنظر را در جدول زیر تیک بزنید، بعد روش قیمت را انتخاب کنید.</p>
<div class="row">
<select name="mode" id="mode" style="max-width:240px" onchange="document.getElementById('amt').style.display=this.value==='SET'?'':'none';document.getElementById('pct').style.display=this.value==='PERCENT'?'':'none'">
<option value="SET">قیمت ثابت (ریال)</option><option value="FREE">رایگان</option><option value="PERCENT">افزایش/کاهش درصدی</option></select>
<input id="amt" type="text" name="amount" placeholder="مثلاً 150000" style="max-width:200px">
<input id="pct" type="number" step="0.1" name="percent" placeholder="مثلاً 10 یا -20" style="max-width:160px;display:none">
<button class="btn" type="submit">اعمال روی کتاب‌های انتخاب‌شده</button></div>
<table style="margin-top:14px"><tr><th style="width:36px"><input type="checkbox" onclick="document.querySelectorAll('.pick').forEach(c=>c.checked=this.checked)"></th><th>عنوان</th><th>نویسنده</th><th>قیمت (ریال)</th><th>فایل‌ها</th><th>وضعیت</th><th></th></tr>
@forelse($result['items'] as $b)
<tr><td><input class="pick" type="checkbox" name="ids[]" value="{{ $b['id'] }}"></td>
<td><a href="{{ route('panel.books.edit', $b['id']) }}"><b>{{ $b['title'] }}</b></a></td><td class="muted">{{ $b['author'] ?? '' }}</td>
<td>{{ $b['priceAmount'] === 0 ? 'رایگان' : number_format($b['priceAmount']) }}</td>
<td class="muted">{{ $b['hasPdf'] ? 'PDF' : '' }} {{ $b['audiobookAvailable'] ? '· صوتی' : '' }} {{ $b['hasCover'] ? '· جلد' : '' }}</td>
<td><span class="badge b-{{ $b['status'] }}">{{ ['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'][$b['status']] }}</span></td>
<td><a class="btn ghost sm" href="{{ route('panel.books.edit', $b['id']) }}">ویرایش</a></td></tr>
@empty<tr><td colspan="7" class="muted">کتابی پیدا نشد.</td></tr>@endforelse
</table>
</form>
@include('panel.pager', ['page' => $result['page'], 'pages' => $result['totalPages'], 'query' => ['q' => $q, 'status' => $status]])
@endsection
