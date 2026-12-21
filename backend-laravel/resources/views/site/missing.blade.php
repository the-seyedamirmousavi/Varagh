@extends('site.layout')
@section('title', 'پیدا نشد · ورق')
@section('content')
<section class="wrap" style="margin-top:80px">
  <div class="glass rise" style="padding:56px 24px;text-align:center">
    <div style="font-size:56px">📚</div>
    <h1 style="font-size:32px;margin:10px 0">این صفحه پیدا نشد</h1>
    <p class="muted">شاید کتاب از فروشگاه برداشته شده باشد. کتاب‌های دیگر منتظرت هستند.</p>
    <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-top:22px">
      <a class="btn primary" href="{{ route('site.books') }}">دیدن کتاب‌ها</a>
      <a class="btn ghost" href="{{ route('site.home') }}">صفحهٔ اول</a>
    </div>
  </div>
</section>
@endsection
