@extends('panel.layout')
@section('title', 'نقشهٔ اهداف')
@section('heading', 'نقشهٔ اهداف')
@section('subheading', 'مسیر ورق در چهار مرحله و اینکه الان کجای آن هستیم؛ روی هر مرحله بروید تا جزئیاتش را ببینید')
@section('actions')<form method="post" action="{{ route('panel.roadmap.refresh') }}">@csrf<button class="btn ghost">اندازه‌گیری دوباره</button></form>@endsection
@section('content')
@php
  $fa = fn ($n) => \App\Support\Fa::num($n);
  $pct = fn ($r) => \App\Support\Fa::num((int) round($r * 100)).'٪';
  $show = fn ($v, $c) => $v === null ? 'بدون داده' : (($c['format'] ?? null) === 'percent' ? $pct($v) : \App\Support\Fa::num(round($v, 1) == (int) $v ? (int) $v : round($v, 1)));
  $statusName = ['done' => 'تکمیل', 'current' => 'فعلی', 'locked' => 'قفل'];
  $circ = 2 * M_PI * 42;
  $current = $map['current'];
@endphp
<style>
.rm{--rm-blue:#2563eb;--rm-blue-soft:#e3ecfe;--rm-gray:#b9b9bf}
@media(prefers-color-scheme:dark){.rm{--rm-blue:#6ea0ff;--rm-blue-soft:#1b2a4a;--rm-gray:#4a4a52}}
.rm-bar{height:12px;border-radius:99px;background:var(--soft);border:1px solid var(--line);overflow:hidden}
.rm-bar>i{display:block;height:100%;border-radius:99px;background:linear-gradient(90deg,var(--ok),var(--rm-blue));width:0;animation:rm-grow 1.1s ease-out forwards}
@keyframes rm-grow{to{width:var(--w)}}
.rm-head{display:flex;flex-wrap:wrap;gap:8px 24px;align-items:baseline;margin-bottom:10px}
.rm-head b.big{font-size:26px}
.rm-path{display:flex;align-items:flex-start;justify-content:space-between;gap:0;padding:44px 6px 10px}
.rm-step{position:relative;flex:0 0 150px;display:flex;flex-direction:column;align-items:center;text-align:center;cursor:pointer;outline:none;border-radius:16px;padding:6px 4px}
.rm-step:focus-visible{box-shadow:0 0 0 3px var(--rm-blue)}
.rm-ring{position:relative;width:104px;height:104px;border-radius:50%}
.rm-ring svg{width:100%;height:100%;transform:rotate(-90deg)}
.rm-ring .track{fill:none;stroke:var(--line);stroke-width:8}
.rm-ring .fill{fill:none;stroke-width:8;stroke-linecap:round;stroke-dasharray:{{ $circ }};stroke-dashoffset:{{ $circ }};animation:rm-fill 1.2s ease-out .15s forwards}
@keyframes rm-fill{to{stroke-dashoffset:var(--off)}}
.rm-ring .num{position:absolute;inset:0;display:grid;place-items:center;font-weight:700;font-size:19px}
.rm-done .fill{stroke:var(--ok)}
.rm-current .fill{stroke:var(--rm-blue)}
.rm-locked .fill{stroke:var(--rm-gray)}
.rm-locked .num,.rm-locked .rm-name{color:var(--mute)}
.rm-current .rm-ring{animation:rm-pulse 2.2s ease-in-out infinite}
@keyframes rm-pulse{0%,100%{box-shadow:0 0 0 0 color-mix(in srgb,var(--rm-blue) 35%,transparent)}50%{box-shadow:0 0 0 12px color-mix(in srgb,var(--rm-blue) 0%,transparent)}}
.rm-name{margin-top:8px;font-weight:700}
.rm-chip{display:inline-block;margin-top:4px;padding:1px 10px;border-radius:99px;font-size:12px}
.rm-done .rm-chip{background:var(--ok-soft);color:var(--ok)}
.rm-current .rm-chip{background:var(--rm-blue-soft);color:var(--rm-blue)}
.rm-locked .rm-chip{background:var(--soft);color:var(--mute)}
.rm-link{flex:1;height:6px;margin-top:55px;border-radius:99px;background:var(--line);min-width:20px}
.rm-link.on{background:var(--ok)}
.rm-link.half{background:linear-gradient(270deg,var(--ok),var(--rm-blue))}
.rm-here{position:absolute;top:-38px;left:50%;transform:translateX(-50%);white-space:nowrap;background:var(--rm-blue);color:#fff;font-size:12px;padding:3px 10px;border-radius:99px;animation:rm-bob 1.8s ease-in-out infinite}
.rm-here:after{content:"";position:absolute;bottom:-5px;left:50%;transform:translateX(-50%);border:6px solid transparent;border-bottom:0;border-top-color:var(--rm-blue)}
@keyframes rm-bob{0%,100%{transform:translate(-50%,0)}50%{transform:translate(-50%,-4px)}}
.rm-tip{display:none;position:absolute;top:100%;z-index:20;width:360px;padding-top:10px;text-align:right;cursor:auto}
.rm-tip>div{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px 16px;box-shadow:0 10px 30px rgba(0,0,0,.14)}
.rm-step:hover .rm-tip,.rm-step:focus-within .rm-tip,.rm-step.open .rm-tip{display:block;animation:rm-in .18s ease-out}
@keyframes rm-in{from{opacity:0;transform:translateY(-4px)}to{opacity:1;transform:none}}
.rm-step:first-of-type .rm-tip{right:0}
.rm-step:last-of-type .rm-tip{left:0}
.rm-step:not(:first-of-type):not(:last-of-type) .rm-tip{left:50%;margin-left:-180px}
.rm-tip h4{margin:12px 0 6px;font-size:13.5px;color:var(--mute);font-weight:600}
.rm-tip h4:first-child{margin-top:0}
.rm-tip ul{margin:0;padding-right:18px}
.rm-crit{padding:8px 0;border-top:1px dashed var(--line)}
.rm-crit:first-of-type{border-top:0}
.rm-crit .row1{display:flex;justify-content:space-between;gap:8px;align-items:center}
.rm-crit .ok{color:var(--ok);font-weight:700}
.rm-crit .val{font-size:12.5px;color:var(--mute)}
.rm-mini{height:6px;border-radius:99px;background:var(--soft);overflow:hidden;margin-top:5px}
.rm-mini>i{display:block;height:100%;background:var(--rm-blue)}
.rm-crit.met .rm-mini>i{background:var(--ok)}
.rm-manual{display:flex;gap:6px;margin-top:6px}
.rm-manual input{padding:5px 8px;font-size:13px}
.rm-decision{background:var(--soft);border-radius:12px;padding:8px 10px}
@media(max-width:760px){
  .rm-path{flex-direction:column;align-items:stretch;padding:30px 0 0}
  .rm-step{flex:none;flex-direction:row;flex-wrap:wrap;align-items:center;gap:14px;text-align:right}
  .rm-ring{width:76px;height:76px}.rm-ring .num{font-size:16px}
  .rm-step>.rm-txt{flex:1}
  .rm-link{flex:none;width:6px;height:28px;min-width:0;margin:4px 35px}
  .rm-here{top:-26px;left:auto;right:0;transform:none;animation:none}
  .rm-here:after{left:30px}
  .rm-tip,.rm-step:first-of-type .rm-tip,.rm-step:last-of-type .rm-tip,.rm-step:not(:first-of-type):not(:last-of-type) .rm-tip{position:static;width:100%;margin:0;padding-top:4px}
}
@media(prefers-reduced-motion:reduce){.rm *{animation:none!important}.rm-bar>i{width:var(--w)}.rm-ring .fill{stroke-dashoffset:var(--off)}}
</style>

<div class="rm">
<div class="card">
<div class="rm-head">
<b class="big">{{ $pct($map['whole']) }} از مسیر</b>
@if($current)<span>فاز فعلی: <b>{{ $current['title'] }}</b> · {{ $fa($map['daysInPhase']) }} روز در این فاز @if($map['chosenByHand'])<span class="muted">(دستی)</span>@endif</span>
@else<span><b>همهٔ مرحله‌ها تکمیل شده‌اند</b> 🎉</span>@endif
</div>
<div class="rm-bar" role="progressbar" aria-valuenow="{{ (int) round($map['whole'] * 100) }}" aria-valuemin="0" aria-valuemax="100"><i style="--w:{{ round($map['whole'] * 100, 1) }}%"></i></div>
<p class="hint">اندازه‌گیری: {{ \App\Support\EventLabels::when($map['measuredAt']->getTimestampMs(), 'Y-m-d H:i') }} · هر یک ساعت به‌روز می‌شود</p>
</div>

<div class="card" style="overflow:visible">
<div class="rm-path">
@foreach($map['phases'] as $i => $p)
@if($i > 0)<div class="rm-link {{ $p['status'] === 'done' ? 'on' : ($p['status'] === 'current' ? 'half' : '') }}" aria-hidden="true"></div>@endif
<div class="rm-step rm-{{ $p['status'] }}" tabindex="0" role="button" aria-expanded="false" aria-controls="rm-tip-{{ $p['id'] }}" data-step>
@if($p['status'] === 'current')<div class="rm-here">شما اینجا هستید</div>@endif
<div class="rm-ring"><svg viewBox="0 0 100 100" aria-hidden="true"><circle class="track" cx="50" cy="50" r="42"/><circle class="fill" cx="50" cy="50" r="42" style="--off:{{ $circ * (1 - $p['progress']) }}"/></svg><span class="num">{{ $pct($p['progress']) }}</span></div>
<div class="rm-txt"><div class="rm-name">{{ $p['title'] }}</div><span class="rm-chip">{{ $statusName[$p['status']] }}</span></div>
<div class="rm-tip" id="rm-tip-{{ $p['id'] }}" role="dialog" aria-label="{{ $p['title'] }}"><div>
<h4>این مرحله چیست</h4><p style="margin:0">{{ $p['summary'] }}</p>
<h4>اهداف</h4><ul>@foreach($p['goals'] ?? [] as $g)<li>{{ $g }}</li>@endforeach</ul>
<h4>شرط عبور</h4>
@foreach($p['criteria'] as $c)
<div class="rm-crit {{ $c['met'] ? 'met' : '' }}">
<div class="row1"><span>{{ $c['label'] }} @if($c['met'])<span class="ok" aria-label="برقرار">✓</span>@endif @if($c['source'] === 'manual')<span class="chip gray" style="font-size:11px">دستی</span>@endif</span>
<span class="val">{{ $show($c['value'], $c) }} / {{ ($c['op'] ?? '>=') === '<' ? 'کمتر از ' : '' }}{{ $show((float) $c['target'], $c) }}</span></div>
<div class="rm-mini"><i style="width:{{ round($c['ratio'] * 100, 1) }}%"></i></div>
@if($c['source'] !== 'auto')
<form method="post" action="{{ route('panel.roadmap.manual') }}" class="rm-manual">@csrf<input type="hidden" name="metric" value="{{ $c['metric'] }}">
<input type="number" name="value" step="any" min="0" placeholder="{{ ($c['format'] ?? null) === 'percent' ? 'درصد، مثلاً ۱۵' : 'مقدار' }}" value="{{ $c['value'] === null ? '' : (($c['format'] ?? null) === 'percent' ? round($c['value'] * 100, 1) : $c['value']) }}" aria-label="مقدار دستی {{ $c['label'] }}">
<button class="btn ghost sm">ثبت</button></form>
@endif
</div>
@endforeach
<h4>تصمیم بعدی بعد از رسیدن به این مرحله</h4><div class="rm-decision">{{ $p['next_decision'] }}</div>
</div></div>
</div>
@endforeach
</div>
</div>

<div class="card"><h3>تعیین فاز فعلی</h3>
<form method="post" action="{{ route('panel.roadmap.phase') }}" class="row">@csrf
<select name="phase" style="max-width:260px"><option value="auto" @selected(! $map['chosenByHand'])>خودکار، از روی شرط‌های عبور</option>
@foreach($map['phases'] as $p)<option value="{{ $p['id'] }}" @selected($map['chosenByHand'] && $current && $current['id'] === $p['id'])>{{ $p['title'] }}</option>@endforeach</select>
<button class="btn ghost">ذخیره</button></form>
<p class="hint">در حالت خودکار، فاز فعلی اولین مرحله‌ای است که همهٔ شرط‌هایش برقرار نیست. شاخصی که هنوز داده ندارد را می‌توانید در کارت همان مرحله دستی وارد کنید. متن‌ها، هدف‌ها و وزن‌ها در فایل <code class="ltr">resources/roadmap.json</code> روی سرور هستند.</p></div>
</div>

<script>
// On a phone there is no hover: a tap opens a phase's card and another tap (or a tap elsewhere, or Esc) closes it.
(function () {
  const steps = document.querySelectorAll('[data-step]');
  const close = (except) => steps.forEach(s => { if (s !== except) { s.classList.remove('open'); s.setAttribute('aria-expanded', 'false'); } });
  steps.forEach(s => {
    s.addEventListener('click', e => {
      if (e.target.closest('.rm-tip')) return; // typing a value inside the card
      const open = !s.classList.contains('open');
      close(s);
      s.classList.toggle('open', open);
      s.setAttribute('aria-expanded', String(open));
    });
    s.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { if (e.target === s) { e.preventDefault(); s.click(); } } if (e.key === 'Escape') { close(null); s.blur(); } });
    s.addEventListener('focusin', () => s.setAttribute('aria-expanded', 'true'));
    s.addEventListener('focusout', () => { if (!s.classList.contains('open')) s.setAttribute('aria-expanded', 'false'); });
  });
  document.addEventListener('click', e => { if (!e.target.closest('[data-step]')) close(null); });
})();
</script>
@endsection
