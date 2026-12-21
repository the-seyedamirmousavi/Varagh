@extends('dashboard.layout')
@section('title', 'پروفایل کسب‌وکار')
@section('content')
@php($b = $business)
@php($checkNames = ['avatar' => 'عکس پروفایل (در اپ)', 'categories' => 'دسته‌های کاری', 'contact' => 'یک راه ارتباطی (سایت، شبکهٔ اجتماعی یا ایمیل)', 'payout' => 'حساب بانکی برای برداشت'])
<h1>پروفایل کسب‌وکار</h1>
<p class="sub">آنچه شنونده‌ها در صفحهٔ شما در اپ می‌بینند. حساب بانکی فقط برای واریز درآمد است و به کسی نشان داده نمی‌شود.</p>
<div class="grid g-main" style="align-items:start">
<form method="post" action="{{ route('dashboard.profile.save') }}" class="card">@csrf
<h3>اطلاعات کسب‌وکار</h3>
<div class="grid g2" style="gap:0 16px">
<label>کار شما<select name="kind">@foreach($kinds as $k => $names)<option value="{{ $k }}" @selected(old('kind', $b['kind']) === $k)>{{ $names[0] }}</option>@endforeach</select></label>
</div>
<label>دسته‌های کاری (تا پنج)</label>
<div class="chips" style="margin-bottom:14px">@foreach($categories as $c)<label><input type="checkbox" name="categories[]" value="{{ $c->slug }}" @checked(in_array($c->slug, old('categories', $b['categories']), true))>{{ $c->emoji }} {{ $c->name_fa }}</label>@endforeach</div>
<h3 style="margin-top:8px">راه‌های ارتباط</h3>
<div class="grid g2" style="gap:0 16px">
<label>شهر<input name="city" maxlength="60" value="{{ old('city', $b['city']) }}"></label>
<label>ایمیل تماس<input name="contactEmail" class="ltr" value="{{ old('contactEmail', $b['contactEmail']) }}"></label>
<label>وب‌سایت<input name="website" class="ltr" value="{{ old('website', $b['website']) }}" placeholder="https://"></label>
<label>اینستاگرام<input name="instagram" class="ltr" value="{{ old('instagram', $b['instagram']) }}" placeholder="username"></label>
<label>تلگرام<input name="telegram" class="ltr" value="{{ old('telegram', $b['telegram']) }}" placeholder="username"></label>
<label>یوتیوب<input name="youtube" class="ltr" value="{{ old('youtube', $b['youtube']) }}" placeholder="channel"></label>
</div>
<h3 style="margin-top:8px">🏦 حساب بانکی برای برداشت</h3>
<div class="grid g2" style="gap:0 16px">
<label>شمارهٔ شبا @if($b['ibanLast4'])<span>(ثبت شده: IR…{{ $b['ibanLast4'] }}؛ برای تغییر دوباره بنویسید)</span>@endif<input name="iban" class="ltr" placeholder="IR000000000000000000000000" autocomplete="off"></label>
<label>نام صاحب حساب<input name="payoutName" maxlength="80" value="{{ old('payoutName', $b['payoutName']) }}"></label>
</div>
<button class="btn gold-b">ذخیره</button>
</form>
<div class="card"><h3>✅ کامل بودن <small>{{ $fa($b['completeness']) }}٪</small></h3>
<div class="bar" style="margin-bottom:12px"><i style="width:{{ $b['completeness'] }}%"></i></div>
@foreach($b['checklist'] as $k => $done)<div class="check">{{ $done ? '✅' : '⬜' }} {{ $checkNames[$k] ?? $k }}</div>@endforeach
@if($b['verified'])<p class="hint">✔ پروفایل شما تأییدشده است.</p>@endif
</div>
</div>
@endsection
