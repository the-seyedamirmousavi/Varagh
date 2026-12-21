<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title>@yield('title', 'داشبورد سازنده') · ورق</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<style>
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_regular.ttf) format("truetype");font-weight:400;font-display:swap}
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_medium.ttf) format("truetype");font-weight:500;font-display:swap}
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_bold.ttf) format("truetype");font-weight:700;font-display:swap}
:root{--ink:#1E2329;--sub:#5A636E;--bg:#F4F5F7;--card:#fff;--line:rgba(30,35,41,.08);--violet:#6C4BF4;--mint:#12A594;--coral:#FF7A6B;
--gold:#E2B85C;--gold-l:#FFE7A6;--gold-d:#A9792A;--night:#1C1B1F;--night-s:#3A332A;--shadow:0 18px 44px -26px rgba(16,20,40,.35);color-scheme:light}
@media (prefers-color-scheme:dark){:root{--ink:#ECEFEA;--sub:#A3ADB5;--bg:#111214;--card:#1B1D21;--line:rgba(255,255,255,.08);--shadow:0 18px 44px -26px rgba(0,0,0,.7);color-scheme:dark}}
*{box-sizing:border-box}
body{margin:0;font-family:Vazirmatn,Tahoma,sans-serif;color:var(--ink);background:var(--bg);line-height:1.8;-webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
.shell{display:grid;grid-template-columns:250px 1fr;min-height:100vh}
.side{background:var(--night);color:#fff;padding:24px 16px;display:flex;flex-direction:column;gap:6px;position:sticky;top:0;height:100vh}
.side .brand{display:flex;gap:10px;align-items:center;font-weight:700;font-size:18px;margin-bottom:18px;padding:0 8px}
.side .brand span{width:38px;height:38px;border-radius:11px;background:#fff;display:flex;align-items:center;justify-content:center;color:var(--night);font-size:20px;font-weight:700}
.side a{padding:10px 14px;border-radius:12px;color:rgba(255,255,255,.72);font-weight:500}
.side a:hover{background:rgba(255,255,255,.06);color:#fff}
.side a.on{background:rgba(139,108,255,.22);color:#fff}
.side .me{margin-top:auto;padding:12px;border-radius:14px;background:rgba(255,255,255,.06);font-size:13px}
.side .me b{display:block;font-size:15px}
.side form button{margin-top:8px;background:none;border:0;color:rgba(255,255,255,.6);font:inherit;cursor:pointer;padding:0}
main{padding:28px clamp(16px,3vw,40px) 60px;max-width:1240px;width:100%}
h1{font-size:26px;margin:0 0 4px}
.sub{color:var(--sub);margin:0 0 22px}
.grid{display:grid;gap:16px}
.g-main{grid-template-columns:2fr 1fr}.g4{grid-template-columns:repeat(4,minmax(0,1fr))}.g3{grid-template-columns:repeat(3,minmax(0,1fr))}.g2{grid-template-columns:repeat(2,minmax(0,1fr))}
.card{background:var(--card);border:1px solid var(--line);border-radius:22px;padding:20px;box-shadow:var(--shadow)}
.card h3{margin:0 0 14px;font-size:17px;display:flex;align-items:center;gap:8px}
.card h3 small{color:var(--sub);font-weight:400;font-size:13px;margin-inline-start:auto}
.kpi span{color:var(--sub);font-size:13px}
.kpi b{display:block;font-size:26px;line-height:1.4;margin-top:4px}
.kpi em{font-style:normal;font-size:13px;color:var(--sub)}
.up{color:#12A594;font-weight:700}.down{color:#E5484D;font-weight:700}
.gold{background:linear-gradient(140deg,#2B1F5C,var(--night) 70%);color:#fff;border:1px solid rgba(139,108,255,.35)}
.gold span,.gold em{color:rgba(255,255,255,.7)}.gold b{color:#fff}
table{width:100%;border-collapse:collapse;font-size:14px}
th{color:var(--sub);font-weight:500;text-align:start;padding:10px 8px;border-bottom:1px solid var(--line);white-space:nowrap}
td{padding:11px 8px;border-bottom:1px solid var(--line)}
td.num,th.num{text-align:end;font-variant-numeric:tabular-nums}
.tablewrap{overflow-x:auto}
.badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700}
.b-gold{background:linear-gradient(135deg,var(--gold-l),var(--gold));color:var(--night)}
.b-free{background:rgba(18,165,148,.14);color:var(--mint)}
.b-PENDING{background:rgba(255,176,58,.18);color:#B5730C}.b-PAID{background:rgba(18,165,148,.14);color:var(--mint)}
.b-REJECTED{background:rgba(229,72,77,.14);color:#E5484D}.b-CANCELLED{background:var(--line);color:var(--sub)}
.btn{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;border-radius:999px;border:0;font:inherit;font-weight:700;cursor:pointer}
.btn.gold-b{background:var(--violet);color:#fff}
.btn.ghost{background:transparent;border:1px solid var(--line);color:var(--ink)}
.btn.sm{padding:6px 14px;font-size:13px}
label{display:block;font-size:13px;color:var(--sub);margin-bottom:12px}
input,textarea,select{display:block;width:100%;margin-top:6px;padding:11px 14px;border-radius:14px;border:1px solid var(--line);background:var(--bg);color:var(--ink);font:inherit;font-size:15px}
textarea{min-height:110px;resize:vertical}
.ltr{direction:ltr;text-align:left}
.flash{padding:12px 16px;border-radius:14px;margin-bottom:16px;font-weight:500}
.flash.ok{background:rgba(18,165,148,.12);color:var(--mint)}.flash.err{background:rgba(229,72,77,.12);color:#E5484D}
.bar{height:10px;border-radius:6px;background:var(--line);overflow:hidden}.bar i{display:block;height:100%;background:linear-gradient(90deg,#B8A6FF,var(--violet))}
.check{display:flex;gap:8px;align-items:center;font-size:14px;padding:4px 0}
.chips{display:flex;flex-wrap:wrap;gap:8px}
.chips label{margin:0;display:inline-flex;gap:6px;align-items:center;padding:6px 12px;border:1px solid var(--line);border-radius:999px;color:var(--ink);cursor:pointer}
.chips input{display:inline;width:auto;margin:0}
.chart{width:100%;height:auto;display:block}
.legend{display:flex;gap:16px;font-size:13px;color:var(--sub);margin-top:8px}.legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-inline-end:6px}
.hint{color:var(--sub);font-size:13px;margin:10px 0 0}
.secret{background:linear-gradient(135deg,rgba(108,75,244,.14),rgba(18,165,148,.08));border:1px solid rgba(108,75,244,.3)}
.secret-head{display:flex;gap:14px;align-items:center;margin-bottom:16px}
.secret-head>span{width:48px;height:48px;border-radius:15px;background:linear-gradient(135deg,#B8A6FF,var(--violet));display:flex;align-items:center;justify-content:center;font-size:24px;flex:none}
.secret-head b{display:block;font-size:19px}.secret-head em{font-style:normal;color:var(--sub);font-size:14px}
.tips{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.tips>div{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:14px}
.tips i{font-style:normal;font-size:22px;display:block}.tips b{display:block;margin:4px 0 2px}.tips span{color:var(--sub);font-size:13px;line-height:1.7}
@media (max-width:980px){.tips{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:520px){.tips{grid-template-columns:1fr}}
@media (max-width:980px){.shell{grid-template-columns:1fr}.side{position:static;height:auto;flex-direction:row;flex-wrap:wrap;align-items:center}
.side .brand{margin:0 8px 0 auto}.side .me{display:none}.g4{grid-template-columns:repeat(2,minmax(0,1fr))}.g3,.g2,.g-main{grid-template-columns:1fr}}
@media (max-width:520px){.g4{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="shell">
<nav class="side">
<div class="brand"><span>و</span> داشبورد سازنده</div>
<a href="{{ route('dashboard.home') }}" class="{{ request()->routeIs('dashboard.home') ? 'on' : '' }}">📊 نمای کلی</a>
<a href="{{ route('dashboard.works') }}" class="{{ request()->routeIs('dashboard.works') ? 'on' : '' }}">🎙 صداهای من</a>
<a href="{{ route('dashboard.books') }}" class="{{ request()->routeIs('dashboard.books*') ? 'on' : '' }}">کتاب‌های من</a>
<a href="{{ route('dashboard.payouts') }}" class="{{ request()->routeIs('dashboard.payouts*') ? 'on' : '' }}">💸 درآمد و برداشت</a>
<a href="{{ route('dashboard.profile') }}" class="{{ request()->routeIs('dashboard.profile*') ? 'on' : '' }}">👤 پروفایل کسب‌وکار</a>
<div class="me"><span>وارد شده با</span><b>{{ ($business['brandName'] ?? '') ?: ($me->display_name ?: $me->username) }}</b><span class="ltr">{{ '@'.$me->username }}</span>
<form method="post" action="{{ route('dashboard.logout') }}">@csrf<button>خروج</button></form></div>
</nav>
<main>
@if(session('ok'))<div class="flash ok">✓ {{ session('ok') }}</div>@endif
@if(session('error'))<div class="flash err">⚠ {{ session('error') }}</div>@endif
@if($errors->any())<div class="flash err">⚠ {{ $errors->first() }}</div>@endif
@if(! ($business['enabled'] ?? false))<div class="flash err">حالت کسب‌وکار خاموش است: صداهای تازه منتشر نمی‌شوند و برداشت ممکن نیست. در اپ، از «تنظیمات ← حالت کسب‌وکار» روشنش کنید.</div>@endif
@yield('content')
</main>
</div>
</body>
</html>
