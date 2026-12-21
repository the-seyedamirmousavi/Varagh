<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
@php
    $downloadUrl ??= (string) config('varagh.site.download_url');
    $canonical = request()->routeIs('site.books')
        ? route('site.books', array_filter(['category'=>$category['slug'] ?? null, 'page'=>$page ?? 0]))
        : url()->current();
@endphp
@if(request()->routeIs('site.invite') || !request()->routeIs('site.*') || !empty($q) || (isset($books) && !$books) || (request()->routeIs('site.book') && empty($book)) || !empty($noIndex))
<meta name="robots" content="noindex,follow">
@endif
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>@yield('title', 'ورق، کتابخوان و کتاب‌فروشی')</title>
<meta name="description" content="@yield('description', 'ورق: کتابخوان PDF فارسی با فروشگاهی از کتاب‌های خوب، کتاب‌های رایگان و چندزبانه، زنجیرهٔ مطالعه و گزارش سالانه. مستقیم دریافت کنید.')">
<meta name="theme-color" content="#F5F7F4" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#121513" media="(prefers-color-scheme: dark)">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="canonical" href="{{ $canonical }}">
<meta property="og:site_name" content="ورق">
<meta property="og:locale" content="fa_IR">
<meta property="og:title" content="@yield('title', 'ورق، کتابخوان و کتاب‌فروشی')">
<meta property="og:description" content="@yield('description', 'کتابخوان PDF فارسی با فروشگاهی از کتاب‌های خوب.')">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:image" content="@yield('og_image', asset('images/varagh-brand-preview.png'))">
<meta name="twitter:card" content="summary_large_image">
<link rel="preload" href="/fonts/vazirmatn_regular.b1fdb4d3f076.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/fonts/vazirmatn_bold.cb6669361748.woff2" as="font" type="font/woff2" crossorigin>
<style>
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_regular.b1fdb4d3f076.woff2) format("woff2");font-weight:400;font-display:swap}
@font-face{font-family:Vazirmatn;src:url(/fonts/vazirmatn_bold.cb6669361748.woff2) format("woff2");font-weight:700;font-display:swap}
:root{--ink:#1E2329;--sub:#5A636E;--green:#1FB51F;--deep:#12861A;--teal:#12A594;--amber:#FFB03A;--bg:#F5F7F4;--char:#2B2B2B;
--glass:rgba(255,255,255,.62);--glass-strong:rgba(255,255,255,.82);--edge:rgba(255,255,255,.75);--line:rgba(30,35,41,.08);
--shadow:0 24px 60px -24px rgba(16,40,26,.28);--radius:28px;color-scheme:light}
@media (prefers-color-scheme:dark){:root{--ink:#ECEFEA;--sub:#A3ADB5;--bg:#111412;--char:#ECEFEA;--glass:rgba(32,37,34,.62);
--glass-strong:rgba(38,44,40,.86);--edge:rgba(255,255,255,.10);--line:rgba(255,255,255,.08);--shadow:0 24px 60px -24px rgba(0,0,0,.6);color-scheme:dark}}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;font-family:Vazirmatn,Tahoma,sans-serif;color:var(--ink);background:var(--bg);line-height:1.85;-webkit-font-smoothing:antialiased;overflow-x:hidden}
body::before{content:"";position:fixed;inset:-20vmax;z-index:-1;pointer-events:none;
background:radial-gradient(38vmax 38vmax at 12% 8%,rgba(31,181,31,.20),transparent 70%),
radial-gradient(34vmax 34vmax at 92% 30%,rgba(90,169,255,.18),transparent 70%),
radial-gradient(40vmax 40vmax at 30% 92%,rgba(255,179,138,.20),transparent 70%)}
a{color:inherit;text-decoration:none}
img{max-width:100%;display:block}
.wrap{width:min(1180px,100% - 32px);margin-inline:auto}
.glass{background:var(--glass);backdrop-filter:blur(18px) saturate(150%);-webkit-backdrop-filter:blur(18px) saturate(150%);
border:1px solid var(--edge);border-radius:var(--radius);box-shadow:var(--shadow)}
/* header */
.nav{position:sticky;top:12px;z-index:20;margin-top:12px}
.nav .glass{display:flex;align-items:center;gap:20px;padding:10px 14px 10px 18px;border-radius:22px}
.brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:20px}
.brand svg{width:38px;height:38px;border-radius:11px}
.nav nav{display:flex;gap:6px;margin-inline-start:auto}
.nav nav a{padding:8px 14px;border-radius:12px;color:var(--sub);font-weight:400}
.nav nav a:hover,.nav nav a.on{color:var(--ink);background:var(--line)}
/* buttons */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:10px;white-space:nowrap;padding:14px 26px;border-radius:999px;font:inherit;font-weight:700;
border:0;cursor:pointer;transition:transform .18s ease,box-shadow .18s ease,background .18s}
.btn:active{transform:scale(.97)}
.btn.primary{background:var(--char);color:var(--bg);box-shadow:0 14px 30px -12px rgba(0,0,0,.45)}
.btn.primary:hover{transform:translateY(-2px)}
.btn.green{background:linear-gradient(135deg,var(--green),var(--teal));color:#fff;box-shadow:0 14px 30px -12px rgba(18,165,148,.6)}
.btn.green:hover{transform:translateY(-2px)}
.btn.ghost{background:var(--glass-strong);color:var(--ink);border:1px solid var(--line)}
.btn.sm{padding:9px 18px;font-size:14px}
.btn svg{width:20px;height:20px}
.chip{display:inline-flex;align-items:center;gap:6px;padding:5px 14px;border-radius:999px;background:rgba(31,181,31,.12);color:var(--deep);font-weight:700;font-size:14px}
@media (prefers-color-scheme:dark){.chip{color:#5EE05A}}
.pill{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:999px;background:var(--glass-strong);border:1px solid var(--edge);font-size:14px;font-weight:400}
.muted{color:var(--sub)}
h1,h2,h3{line-height:1.45;margin:0}
.section{margin-top:84px}
.section-head{display:flex;align-items:end;justify-content:space-between;gap:16px;margin-bottom:22px}
.section-head h2{font-size:clamp(24px,3vw,32px)}
.section-head a{color:var(--deep);font-weight:700}
@media (prefers-color-scheme:dark){.section-head a{color:#5EE05A}}
/* covers and book cards */
.cover{aspect-ratio:2/3;border-radius:14px;overflow:hidden;position:relative;box-shadow:0 18px 36px -16px rgba(10,20,15,.45);
background:linear-gradient(140deg,#1FB51F,#12A594);color:#fff;display:flex;align-items:center;justify-content:center;text-align:center;
padding:14px;font-weight:700;font-size:15px}
.cover img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.books{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:26px 20px}
.book{display:flex;flex-direction:column;gap:10px;transition:transform .25s ease}
.book:hover{transform:translateY(-6px)}
.book:hover .cover{box-shadow:0 26px 44px -18px rgba(10,20,15,.5)}
.book b{font-size:15px;line-height:1.6;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.book small{color:var(--sub);font-size:13px;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.book .meta{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.tag{font-size:12px;font-weight:700;padding:2px 10px;border-radius:999px;background:var(--line);color:var(--sub)}
.tag.free{background:rgba(31,181,31,.14);color:var(--deep)}
@media (prefers-color-scheme:dark){.tag.free{color:#5EE05A}}
.rail{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(150px,170px);gap:20px;overflow-x:auto;padding:6px 4px 22px;scroll-snap-type:x mandatory;scrollbar-width:thin}
.rail .book{scroll-snap-align:start}
/* QR tile */
.qr{background:#fff;border-radius:22px;padding:14px;width:168px;flex:none;box-shadow:0 12px 30px -14px rgba(0,0,0,.35)}
.qr svg{width:100%;height:auto;display:block}
/* footer */
footer{margin-top:96px;padding:34px 0 40px;border-top:1px solid var(--line)}
footer .wrap{display:flex;flex-wrap:wrap;gap:20px;align-items:center;justify-content:space-between}
.enamad{background:#fff;border-radius:14px;padding:6px;line-height:0}
.enamad img{width:72px;height:auto;display:block}
/* entrance */
:focus-visible{outline:3px solid currentColor;outline-offset:4px}
.rise.wait{opacity:0;transform:translateY(22px);transition:opacity .7s ease,transform .7s ease}
.rise.wait.in{opacity:1;transform:none}
@media (prefers-reduced-motion:reduce){.rise{opacity:1;transform:none;transition:none}.book,.btn{transition:none}html{scroll-behavior:auto}}
@media (max-width:420px){.nav .glass{gap:10px;padding:8px 10px}.brand span{display:none}}
@media (max-width:720px){.nav nav a.hide-sm{display:none}.section{margin-top:64px}.books{grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:22px 14px}}
@yield('style')
</style>

@include('site._schema')
</head>
<body>
<header class="nav wrap">
  <div class="glass">
    <a aria-label="خانه ورق" class="brand" href="{{ route('site.home') }}">@include('site._mark')<span>ورق</span></a>
    <nav>
      <a href="{{ route('site.books') }}" class="{{ request()->routeIs('site.books', 'site.book') ? 'on' : '' }}">کتاب‌ها</a>
      <a href="{{ route('site.download') }}" class="hide-sm {{ request()->routeIs('site.download') ? 'on' : '' }}">دانلود</a>
    </nav>
    <a class="btn primary sm" href="{{ route('site.download') }}">دریافت اپ</a>
  </div>
</header>

<main>@yield('content')</main>

<footer>
  <div class="wrap">
    <a aria-label="خانه ورق" class="brand" href="{{ route('site.home') }}">@include('site._mark')<span>ورق</span></a>
    <div class="muted" style="display:flex;gap:22px;flex-wrap:wrap">
      <a href="{{ route('site.books') }}">کتاب‌ها</a>
      <a href="{{ route('site.download') }}">دانلود اپ</a>
      <a data-download href="{{ $downloadUrl }}" rel="noopener">دانلود مستقیم ورق</a>
    </div>
    <div style="display:flex;align-items:center;gap:16px">
      <div class="muted" style="font-size:14px">با ورق می‌خوانم 🌿</div>
      {{-- the eNamad trust seal, exactly as eNamad issued it (it checks the referrer) --}}
      <div class="enamad"><a referrerpolicy='origin' target='_blank' href='https://trustseal.enamad.ir/?id=8387679&Code=VlyY0bnGeknGmoSKrhMldxqYzXqlx2KL'><img referrerpolicy='origin' src='https://trustseal.enamad.ir/logo.aspx?id=8387679&Code=VlyY0bnGeknGmoSKrhMldxqYzXqlx2KL' alt='نماد اعتماد الکترونیکی ورق' width='72' height='72' loading='lazy' style='cursor:pointer' code='VlyY0bnGeknGmoSKrhMldxqYzXqlx2KL'></a></div>
    </div>
  </div>
  <div class="wrap muted" style="margin-top:18px;font-size:12px;opacity:.75"><a href="https://db-ip.com" rel="noopener">IP Geolocation by DB-IP</a> (CC BY 4.0)</div>
</footer>
<script>
(() => {
  if(matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const els = document.querySelectorAll('.rise');
  if (!('IntersectionObserver' in window)) { els.forEach(e => e.classList.add('in')); return; }
  const io = new IntersectionObserver(entries => entries.forEach(e => {
    if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); }
  }), { rootMargin: '0px 0px -8% 0px' });
  const below = Array.from(els).filter(e => e.getBoundingClientRect().top >= innerHeight);
  below.forEach((e, i) => {
    e.classList.add('wait');
    e.style.transitionDelay = (i % 6) * 60 + 'ms';
    io.observe(e);
  });
})();
</script>
@if(request()->routeIs('site.home','site.books','site.book','site.download') && empty($exception))
@include('site._metrics')
@endif
</body>
</html>
