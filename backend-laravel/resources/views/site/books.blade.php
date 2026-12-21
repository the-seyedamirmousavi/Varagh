@extends('site.layout')
@section('title', ($category ? ($category['nameFa'] ?: $category['nameEn']).' · ' : '').'کتاب‌های ورق'.($page ? ' · صفحه '.($page+1) : ''))
@section('description', 'کتاب‌های فروشگاه ورق را ببینید: رایگان، چندزبانه و صوتی. برای خواندن، ورق را مستقیم دریافت کنید.')

@section('style')
.head{padding:48px 0 10px}
.head h1{font-size:clamp(30px,4vw,44px)}
.search{display:flex;gap:10px;padding:8px;margin:22px 0 16px;border-radius:999px}
.search input{flex:1;min-width:0;border:0;background:transparent;font:inherit;font-size:17px;color:var(--ink);padding:8px 18px;outline:none}
.cats{display:flex;gap:8px;overflow-x:auto;padding-bottom:6px;scrollbar-width:thin}
.cats a{white-space:nowrap;padding:8px 18px;border-radius:999px;background:var(--glass-strong);border:1px solid var(--edge);font-weight:500}
.cats a.on{background:var(--char);color:var(--bg);border-color:transparent}
.pager{display:flex;justify-content:center;align-items:center;gap:14px;margin-top:42px}
.empty{text-align:center;padding:60px 20px}
.empty div{font-size:46px}
@endsection

@section('content')
<section class="wrap head">
  <h1 class="rise">{{ $category ? ($category['nameFa'] ?: $category['nameEn']) : 'کتاب‌ها' }}</h1>
  <p class="muted rise" style="margin:6px 0 0">{{ \App\Support\Fa::num($total) }} کتاب{{ $q !== '' ? ' برای «'.$q.'»' : '' }}؛ هر کدام را دوست داشتی، در اپ ورق بخوان.</p>
  <form class="search glass rise" method="get" action="{{ route('site.books') }}" role="search">
    @if($category)<input type="hidden" name="category" value="{{ $category['slug'] }}">@endif
    <input type="search" name="q" value="{{ $q }}" placeholder="نام کتاب یا نویسنده…" aria-label="جست‌وجو">
    <button class="btn primary sm">جست‌وجو</button>
  </form>
  @if(count($categories))
  <div class="cats rise">
    <a href="{{ route('site.books', array_filter(['q' => $q])) }}" class="{{ $category ? '' : 'on' }}">همه</a>
    @foreach($categories as $c)<a href="{{ route('site.books', array_filter(['category' => $c['slug'], 'q' => $q])) }}" class="{{ ($category['slug'] ?? null) === $c['slug'] ? 'on' : '' }}">{{ $c['nameFa'] ?: $c['nameEn'] }}</a>@endforeach
  </div>
  @endif
</section>

<section class="wrap" style="margin-top:30px">
  @if(count($books))
    <div class="books">@foreach($books as $b)@include('site._book', ['b' => $b])@endforeach</div>
    @if($totalPages > 1)
    <div class="pager" role="navigation" aria-label="صفحه‌های کتاب‌ها">
      @if($page > 0)<a class="btn ghost sm" href="{{ route('site.books', array_filter(['q' => $q, 'category' => $category['slug'] ?? null, 'page' => $page - 1])) }}">→ قبلی</a>@endif
      <span class="muted">صفحهٔ {{ \App\Support\Fa::num($page + 1) }} از {{ \App\Support\Fa::num($totalPages) }}</span>
      @if($page + 1 < $totalPages)<a class="btn ghost sm" href="{{ route('site.books', array_filter(['q' => $q, 'category' => $category['slug'] ?? null, 'page' => $page + 1])) }}">بعدی ←</a>@endif
    </div>
    @endif
  @else
    <div class="empty glass"><div>🔎</div><h2>کتابی پیدا نشد</h2><p class="muted">با کلمهٔ دیگری بگرد، یا <a href="{{ route('site.books') }}" style="color:var(--deep);font-weight:700">همهٔ کتاب‌ها</a> را ببین.</p></div>
  @endif
</section>
@endsection
