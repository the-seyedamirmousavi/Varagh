@extends('site.layout')
@section('title', 'دانلود ورق · کتابخوان و کتاب‌فروشی فارسی')
@section('description', 'ورق را رایگان مستقیم دریافت کنید؛ یا با دوربین گوشی کد QR را اسکن کنید.')

@section('style')
.dl{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:clamp(20px,4vw,48px);align-items:center;padding:clamp(22px,5vw,56px);margin-top:32px;border-radius:32px}
.dl h1{font-size:clamp(30px,4.5vw,50px);margin:16px 0 10px}
.dl-art{width:100%;height:auto;display:block;border-radius:24px}
.dl-scan{display:flex;align-items:center;gap:14px;margin-top:24px;color:var(--sub)}
.dl .qr{flex:none;width:88px;padding:8px;border-radius:12px}
.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
.step{padding:26px;position:relative}
.step .n{width:44px;height:44px;border-radius:14px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:20px;color:#fff;
background:linear-gradient(135deg,var(--green),var(--teal));margin-bottom:12px}
.step h2{font-size:19px}
.step p{margin:4px 0 0;color:var(--sub)}
@media (max-width:820px){.dl{grid-template-columns:1fr}.steps{grid-template-columns:1fr}}
@endsection

@section('content')
<section class="wrap">
  <div class="dl glass rise">
    <div>
      <span class="chip">رایگان · اندروید</span>
      <h1>کتابخانه‌ات را همراهت ببر</h1>
      <p class="muted" style="font-size:18px;max-width:30em">کتابخوان PDF فارسی، فروشگاهی از {{ \App\Support\Fa::num($stats['books']) }} کتاب ({{ \App\Support\Fa::num($stats['free']) }} کتاب رایگان)، کتاب‌های چندزبانه، زنجیرهٔ مطالعه و گزارش سالانه؛ همه در یک اپ سبک.</p>
      <div class="cta" style="display:flex;gap:12px;flex-wrap:wrap;margin-top:26px">
        <a class="btn green" data-download href="{{ $downloadUrl }}" rel="noopener">⬇ دانلود مستقیم APK</a>
        @if($secondStoreUrl)<a class="btn ghost" data-download href="{{ $secondStoreUrl }}" rel="noopener">دریافت از {{ $secondStoreName }}</a>@endif
        <a class="btn ghost" href="{{ route('site.books') }}">اول کتاب‌ها را ببینم</a>
      </div>
      <div class="dl-scan">
        <div class="qr">{!! $qr !!}</div>
        <span>برای باز کردن لینک روی گوشی، کد را با دوربین اسکن کن.</span>
      </div>
    </div>
    <img class="dl-art" width="512" height="512" fetchpriority="high" src="/images/varagh-brand-preview.0b098f066046.webp" alt="نشان ورق">
  </div>
</section>

<section class="wrap section">
  <div class="steps">
    <div class="step glass rise"><div class="n">۱</div><h2>اسکن کن یا بزن</h2><p>کد بالا را با دوربین گوشی اسکن کن، یا روی دکمهٔ دانلود مستقیم بزن.</p></div>
    <div class="step glass rise"><div class="n">۲</div><h2>نصب کن</h2><p>ورق رایگان است و حساب کاربری لازم ندارد.</p></div>
    <div class="step glass rise"><div class="n">۳</div><h2>شروع به خواندن کن</h2><p>از فروشگاه کتاب بردار یا PDFهای خودت را باز کن؛ ورق جای مطالعه‌ات را یادش می‌ماند.</p></div>
  </div>
</section>
@endsection
