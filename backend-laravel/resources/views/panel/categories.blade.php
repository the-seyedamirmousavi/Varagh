@extends('panel.layout')
@section('title', 'دسته‌ها')
@section('content')
<h2>دسته‌ها (ژانرها)</h2>
<div class="card"><table><tr><th>شناسه</th><th>نام فارسی</th><th>نام انگلیسی</th><th>ترتیب</th><th>کتاب‌ها</th><th></th></tr>
@foreach($categories as $row)@php($c = $row['model'])
<tr><form method="post" action="{{ route('panel.categories.save') }}">@csrf<input type="hidden" name="id" value="{{ $c->id }}">
<td><input type="text" name="slug" value="{{ $c->slug }}" class="ltr"></td><td><input type="text" name="nameFa" value="{{ $c->name_fa }}"></td>
<td><input type="text" name="nameEn" value="{{ $c->name_en }}" class="ltr"></td><td><input type="number" name="sortOrder" value="{{ $c->sort_order }}" style="width:80px"></td>
<td>{{ $row['books'] }}</td><td class="row"><button class="btn ghost sm">ذخیره</button></form>
<form method="post" action="{{ route('panel.categories.delete', $c->id) }}" onsubmit="return confirm('این دسته حذف شود؟')">@csrf<button class="btn bad sm">حذف</button></form></td></tr>
@endforeach</table></div>
<form method="post" action="{{ route('panel.categories.save') }}" class="card">@csrf
<h3>دستهٔ جدید</h3><div class="grid g4">
<div><label>شناسه (انگلیسی)</label><input type="text" name="slug" class="ltr" placeholder="novel" required></div>
<div><label>نام فارسی</label><input type="text" name="nameFa" required></div>
<div><label>نام انگلیسی</label><input type="text" name="nameEn" class="ltr" required></div>
<div><label>ترتیب</label><input type="number" name="sortOrder" value="0"></div></div>
<div class="row" style="margin-top:12px"><button class="btn">افزودن</button></div></form>
@endsection
