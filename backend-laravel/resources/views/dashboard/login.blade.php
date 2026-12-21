<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>ورود به داشبورد سازنده · ورق</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<style>
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_regular.ttf) format("truetype");font-weight:400;font-display:swap}
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_bold.ttf) format("truetype");font-weight:700;font-display:swap}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:Vazirmatn,Tahoma,sans-serif;line-height:1.9;
background:radial-gradient(60vmax 60vmax at 80% 0%,#2B1F5C,#1C1B1F 60%);color:#fff;padding:20px;box-sizing:border-box}
.box{max-width:460px;width:100%;padding:34px;border-radius:30px;background:rgba(255,255,255,.05);border:1px solid rgba(139,108,255,.3)}
.logo{width:58px;height:58px;border-radius:17px;background:#fff;color:#1C1B1F;display:flex;align-items:center;justify-content:center;font-size:30px;font-weight:700}
h1{font-size:24px;margin:16px 0 6px;color:#fff}
ol{padding-inline-start:20px;color:rgba(255,255,255,.82)}
.err{background:rgba(229,72,77,.18);color:#FFB4B4;padding:10px 14px;border-radius:14px}
</style>
</head>
<body>
<div class="box">
<div class="logo">و</div>
<h1>داشبورد سازندهٔ ورق</h1>
<p style="color:rgba(255,255,255,.7);margin-top:0">درآمد، بازدید، نمودار رشد و برداشت؛ همه در یک جا.</p>
@if(session('error'))<p class="err">{{ session('error') }}</p>@endif
@if($googleClientId)
<div style="margin:20px 0">
<div id="g_id_onload" data-client_id="{{ $googleClientId }}" data-nonce="{{ $nonce }}" data-callback="varaghGoogle" data-auto_prompt="false" data-ux_mode="popup"></div>
<div class="g_id_signin" data-type="standard" data-size="large" data-theme="filled_black" data-text="signin_with" data-shape="pill" data-locale="fa" data-width="300"></div>
<form id="google-form" method="post" action="{{ route('dashboard.google') }}" style="display:none">@csrf<input type="hidden" name="credential" id="google-credential"></form>
<script src="https://accounts.google.com/gsi/client" async></script>
<script>function varaghGoogle(r){document.getElementById('google-credential').value=r.credential;document.getElementById('google-form').submit();}</script>
</div>
<p style="color:rgba(255,255,255,.6);margin:0 0 6px">یا از داخل اپ:</p>
@endif
<p><b>برای ورود:</b></p>
<ol>
<li>اپ ورق را باز کنید و با حساب خودتان وارد شوید.</li>
<li>از «تنظیمات ← حالت کسب‌وکار» آن را روشن کنید.</li>
<li>در همان صفحه «داشبورد وب» را بزنید؛ این صفحه وارد شده باز می‌شود.</li>
</ol>
<p style="color:rgba(255,255,255,.5);font-size:13px">لینک ورود فقط یک بار و تا ده دقیقه کار می‌کند؛ رمزی لازم نیست.</p>
</div>
</body>
</html>
