@extends('site.layout')
@php($fa = fn ($n) => \App\Support\Fa::num($n))
@php($editions = $book['editions'] ?? [])
@php($free = ($book['access'] ?? 'FREE') === 'FREE')
@section('title', $book['title'].(isset($book['author']) ? ' · '.$book['author'] : '').' · ورق')
@section('description', \Illuminate\Support\Str::limit(strip_tags($book['description'] ?? ('کتاب «'.$book['title'].'» را در اپ ورق بخوانید.')), 180))
@isset($book['coverUrl'])@section('og_image', $book['coverUrl'])@endisset

@section('style')
.bk{position:relative;margin-top:-80px;padding-top:120px;padding-bottom:20px;isolation:isolate}
.bk .backdrop{position:absolute;inset:0;z-index:-1;overflow:hidden;
-webkit-mask-image:linear-gradient(to bottom,#000 35%,transparent);mask-image:linear-gradient(to bottom,#000 35%,transparent)}
.bk .backdrop i{position:absolute;inset:-10%;background-size:cover;background-position:center;filter:blur(60px) saturate(140%);opacity:.55}
.bk .grid{display:grid;grid-template-columns:300px 1fr;gap:48px;align-items:start}
.bk .cover{width:100%;border-radius:20px;font-size:22px;box-shadow:0 40px 70px -30px rgba(10,20,15,.6)}
.bk h1{font-size:clamp(28px,4vw,46px);margin:12px 0 4px}
.bk .by{font-size:19px;color:var(--sub)}
.pills{display:flex;flex-wrap:wrap;gap:8px;margin:20px 0}
.buy{padding:24px;margin-top:8px;display:flex;gap:22px;align-items:center;flex-wrap:wrap}
.buy .price{font-size:26px;font-weight:700}
.buy .price del{font-size:16px;color:var(--sub);font-weight:400;margin-inline-start:8px}
.langs{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:14px}
.lang{padding:18px 20px}
.lang b{font-size:18px;display:block}
.desc{font-size:17px;white-space:pre-line}
.scanbox{display:flex;gap:18px;align-items:center;padding:20px}
.scanbox .qr{width:120px;padding:10px;border-radius:16px}
@media (max-width:820px){.bk{padding-top:100px}.bk .grid{grid-template-columns:1fr;gap:26px;text-align:center}.bk .cover{width:min(240px,64vw);margin-inline:auto}
.pills,.buy{justify-content:center}.scanbox{display:none}}
@endsection

@section('content')
<section class="bk">
  @isset($book['coverUrl'])<div class="backdrop"><i style="background-image:url('{{ \App\Support\SiteCovers::small($book['coverUrl']) }}')"></i></div>@endisset
  <div class="wrap grid">
    <div class="rise">
      <div class="cover">{{ $book['title'] }}@isset($book['coverUrl'])@include('site._cover', ['entry'=>$book, 'large'=>true])@endisset</div>
    </div>
    <div class="rise">
      @if(!empty($book['categories']))<a class="chip" href="{{ route('site.books', ['category' => $book['categories'][0]['slug']]) }}">{{ $book['categories'][0]['nameFa'] ?: $book['categories'][0]['nameEn'] }}</a>@endif
      <h1>{{ $book['title'] }}</h1>
      @if(!empty($book['author']))<div class="by">نوشتهٔ {{ $book['author'] }}</div>@endif
      <div class="pills">
        @if(!empty($book['pageCount']))<span class="pill">📄 {{ $fa($book['pageCount']) }} صفحه</span>@endif
        @if(count($editions) > 1 || (count($editions) === 1 && empty($editions[0]['original'])))<span class="pill">🌐 {{ $fa(count($editions)) }} زبان</span>@else<span class="pill">🌐 {{ \App\Support\Languages::name($book['language'] ?? 'fa') }}</span>@endif
        @if(!empty($book['hasAudiobook']))<span class="pill">🎧 نسخهٔ صوتی</span>@endif
        @if(!empty($book['hasPdf']))<span class="pill">📖 کتاب PDF</span>@endif
      </div>
      <div class="buy glass">
        <div>
          @if(($book['access'] ?? '') === 'PAID')
          <div class="price">خرید در اپلیکیشن ورق</div>
          @else
          <div class="price">{{ $free ? 'رایگان' : 'ویژهٔ اعضای طلایی' }}</div>
          <div class="muted" style="font-size:14px">{{ $free ? 'بدون ثبت‌نام، همین الان در اپ' : 'با حساب طلایی در اپ ورق بخوان؛ با دعوت ۵ دوست سه ماه طلایی شو' }}</div>
          @endif
        </div>
        <a class="btn green" data-download href="{{ $downloadUrl }}" rel="noopener" style="margin-inline-start:auto">📲 {{ $free ? 'دریافت رایگان در اپ ورق' : 'خواندن در اپ ورق' }}</a>
      </div>
      <div class="scanbox">
        <div class="qr">{!! $qr !!}</div>
        <div><b>روی کامپیوتری؟</b><div class="muted">با دوربین گوشی اسکن کن، ورق را نصب کن و همین کتاب را در فروشگاهش پیدا کن.</div></div>
      </div>
    </div>
  </div>
</section>

@if(count($editions) > 1 || (count($editions) === 1 && empty($editions[0]['original'])))
<section class="wrap section">
  <div class="section-head rise"><h2>به هر زبانی که دوست داری</h2></div>
  <div class="langs">
    @foreach($editions as $e)
      <div class="lang glass rise">
        <b>{{ \App\Support\Languages::name($e['language']) }}</b>
        <div class="muted" style="font-size:14px">{{ $e['title'] }}</div>
        <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
          @if(!empty($e['original']))<span class="tag free">زبان اصلی</span>@endif
          @if(!empty($e['pageCount']))<span class="tag">{{ $fa($e['pageCount']) }} صفحه</span>@endif
        </div>
      </div>
    @endforeach
  </div>
</section>
@endif

@if(!empty($book['description']))
<section class="wrap section">
  <div class="section-head rise"><h2>دربارهٔ کتاب</h2></div>
  <div class="glass rise" style="padding:28px"><p class="desc" style="margin:0">{{ $book['description'] }}</p></div>
</section>
@endif

@if(count($related))
<section class="wrap section">
  <div class="section-head rise"><h2>شاید این‌ها را هم دوست داشته باشی</h2></div>
  <div class="rail">@foreach($related as $b)@include('site._book', ['b' => $b])@endforeach</div>
</section>
@endif
@endsection
