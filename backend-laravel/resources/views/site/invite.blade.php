@extends('site.layout')
@section('title', $inviter ? $inviter.' تو را به ورق دعوت کرده' : 'دعوت به ورق')
@section('description', 'ورق را نصب کن، با حسابت وارد شو و کد دعوت دوستت را بزن.')

@section('style')
.inv{display:grid;grid-template-columns:1fr auto;gap:50px;align-items:center;padding:56px;margin-top:56px;border-radius:40px}
.inv h1{font-size:clamp(28px,4.2vw,46px);margin:16px 0 10px}
.code{display:inline-flex;gap:14px;align-items:center;margin-top:18px;padding:14px 22px;border-radius:22px;background:var(--glass-strong);border:1px dashed var(--teal)}
.code b{font-size:clamp(28px,5vw,40px);letter-spacing:.18em;direction:ltr;font-family:ui-monospace,Menlo,monospace}
.code button{font:inherit;border:0;border-radius:14px;padding:8px 14px;background:linear-gradient(135deg,var(--green),var(--teal));color:#fff;cursor:pointer}
.inv .qr{width:240px;padding:20px;border-radius:30px}
.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
.step{padding:26px}
.step .n{width:44px;height:44px;border-radius:14px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:20px;color:#fff;
background:linear-gradient(135deg,var(--green),var(--teal));margin-bottom:12px}
.step p{margin:4px 0 0;color:var(--sub)}
@media (max-width:820px){.inv{grid-template-columns:1fr;text-align:center;padding:32px 22px}.inv .cta{justify-content:center}.inv .qr{margin-inline:auto;width:200px}.steps{grid-template-columns:1fr}}
@endsection

@section('content')
<section class="wrap">
  <div class="inv glass rise">
    <div>
      <span class="chip">🤝 دعوت دوستانه</span>
      @if($inviter)
      <h1>{{ $inviter }} تو را به ورق دعوت کرده</h1>
      <p class="muted" style="font-size:18px;max-width:32em">کتاب بخوان، کتاب صوتی و صدای کتاب‌خوان‌ها را گوش بده. وقتی با کد دوستت وارد شوی و کمی بخوانی، به او کمک کرده‌ای اشتراک طلایی بگیرد.</p>
      <div class="code"><b id="code">{{ $code }}</b><button type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ $code }}');this.textContent='کپی شد ✓'">کپی کد</button></div>
      @else
      <h1>این کد دعوت پیدا نشد</h1>
      <p class="muted" style="font-size:18px">شاید اشتباه نوشته شده. ورق را نصب کن و کد را از دوستت دوباره بپرس.</p>
      @endif
      <div class="cta" style="display:flex;gap:12px;flex-wrap:wrap;margin-top:26px">
        <a class="btn green" data-download href="{{ $downloadUrl }}" rel="noopener">⬇ دانلود مستقیم APK</a>
        @if($secondStoreUrl)<a class="btn ghost" data-download href="{{ $secondStoreUrl }}" rel="noopener">دریافت از {{ $secondStoreName }}</a>@endif
      </div>
    </div>
    <div><div class="qr">{!! $qr !!}</div></div>
  </div>
</section>

<section class="wrap section">
  <div class="steps">
    <div class="step glass rise"><div class="n">۱</div><h3>نصب کن</h3><p>ورق را مستقیم بگیر.</p></div>
    <div class="step glass rise"><div class="n">۲</div><h3>وارد شو و کد را بزن</h3><p>با حساب گوگل وارد شو؛ در نمایه، «کد دعوت داری؟» را بزن.</p></div>
    <div class="step glass rise"><div class="n">۳</div><h3>بخوان یا گوش بده</h3><p>چند دقیقه که بخوانی، دعوت دوستت حساب می‌شود؛ هر {{ \App\Support\Fa::num($every) }} دوست برایش سه ماه طلایی است.</p></div>
  </div>
</section>
@endsection
