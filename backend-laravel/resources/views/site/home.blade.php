@extends('site.layout')
@section('title', 'اپلیکیشن ورق | کتابخوان فارسی و فروشگاه کتاب الکترونیکی Varagh')
@section('description', 'با برنامه کتابخوان ورق، کتاب‌های فارسی و چندزبانه پیدا کنید، فایل‌های PDF بخوانید و گزارش مطالعه‌تان را ببینید. دانلود اپلیکیشن ورق برای اندروید.')
@php($fa = fn ($n) => \App\Support\Fa::num($n))

@section('style')
.hero{display:grid;grid-template-columns:1.05fr .95fr;gap:40px;align-items:center;padding:64px 0 24px}
.hero h1{font-size:clamp(34px,5vw,56px);font-weight:700;letter-spacing:-.5px;margin:18px 0 16px}
.hero h1 em{font-style:normal;background:linear-gradient(120deg,var(--green),var(--teal));-webkit-background-clip:text;background-clip:text;color:transparent}
.hero p.lead{font-size:clamp(16px,1.6vw,19px);color:var(--sub);max-width:34em;margin:0 0 30px}
.cta{display:flex;flex-wrap:wrap;gap:12px}
.home-poster{display:block;width:100%;height:auto;border-radius:28px}
.stage{position:relative;min-height:460px;display:flex;align-items:center;justify-content:center}
.scan{position:absolute;bottom:-6px;left:-4px;display:flex;align-items:center;gap:14px;padding:14px 18px 14px 14px;border-radius:24px;z-index:3}
.scan .qr{width:104px;padding:9px;border-radius:16px}
.scan b{display:block;font-size:15px}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;padding:22px;margin-top:40px}
.stats div{text-align:center}
.stats strong{display:block;font-size:clamp(26px,3vw,36px);font-weight:700;line-height:1.3}
.stats span{color:var(--sub);font-size:14px}
.features{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
.feature{padding:26px}
.feature .ico{width:52px;height:52px;border-radius:16px;display:flex;align-items:center;justify-content:center;font-size:26px;margin-bottom:14px;
background:linear-gradient(135deg,rgba(31,181,31,.16),rgba(18,165,148,.16))}
.feature h3{font-size:19px;margin-bottom:6px}
.feature p{margin:0;color:var(--sub)}
.cats{display:flex;flex-wrap:wrap;gap:10px}
.cats a{padding:10px 20px;border-radius:999px;background:var(--glass-strong);border:1px solid var(--edge);font-weight:500;transition:transform .2s,background .2s}
.cats a:hover{transform:translateY(-2px);background:rgba(31,181,31,.12)}
.final{display:grid;grid-template-columns:1fr auto;gap:30px;align-items:center;padding:40px;margin-top:90px;border-radius:36px;
background:linear-gradient(135deg,#1F2622,#2B2B2B);color:#F2F4F1;box-shadow:0 30px 70px -30px rgba(0,0,0,.6);position:relative;overflow:hidden}
.final::before{content:"";position:absolute;inset:auto auto -40% -10%;width:60%;aspect-ratio:1;background:radial-gradient(closest-side,rgba(31,181,31,.35),transparent);pointer-events:none}
.final>*{position:relative}
.final h2{font-size:clamp(26px,3.4vw,38px)}
.final p{color:#B9C2BC;margin:10px 0 24px}
.final .btn.ghost{background:rgba(255,255,255,.08);color:#fff;border-color:rgba(255,255,255,.18)}
@media (max-width:900px){.hero{grid-template-columns:1fr;padding-top:36px;text-align:center}.hero p.lead{margin-inline:auto}.cta{justify-content:center}
.stage{min-height:380px}.features{grid-template-columns:1fr 1fr}.final{grid-template-columns:1fr;text-align:center}.final .qr{margin-inline:auto}}
@media (max-width:600px){.features{grid-template-columns:1fr}.stats{grid-template-columns:1fr 1fr!important}.scan{display:none}.final{padding:28px 22px}}
@endsection

@section('content')
<section class="wrap hero">
  <div class="rise">
    <span class="chip">📖 کتابخوان و کتاب‌فروشی فارسی</span>
    <h1>کتابخوان ورق، به <em>زبانی که دوستش داری</em></h1>
    <p class="lead">اپلیکیشن ورق (Varagh) کتابخوان فارسی PDF است با فروشگاهی از کتاب‌های خوب. کتاب‌های رایگان را بدون ثبت‌نام بردار، هر کتاب را به زبان دلخواهت بخوان، زنجیرهٔ روزهای مطالعه‌ات را بساز و آخر سال داستانِ «سالِ ورقیِ» خودت را ببین.</p>
    <div class="cta">
      <a class="btn green" href="{{ route('site.download') }}">⬇ دانلود اپلیکیشن ورق</a>
      <a class="btn ghost" href="{{ route('site.books') }}">گشتی در کتاب‌ها</a>
    </div>
  </div>
  <div class="stage rise">
    <img class="home-poster" width="512" height="512" fetchpriority="high" src="/images/varagh-brand-preview.0b098f066046.webp" alt="نشان ورق">
    <div class="scan glass">
      <div class="qr">{!! $qr !!}</div>
      <div><b>با دوربین گوشی اسکن کن</b><span class="muted" style="font-size:13px">و ورق را نصب کن</span></div>
    </div>
  </div>
</section>

<section class="wrap">
  @php($shown = array_filter(['books' => 'کتاب در فروشگاه', 'free' => 'کتاب رایگان', 'languages' => 'زبان', 'audio' => 'کتاب صوتی'], fn ($label, $key) => $stats[$key] > 0, ARRAY_FILTER_USE_BOTH))
  @if(count($shown))
  <div class="stats glass rise" style="grid-template-columns:repeat({{ count($shown) }},1fr)">
    @foreach($shown as $key => $label)<div><strong>{{ $fa($stats[$key]) }}</strong><span>{{ $label }}</span></div>@endforeach
  </div>
  @endif
</section>

@if(count($featured))
<section class="wrap section">
  <div class="section-head rise"><h2>پیشنهاد ورق ✨</h2><a href="{{ route('site.books') }}">همهٔ کتاب‌ها ←</a></div>
  <div class="rail">@foreach($featured as $b)@include('site._book', ['b' => $b])@endforeach</div>
</section>
@endif

<section class="wrap section">
  <div class="section-head rise"><h2>چرا ورق؟</h2></div>
  <div class="features">
    <div class="feature glass rise"><div class="ico">🌐</div><h3>هر کتاب، به چند زبان</h3><p>یک بار بخر و هر زبانی را که دوست داشتی به کتابخانه‌ات اضافه کن؛ فارسی، انگلیسی، عربی و بیشتر.</p></div>
    <div class="feature glass rise"><div class="ico">🎁</div><h3>رایگان‌ها، بی‌دردسر</h3><p>کتاب‌های رایگان را بدون ثبت‌نام و حساب کاربری بردار و همان لحظه شروع کن.</p></div>
    <div class="feature glass rise"><div class="ico">🌙</div><h3>خواندنی راحت</h3><p>تم کاغذی و شب، نور گرم، نشانه‌گذاری و یادداشت؛ و هر بار از همان صفحه‌ای که ماندی ادامه بده.</p></div>
    <div class="feature glass rise"><div class="ico">🔥</div><h3>زنجیرهٔ مطالعه</h3><p>هر روز چند صفحه بخوان و زنجیره‌ات را بلندتر کن؛ ورق در ۷، ۳۰ و ۱۰۰ روز با تو جشن می‌گیرد.</p></div>
    <div class="feature glass rise"><div class="ico">✨</div><h3>سالِ ورقیِ تو</h3><p>آخر هر سال، داستانِ سالِ مطالعه‌ات را ببین: ساعت‌ها، کتاب‌ها و پرورق‌ترین ماهت.</p></div>
    <div class="feature glass rise"><div class="ico">📸</div><h3>کارت‌های استوری زیبا</h3><p>کتابی که تمام کردی را با یک کارت شیشه‌ای و رنگی در اینستاگرام و تلگرام به اشتراک بگذار.</p></div>
  </div>
</section>

@if(count($recent))
<section class="wrap section">
  <div class="section-head rise"><h2>تازه‌های فروشگاه</h2><a href="{{ route('site.books') }}">بیشتر ←</a></div>
  <div class="books">@foreach(array_slice($recent, 0, 12) as $b)@include('site._book', ['b' => $b])@endforeach</div>
</section>
@endif

@if(count($categories))
<section class="wrap section">
  <div class="section-head rise"><h2>از چه بخوانی؟</h2></div>
  <div class="cats rise">@foreach($categories as $c)<a href="{{ route('site.books', ['category' => $c['slug']]) }}">{{ $c['nameFa'] ?: $c['nameEn'] }}</a>@endforeach</div>
</section>
@endif

<section class="wrap">
  <div class="final rise">
    <div style="position:relative">
      <h2>کتاب بعدی‌ات منتظر توست</h2>
      <p>ورق را رایگان مستقیم نصب کن؛ یا با دوربین گوشی این کد را اسکن کن.</p>
      <div class="cta" style="justify-content:inherit">
        <a class="btn green" data-download href="{{ $downloadUrl }}" rel="noopener">⬇ دانلود مستقیم APK</a>
        @if($secondStoreUrl)<a class="btn ghost" data-download href="{{ $secondStoreUrl }}" rel="noopener">دریافت از {{ $secondStoreName }}</a>@endif
      </div>
    </div>
    <div class="qr">{!! $qr !!}</div>
  </div>
</section>
@endsection
