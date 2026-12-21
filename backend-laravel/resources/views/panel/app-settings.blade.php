@extends('panel.layout')
@section('title', 'ورود و پرداخت')
@section('heading', 'ورود و پرداخت در اپ')
@section('subheading', 'روش ورود کاربران و راه‌های پرداخت را انتخاب کنید؛ اپ هر چیزی را که خاموش باشد پنهان می‌کند')
@section('content')
<style>
.choice{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border:1px solid var(--line);border-radius:14px;cursor:pointer;margin-bottom:10px}
.choice input{margin-top:6px}
.choice b{display:block}
.choice:has(input:checked){border-color:var(--ink);background:var(--soft)}
.state{font-size:13px;margin-top:4px}
.state.ok{color:#118A11}.state.warn{color:#B45309}
</style>
@php($onOff = fn (bool $b) => $b ? 'روشن' : 'خاموش')
<div class="grid g4">
<div class="kpi"><span>ورود با گوگل</span><b style="font-size:20px">{{ $onOff($live['google']) }}</b><em>آنچه الان به اپ گفته می‌شود</em></div>
<div class="kpi"><span>ورود با شماره و پیامک</span><b style="font-size:20px">{{ $onOff($live['phone']) }}</b><em>آنچه الان به اپ گفته می‌شود</em></div>
<div class="kpi"><span>درگاه پرداخت داخلی</span><b style="font-size:20px">{{ $onOff(in_array('CARD', $live['methods'], true)) }}</b><em>در اپ</em></div>
<div class="kpi"><span>ارز دیجیتال</span><b style="font-size:20px">{{ $onOff(in_array('CRYPTO', $live['methods'], true)) }}</b><em>در اپ</em></div>
</div>

<form method="post" action="{{ route('panel.app-settings.save') }}">@csrf
<div class="card"><h3>روش ورود کاربران</h3>
<label class="choice"><input type="radio" name="loginMode" value="GOOGLE" @checked($loginMode === 'GOOGLE')>
<div><b>فقط با گوگل</b><span class="muted">دکمهٔ «ادامه با گوگل»</span>
<div class="state {{ $googleReady ? 'ok' : 'warn' }}">{{ $googleReady ? '✓ گوگل روی سرور تنظیم شده است' : '⚠ شناسهٔ کلاینت گوگل روی سرور تنظیم نشده؛ تا تنظیم نشود دکمهٔ گوگل در اپ دیده نمی‌شود' }}</div></div></label>
<label class="choice"><input type="radio" name="loginMode" value="PHONE" @checked($loginMode === 'PHONE')>
<div><b>فقط با شمارهٔ همراه و کد پیامکی</b><span class="muted">کاربر شماره را می‌زند و کدی که پیامک می‌شود را وارد می‌کند</span>
<div class="state {{ $smsReady ? 'ok' : 'warn' }}">{{ $smsReady ? '✓ سامانهٔ پیامک تنظیم شده است' : '⚠ سامانهٔ پیامک (sms.ir) هنوز تنظیم نشده؛ تا تنظیم نشود ورود با شماره در اپ دیده نمی‌شود' }}</div></div></label>
<label class="choice"><input type="radio" name="loginMode" value="BOTH" @checked($loginMode === 'BOTH')>
<div><b>هر دو، پشت سر هم</b><span class="muted">اول دکمهٔ گوگل، زیرش ورود با شماره و کد پیامکی؛ کاربر هر کدام را خواست انتخاب می‌کند</span></div></label>
<label class="row" style="margin-top:6px"><input type="checkbox" name="passwordLogin" value="1" @checked($passwordLogin) style="width:auto"> ورود با ایمیل و رمز عبور هم باشد <span class="muted">(برای حساب‌های قدیمی؛ معمولاً خاموش)</span></label>
</div>

<div class="card"><h3>راه‌های پرداخت اشتراک طلایی</h3>
<label class="choice"><input type="checkbox" name="payCard" value="1" @checked($payCard)>
<div><b>درگاه پرداخت داخلی (کارت بانکی)</b><span class="muted">پرداخت به تومان</span>
<div class="state {{ $cardGateway ? 'ok' : 'warn' }}">{{ $cardGateway ? '✓ درگاه آماده است: '.$cardGateway : '⚠ هنوز درگاهی (مثل زرین‌پال) روی سرور تنظیم نشده؛ تا تنظیم نشود این گزینه در اپ دیده نمی‌شود' }}</div></div></label>
<label class="choice"><input type="checkbox" name="payCrypto" value="1" @checked($payCrypto)>
<div><b>ارز دیجیتال</b><span class="muted">پرداخت به دلار، فقط برای طرح‌هایی که قیمت دلاری دارند</span>
<div class="state {{ $cryptoGateway ? 'ok' : 'warn' }}">{{ $cryptoGateway ? '✓ درگاه آماده است: '.$cryptoGateway : '⚠ هنوز درگاه ارز دیجیتال روی سرور تنظیم نشده؛ تا تنظیم نشود این گزینه در اپ دیده نمی‌شود' }}</div></div></label>
<p class="hint">اگر هیچ راه پرداختی روشن نباشد، خرید اشتراک در اپ پنهان می‌شود و کاربران فقط با دعوت دوستان طلایی می‌شوند.</p>
</div>
<div class="card">
    <h3>درگاه پرداخت سپ (سامان)</h3>
    <input type="hidden" name="sepForm" value="1">
    <label>شمارهٔ ترمینال
        <input type="number" name="sepTerminal" min="1" max="2147483647" dir="ltr"
               value="{{ old('sepTerminal', $sep['terminal'] ?? '') }}">
    </label>
    <label>اعتبار لینک پرداخت به دقیقه
        <input type="number" name="sepExpiry" min="20" max="3600" required dir="ltr"
               value="{{ old('sepExpiry', $sep['expiry'] ?? 20) }}">
    </label>
    <label class="row"><input type="checkbox" name="sepEnabled" value="1" style="width:auto"
        @checked(old('sepEnabled', $sep['enabled'] ?? false))> فعال‌سازی پرداخت با سپ</label>
    <p class="hint">با فعال‌سازی سپ، پرداخت کارت بانکی از طریق سامان انجام می‌شود.</p>
</div>
<fieldset>
    <legend>توافق‌نامهٔ استفاده از ورق</legend>
    <p>با ذخیرهٔ متن تازه، برنامه از کاربر می‌خواهد نسخهٔ جدید را بپذیرد. برای استفاده از متن پیش‌فرض برنامه، فیلد زبان مربوطه را خالی بگذارید.</p>
    <label>متن فارسی <textarea name="termsFa" rows="8" maxlength="6000" dir="rtl">{{ old('termsFa', $termsFa) }}</textarea></label>
    <label>متن انگلیسی <textarea name="termsEn" rows="8" maxlength="6000" dir="ltr">{{ old('termsEn', $termsEn) }}</textarea></label>
</fieldset>
<button class="btn" data-save>ذخیره</button>
@unless($saved)<span class="muted" style="margin-inline-start:12px">تا وقتی ذخیره نکنید، تنظیمات فایل .env سرور به کار می‌رود.</span>@endunless
</form>
@endsection
