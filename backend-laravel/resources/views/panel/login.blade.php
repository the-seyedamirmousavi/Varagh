<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ورود مدیر · ورق</title><link rel="icon" type="image/svg+xml" href="/favicon.svg">
<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f4f4f2;font:15px/1.7 Tahoma,system-ui,sans-serif}
.box{background:#fff;border:1px solid #e3e3e0;border-radius:18px;padding:28px;width:min(380px,92vw)}h1{margin:0 0 18px;font-size:22px}
label{display:block;font-weight:600;margin:12px 0 4px}input{width:100%;padding:10px 12px;border:1px solid #e3e3e0;border-radius:10px;font:inherit}
button{margin-top:18px;width:100%;padding:11px;border:0;border-radius:10px;background:#2b2b2b;color:#fff;font:inherit;cursor:pointer}.err{background:#f8dcd9;color:#7d1a14;padding:10px 12px;border-radius:10px;margin-bottom:8px}</style></head>
<body>@if($setup ?? false)
<form class="box" method="post" action="{{ route('panel.setup') }}">@csrf
<div style="display:flex;justify-content:center;margin-bottom:14px">@include('panel._logo', ['size' => 72])</div>
<h1 style="text-align:center">راه‌اندازی اول</h1>
<p style="color:#6c6c72;margin:0 0 6px;font-size:14px">سرور آماده است و جدول‌ها ساخته شده‌اند. حساب مدیر اول را بسازید.</p>
@if(session('error'))<div class="err">{{ session('error') }}</div>@endif
@if($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
<label for="email">ایمیل مدیر</label><input id="email" name="email" type="email" value="{{ old('email') }}" autofocus required style="direction:ltr">
<label for="password">رمز عبور (دست‌کم ۱۲ نویسه)</label><input id="password" name="password" type="password" minlength="12" required style="direction:ltr">
<label for="password_confirmation">تکرار رمز</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" required style="direction:ltr">
@if($hasDbPassword ?? false)<label for="db_password">رمز پایگاه‌داده</label><input id="db_password" name="db_password" type="password" required style="direction:ltr"><div style="color:#6c6c72;font-size:12.5px;margin-top:4px">همان رمزی که در فایل ‎.env‎ نوشتید؛ برای اینکه فقط صاحب هاست بتواند مدیر اول را بسازد.</div>@endif
<button type="submit">ساخت مدیر و ورود</button></form>
@else
<form class="box" method="post" action="{{ route('panel.login.submit') }}">@csrf
<div style="display:flex;justify-content:center;margin-bottom:14px">@include('panel._logo', ['size' => 72])</div>
<h1 style="text-align:center">ورود به پنل مدیریت ورق</h1>
@if(session('error'))<div class="err">{{ session('error') }}</div>@endif
@if($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
<label for="email">ایمیل</label><input id="email" name="email" type="email" value="{{ old('email') }}" autofocus required style="direction:ltr">
<label for="password">رمز عبور</label><input id="password" name="password" type="password" required style="direction:ltr">
<button type="submit">ورود</button></form>
@endif</body></html>
