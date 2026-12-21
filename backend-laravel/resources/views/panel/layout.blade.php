<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'پنل مدیریت') · ورق</title>
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<style>
:root{--bg:#f3f3f1;--card:#fff;--ink:#1b1b1d;--mute:#6c6c72;--line:#e6e6e2;--soft:#f6f6f3;--brand:#1f1f22;--brand-ink:#fff;--accent:#2f6f5e;--accent-soft:#dff0ea;--ok:#1c7c4d;--bad:#b3261e;--warn:#a96100;--warn-soft:#fff1d6;--bad-soft:#f8dcd9;--ok-soft:#d8f1e3;--c1:#16805f;--c2:#c0650a;--shadow:0 1px 2px rgba(0,0,0,.04),0 4px 14px rgba(0,0,0,.04)}
@media(prefers-color-scheme:dark){:root{--bg:#121214;--card:#1b1b1e;--ink:#ececee;--mute:#9a9aa2;--line:#2c2c31;--soft:#222226;--brand:#0c0c0d;--brand-ink:#fff;--accent:#5fb89f;--accent-soft:#1d3a32;--ok:#6fd49c;--bad:#ff8a80;--warn:#f0b24a;--warn-soft:#3a2d12;--bad-soft:#40201d;--ok-soft:#173526;--c1:#36a27c;--c2:#cf7f1c;--shadow:none}}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--ink);font:14.5px/1.75 "Vazirmatn",Tahoma,"Segoe UI",system-ui,sans-serif}
a{color:inherit}
.shell{display:flex;min-height:100vh}
nav.side{width:236px;background:var(--brand);color:#fff;padding:20px 14px;position:sticky;top:0;height:100vh;flex:none;display:flex;flex-direction:column;gap:2px;overflow:auto}
nav.side .logo{display:flex;align-items:center;gap:10px;margin:0 8px 20px;font-size:19px;font-weight:700}
nav.side small{color:#8d8d94;margin:14px 12px 4px;font-size:11.5px;letter-spacing:.3px}
nav.side a{display:flex;align-items:center;gap:11px;color:#c9c9cf;text-decoration:none;padding:9px 12px;border-radius:11px}
nav.side a svg{width:19px;height:19px;flex:none;opacity:.9}
nav.side a.on{background:#2d2d32;color:#fff}
nav.side a:hover{background:#26262a;color:#fff}
nav.side .me{margin-top:auto;padding:12px;border-top:1px solid #2c2c31;font-size:12.5px;color:#9a9aa2}
nav.side .me b{display:block;color:#e2e2e6;font-weight:600;overflow:hidden;text-overflow:ellipsis;direction:ltr;text-align:right}
.main{flex:1;min-width:0}
header.top{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 28px 0}
header.top h2{margin:0;font-size:23px}
header.top .sub{color:var(--mute);font-size:13px}
main{padding:18px 28px 40px;max-width:1280px}
h3{margin:0 0 12px;font-size:16px}
.card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:18px 20px;margin-bottom:18px;box-shadow:var(--shadow)}
.card>h3:first-child{display:flex;align-items:center;justify-content:space-between;gap:8px}
.card>h3 small{font-weight:400;color:var(--mute);font-size:12.5px}
.grid{display:grid;gap:16px}
.g2{grid-template-columns:repeat(2,minmax(0,1fr))}
.g3{grid-template-columns:repeat(3,minmax(0,1fr))}
.g4{grid-template-columns:repeat(4,minmax(0,1fr))}
.g6{grid-template-columns:repeat(6,minmax(0,1fr))}
.g21{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}
.grid>.card{margin-bottom:0}
.grid>*{min-width:0}
.kpi{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:15px 17px;box-shadow:var(--shadow);position:relative;overflow:hidden}
.kpi .ico{position:absolute;left:14px;top:14px;width:34px;height:34px;border-radius:11px;background:var(--accent-soft);color:var(--accent);display:grid;place-items:center}
.kpi .ico svg{width:19px;height:19px}
.kpi span{color:var(--mute);font-size:12.5px;display:block;margin-bottom:2px}
.kpi b{display:block;font-size:27px;line-height:1.3;font-variant-numeric:tabular-nums}
.kpi em{font-style:normal;font-size:12px;color:var(--mute)}
.kpi em.up{color:var(--ok)}
label{display:block;font-weight:600;margin-bottom:4px;font-size:13.5px}
input[type=text],input[type=number],input[type=password],input[type=email],input[type=search],textarea,select,input[type=file]{width:100%;padding:9px 12px;border:1px solid var(--line);border-radius:11px;background:var(--card);color:var(--ink);font:inherit}
input:focus,textarea:focus,select:focus{outline:2px solid var(--accent);outline-offset:-1px;border-color:transparent}
textarea{min-height:110px;resize:vertical}
.hint{color:var(--mute);font-size:12.5px;margin-top:3px}
.btn{display:inline-flex;align-items:center;gap:6px;border:0;border-radius:11px;padding:9px 16px;background:var(--brand);color:var(--brand-ink);font:inherit;cursor:pointer;text-decoration:none;white-space:nowrap}
.btn:hover{filter:brightness(1.15)}
.btn.ghost{background:var(--soft);color:var(--ink);border:1px solid var(--line)}
.btn.ok{background:var(--ok);color:#fff}
.btn.bad{background:var(--bad);color:#fff}
.btn.accent{background:var(--accent);color:#fff}
.btn.sm{padding:5px 11px;font-size:13px}
.tablewrap{overflow-x:auto}
table{width:100%;border-collapse:collapse}
th,td{text-align:right;padding:10px 10px;border-bottom:1px solid var(--line);vertical-align:middle}
th{color:var(--mute);font-weight:600;font-size:12.5px;white-space:nowrap}
tbody tr:hover{background:var(--soft)}
tr:last-child td{border-bottom:0}
td.num,th.num{text-align:left;font-variant-numeric:tabular-nums;direction:ltr}
.badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;background:var(--soft);border:1px solid var(--line)}
.b-PUBLISHED,.b-PAID,.b-ACTIVE{background:var(--ok-soft);color:var(--ok);border-color:transparent}
.b-DRAFT,.b-PENDING{background:var(--warn-soft);color:var(--warn);border-color:transparent}
.b-BLOCKED,.b-REVOKED,.b-ARCHIVED,.b-FAILED,.b-CANCELLED,.b-EXPIRED,.b-REFUNDED,.b-DISPUTED{background:var(--bad-soft);color:var(--bad);border-color:transparent}
.flash{padding:12px 16px;border-radius:13px;margin-bottom:16px;display:flex;gap:8px;align-items:center}
.flash.ok{background:var(--ok-soft);color:var(--ok)}
.flash.err{background:var(--bad-soft);color:var(--bad)}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.cover{width:90px;height:130px;object-fit:cover;border-radius:10px;background:var(--soft);border:1px solid var(--line)}
.checks{display:flex;flex-wrap:wrap;gap:8px 16px}
.checks label{font-weight:400;display:flex;gap:6px;align-items:center;margin:0}
.checks input{width:auto}
.muted{color:var(--mute)}
.ltr{direction:ltr;unicode-bidi:plaintext;text-align:left}
.pager{display:flex;gap:8px;align-items:center;justify-content:center;margin-top:14px}
.tabs{display:flex;gap:4px;background:var(--card);border:1px solid var(--line);padding:4px;border-radius:14px;width:max-content;max-width:100%;overflow:auto;margin-bottom:18px}
.tabs a{padding:7px 16px;border-radius:10px;text-decoration:none;color:var(--mute);white-space:nowrap}
.tabs a.on{background:var(--brand);color:var(--brand-ink)}
.bars{display:flex;align-items:flex-end;gap:4px;height:150px;padding-top:8px}
.bars .col{flex:1;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;height:100%;min-width:0}
.bars .bar{width:100%;max-width:26px;border-radius:7px 7px 3px 3px;background:var(--accent);min-height:2px;transition:filter .15s}
.bars .col:hover .bar{filter:brightness(1.2)}
.bars .val{font-size:10.5px;color:var(--mute);height:16px;font-variant-numeric:tabular-nums}
.bars .lab{font-size:10.5px;color:var(--mute);height:18px;margin-top:4px;white-space:nowrap;direction:ltr}
.chart-head{display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 14px;margin:-2px 0 4px;font-size:13px}
.chart-head b{font-size:21px;font-variant-numeric:tabular-nums}
.trend{font-size:12.5px;padding:1px 10px;border-radius:99px;background:var(--soft);color:var(--mute);white-space:nowrap}
.trend.up{background:var(--ok-soft);color:var(--ok)}
.trend.down{background:var(--bad-soft);color:var(--bad)}
.trend small{opacity:.85}
.chart .plot{position:relative;height:150px;margin-top:16px}
.chart .gl{position:absolute;left:0;right:0;height:0;border-top:1px dashed var(--line)}
.chart:not(.flow) .gl:first-child,.chart .gl.zero{border-top:1px solid var(--mute)}
.chart .gl span{position:absolute;right:0;top:-10px;width:36px;font-size:10.5px;line-height:20px;color:var(--mute);font-variant-numeric:tabular-nums;direction:ltr;text-align:right}
.chart .cols{position:absolute;top:0;bottom:0;left:0;right:42px;display:flex;align-items:flex-end;gap:3px}
.chart .col{flex:1;height:100%;min-width:0;display:flex;align-items:flex-end;justify-content:center;position:relative;outline:none;cursor:default}
.chart .bar{position:relative;width:100%;max-width:30px;background:var(--c1);opacity:.7;border-radius:4px 4px 0 0;transition:opacity .12s}
.chart .bar.now,.chart .col:hover .bar,.chart .col:focus-visible .bar{opacity:1}
.chart .bar .v{position:absolute;bottom:100%;left:50%;transform:translateX(-50%);padding-bottom:2px;font-size:11px;font-weight:600;color:var(--ink);white-space:nowrap;direction:ltr;font-variant-numeric:tabular-nums}
.chart .tip{display:none;position:absolute;top:-6px;left:50%;transform:translate(-50%,-100%);z-index:3;background:var(--ink);color:var(--card);font-size:12px;line-height:1.55;padding:5px 10px;border-radius:9px;white-space:nowrap;text-align:center;pointer-events:none;box-shadow:0 4px 14px rgba(0,0,0,.18)}
.chart .tip span{opacity:.75;direction:ltr;display:inline-block}
.chart .col:hover .tip,.chart .col:focus-visible .tip{display:block}
.chart .col:hover .v,.chart .col:focus-visible .v{visibility:hidden}
.chart .xl{display:flex;gap:3px;margin:5px 42px 0 0}
.legend{display:flex;gap:6px 16px;flex-wrap:wrap;font-size:12.5px;margin:2px 0 0}
.legend .sw{display:inline-block;width:10px;height:10px;border-radius:3px;margin-left:6px;vertical-align:-1px}
.sw.c1,.chart .bar.c1{background:var(--c1)}
.sw.c2,.chart .bar.c2{background:var(--c2)}
.sw.soft{opacity:.4}
.chart.flow .col{flex-direction:column;align-items:stretch;justify-content:flex-start}
.chart.flow .half{display:flex;justify-content:center;width:100%}
.chart.flow .half.up{align-items:flex-end}
.chart.flow .half.down{align-items:flex-start}
.chart.flow .bar{opacity:1}
.chart.flow .bar.c2{border-radius:0 0 4px 4px}
.chart.flow .bar.soft{opacity:.4}
.chart.flow .bar.c2 .v{bottom:auto;top:100%;padding:2px 0 0}
.mini{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:0 0 12px}
.mini div{background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:8px 12px}
.mini span{display:block;font-size:12px;color:var(--mute)}
.mini b{font-size:19px;font-variant-numeric:tabular-nums}
.rank{display:grid;grid-template-columns:28px 34px 1fr auto;gap:10px;align-items:center;padding:7px 0;border-bottom:1px solid var(--line)}
.rank:last-child{border-bottom:0}
.rank .pos{font-weight:700;color:var(--mute);text-align:center;font-variant-numeric:tabular-nums}
.rank img,.rank .ph{width:34px;height:34px;border-radius:50%;object-fit:cover;background:var(--soft);border:1px solid var(--line);display:grid;place-items:center;font-weight:700;color:var(--mute)}
.rank .who{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.rank .min{font-variant-numeric:tabular-nums;color:var(--mute);font-size:13px}
@media(max-width:860px){.mini{grid-template-columns:repeat(2,minmax(0,1fr))}}
.deltas{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px}
.delta{background:var(--soft);border:1px solid var(--line);border-radius:14px;padding:10px 13px}
.delta span{display:block;font-size:12px;color:var(--mute)}
.delta b{display:block;font-size:22px;line-height:1.4;font-variant-numeric:tabular-nums}
.delta em{font-style:normal;font-size:12.5px;color:var(--mute)}
.delta em.up{color:var(--ok)}
.delta em.down{color:var(--bad)}
.delta em small{display:block;color:var(--mute);font-size:11.5px}
.funnel{display:grid;grid-template-columns:minmax(120px,170px) 1fr minmax(110px,auto);gap:10px;align-items:center;padding:6px 0}
.funnel .track{height:22px;border-radius:7px;background:var(--soft);overflow:hidden}
.funnel .fill{height:100%;border-radius:7px;background:var(--c1)}
.funnel .n{font-variant-numeric:tabular-nums;direction:ltr;text-align:left;font-size:13px}
.funnel .n span{color:var(--mute)}
.funnel .n small{display:block;color:var(--mute);font-size:11.5px}
table.churn td{overflow-wrap:anywhere}
table.churn .chip{white-space:normal}
table.cohort th,table.cohort td{padding:7px 6px;white-space:nowrap}
table.cohort td.heat{background:color-mix(in srgb,var(--c1) calc(var(--p,0%) * .55),transparent)}
.chart .xl span{flex:1;min-width:0;height:16px;font-size:10.5px;line-height:16px;color:var(--mute);direction:ltr;text-align:center;white-space:nowrap;overflow:visible}
.hbar{display:grid;grid-template-columns:minmax(90px,150px) 1fr auto;gap:10px;align-items:center;padding:5px 0}
.hbar .track{height:9px;border-radius:9px;background:var(--soft);overflow:hidden}
.hbar .fill{height:100%;border-radius:9px;background:var(--accent)}
.hbar .fill.alt{background:#c9892b}
.hbar .t{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hbar .n{font-variant-numeric:tabular-nums;font-size:13px;direction:ltr;color:var(--mute);min-width:42px;text-align:left}
.attn{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--line);text-decoration:none}
.attn:last-child{border-bottom:0}
.attn .dot{min-width:30px;height:30px;border-radius:10px;display:grid;place-items:center;font-weight:700;font-variant-numeric:tabular-nums;background:var(--ok-soft);color:var(--ok)}
.attn.hot .dot{background:var(--warn-soft);color:var(--warn)}
.actions{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}
.actions a{display:flex;flex-direction:column;gap:6px;padding:14px;border-radius:14px;background:var(--soft);border:1px solid var(--line);text-decoration:none}
.actions a:hover{border-color:var(--accent)}
.actions svg{width:22px;height:22px;color:var(--accent)}
.timeline{position:relative;margin:0;padding:0;list-style:none}
.timeline li{display:grid;grid-template-columns:78px 1fr;gap:12px;padding:6px 0;border-bottom:1px dashed var(--line)}
.timeline li:last-child{border-bottom:0}
.timeline time{color:var(--mute);font-size:12px;direction:ltr;text-align:left;font-variant-numeric:tabular-nums}
.chip{display:inline-block;padding:1px 9px;border-radius:99px;font-size:12px;background:var(--accent-soft);color:var(--accent);margin-left:4px}
.chip.gray{background:var(--soft);color:var(--mute)}
details.launch{border:1px solid var(--line);border-radius:14px;margin-bottom:10px;background:var(--card)}
details.launch summary{cursor:pointer;padding:11px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
details.launch .body{padding:4px 16px 12px}
.empty{padding:26px;text-align:center;color:var(--mute)}
@media(max-width:1480px){.g6{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:1100px){.g4{grid-template-columns:repeat(2,minmax(0,1fr))}.g21{grid-template-columns:minmax(0,1fr)}}
@media(max-width:860px){.shell{display:block}nav.side{width:auto;height:auto;position:static;flex-direction:row;flex-wrap:wrap;padding:12px}nav.side small,nav.side .me{display:none}nav.side .logo{width:100%;margin-bottom:8px}.g2,.g3,.g4,.g6{grid-template-columns:repeat(2,minmax(0,1fr))}header.top,main{padding-left:14px;padding-right:14px}}
@media(max-width:560px){.g2,.g3,.g4,.g6{grid-template-columns:minmax(0,1fr)}}
</style>
</head>
<body>
@php
$nav = [
  ['', [['panel.dashboard', 'داشبورد', 'home', 'panel.dashboard']]],
  ['محتوا', [
    ['panel.books', 'کتاب‌ها', 'book', 'panel.books*'],
    ['panel.import', 'افزودن چند کتاب', 'import', 'panel.import*'],
    ['panel.categories', 'دسته‌ها', 'tag', 'panel.categories*'],
    ['panel.voices', 'صداها و گزارش‌ها', 'eye', 'panel.voices*'],
    ['panel.reviews', 'نظر کتاب‌ها', 'star', 'panel.reviews*'],
  ]],
  ['کاربران', [
    ['panel.users', 'کاربران', 'users', 'panel.users*'],
    ['panel.premium', 'اشتراک طلایی', 'crown', 'panel.premium*'],
    ['panel.premium-orders', 'خرید اشتراک', 'cart', 'panel.premium-orders'],
    ['panel.orders', 'هدیهٔ کتاب', 'cart', 'panel.orders*'],
    ['panel.push', 'ارسال اعلان', 'bell', 'panel.push*'],
    ['panel.feedback', 'نظرها و نظرسنجی', 'eye', 'panel.feedback*'],
  ]],
  ['گزارش و مالی', [
    ['panel.analytics', 'آمار و رفتار کاربران', 'chart', 'panel.analytics*'],
    ['panel.accounting', 'حسابداری و دعوت‌ها', 'money', 'panel.accounting*'],
    ['panel.revenue', 'مدل درآمد', 'money', 'panel.revenue*'],
    ['panel.roadmap', 'نقشهٔ اهداف', 'chart', 'panel.roadmap*'],
  ]],
  ['تنظیمات', [
    ['panel.app-settings', 'ورود و پرداخت', 'shield', 'panel.app-settings*'],
    ['panel.security', 'امنیت', 'shield', 'panel.security*'],
    ['panel.logs', 'لاگ درخواست‌ها', 'code', 'panel.logs*'],
    ['panel.studio.tasks', 'صف خودکار', 'code', 'panel.studio.tasks'],
    ['panel.studio.computers', 'کامپیوترهای استودیو', 'code', 'panel.studio.computers'],
    ['panel.developer', 'توسعه‌دهنده (MCP)', 'code', 'panel.developer*'],
  ]],
];
@endphp
<div class="shell">
<nav class="side">
<div class="logo">@include('panel._logo', ['size' => 38]) مدیریت ورق</div>
@foreach($nav as [$group, $items])
@if($group !== '')<small>{{ $group }}</small>@endif
@foreach($items as [$route, $label, $icon, $pattern])
<a href="{{ route($route) }}" class="{{ request()->routeIs($pattern) ? 'on' : '' }}">{!! \App\Support\Icons::svg($icon) !!}{{ $label }}</a>
@endforeach
@endforeach
<div class="me"><span>وارد شده با</span><b>{{ request()->attributes->get('panel_admin')?->email }}</b>
<form method="post" action="{{ route('panel.logout') }}" style="margin-top:8px">@csrf<button class="btn ghost sm" type="submit">خروج</button></form></div>
</nav>
<div class="main">
@hasSection('heading')<header class="top"><div><h2>@yield('heading')</h2><div class="sub">@yield('subheading')</div></div><div class="row">@yield('actions')</div></header>@endif
<main>
@if($phpUpgrade = \App\Support\PhpSecurity::upgradeTo())<div class="flash err" style="flex-direction:column;align-items:flex-start" data-php-warning>
<b>⚠ نسخهٔ PHP این سرور ({{ PHP_VERSION }}) باگ امنیتی خطرناک دارد</b>
<div>از پنل هاست (بخش انتخاب نسخهٔ PHP) آن را به <b class="ltr">{{ $phpUpgrade }}</b> یا جدیدتر ارتقا دهید. این باگ‌ها (PHP2Shell، CVE-2026-109618 و CVE-2026-109619) به هر کسی اجازهٔ اجرای کد روی سرور را می‌دهند و فقط با به‌روزرسانی خود PHP بسته می‌شوند.</div>
</div>@endif
@if(session('ok'))<div class="flash ok">✓ {{ session('ok') }}</div>@endif
@if(session('error'))<div class="flash err">⚠ {{ session('error') }}</div>@endif
@if($errors->any())<div class="flash err" style="flex-direction:column;align-items:flex-start">@foreach($errors->all() as $e)<div>⚠ {{ $e }}</div>@endforeach</div>@endif
@yield('content')
</main>
</div>
</div>
@include('panel._chunked')
</body>
</html>

