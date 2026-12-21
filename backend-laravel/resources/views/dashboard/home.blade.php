@extends('dashboard.layout')
@section('title', 'نمای کلی')
@section('content')
@php
$monthNames = ['ژانویه', 'فوریه', 'مارس', 'آوریل', 'مه', 'ژوئن', 'ژوئیه', 'اوت', 'سپتامبر', 'اکتبر', 'نوامبر', 'دسامبر'];
$mLabel = fn ($m) => $monthNames[(int) substr($m, 5, 2) - 1];
$growth = function ($g) use ($fa) {
    if ($g === null) return '<em>ماه پیش داده‌ای نبود</em>';
    return $g >= 0 ? '<span class="up">▲ '.$fa($g).'٪</span> <em>نسبت به ماه پیش</em>' : '<span class="down">▼ '.$fa(abs($g)).'٪</span> <em>نسبت به ماه پیش</em>';
};
$t = $o['thisMonth'];
@endphp
<h1>سلام {{ ($business['brandName'] ?? '') ?: ($me->display_name ?: $me->username) }} 👋</h1>
<p class="sub">ماه {{ $mLabel($o['month']) }} {{ $fa(substr($o['month'], 0, 4), false) }} · هرچه صداهایت بهتر و کاربردی‌تر باشند، درآمدت بیشتر می‌شود.</p>

<div class="card secret" style="margin-bottom:16px">
<div class="secret-head"><span>✨</span><div><b>رازِ درآمد بیشتر</b><em>درآمد تو با کیفیت و ارزش صداهایت رشد می‌کند؛ هرچه بهتر و کاربردی‌تر، درآمد بهتر.</em></div></div>
<div class="tips">
<div><i>🎧</i><b>کیفیت بالا</b><span>صدای واضح، جای آرام و روایتی گرم که شنیدنش لذت دارد.</span></div>
<div><i>💡</i><b>کاربردی و ارزشمند</b><span>چیزی بساز که شنونده واقعاً به آن نیاز دارد یا عاشقش می‌شود.</span></div>
<div><i>📚</i><b>منظم و پیوسته</b><span>فصل‌های تازه، شنونده‌ها را دوباره به صدای تو برمی‌گرداند.</span></div>
<div><i>🤝</i><b>پروفایل کامل</b><span>معرفی و راه‌های ارتباط، اعتماد شنونده‌ها را بیشتر می‌کند.</span></div>
</div></div>

<div class="grid g4" style="margin-bottom:16px">
<div class="card kpi gold"><span>موجودی قابل برداشت</span><b>{{ $toman($o['available']) }}</b><em>تومان @if($o['pending']) · {{ $toman($o['pending']) }} در انتظار واریز @endif</em></div>
<div class="card kpi"><span>درآمد این ماه (تخمینی)</span><b>{{ $toman($o['estimate']) }}</b><em>تومان؛ آخر ماه قطعی می‌شود</em></div>
<div class="card kpi"><span>دقیقهٔ طلایی این ماه</span><b>{{ $fa($t['goldMinutes']) }}</b>{!! $growth($o['growth']['goldMinutes']) !!}</div>
<div class="card kpi"><span>شنوندهٔ این ماه</span><b>{{ $fa($t['listeners']) }}</b>{!! $growth($o['growth']['listeners']) !!}</div>
</div>

<div class="grid g2" style="margin-bottom:16px">
<div class="card"><h3>💰 درآمد ماه‌به‌ماه <small>تومان؛ کم‌رنگ = تخمین ماه جاری</small></h3>
@include('dashboard._bars', ['id' => 'earn', 'title' => 'درآمد', 'format' => fn ($v) => $fa(intdiv($v, 10)).' تومان',
  'points' => array_map(fn ($m) => ['label' => $mLabel($m['month']), 'value' => $m['earned'], 'muted' => $m['estimate']], $o['months'])])
</div>
<div class="card"><h3>📈 رشد بازدید <small>دقیقهٔ شنیده‌شده در هر ماه</small></h3>
@include('dashboard._lines', ['title' => 'بازدید', 'labels' => array_map(fn ($m) => $mLabel($m['month']), $o['months']), 'series' => [
  ['name' => 'همهٔ دقیقه‌ها', 'color' => '#6C4BF4', 'values' => array_column($o['months'], 'minutes')],
  ['name' => 'دقیقهٔ طلایی', 'color' => '#E2B85C', 'values' => array_column($o['months'], 'goldMinutes')],
]])
</div>
</div>

<div class="grid g2" style="margin-bottom:16px">
<div class="card"><h3>🗓 ۳۰ روز اخیر <small>دقیقه در هر روز</small></h3>
@include('dashboard._bars', ['id' => 'days', 'title' => 'روزانه', 'from' => '#7FE3CF', 'to' => '#12A594', 'format' => fn ($v) => $fa($v).' دقیقه',
  'points' => array_map(fn ($d) => ['label' => $fa((int) substr($d['day'], 8, 2)), 'value' => $d['minutes']], $o['days'])])
</div>
<div class="card"><h3>🎧 شنونده‌ها در هر ماه</h3>
@include('dashboard._lines', ['title' => 'شنونده', 'labels' => array_map(fn ($m) => $mLabel($m['month']), $o['months']), 'series' => [
  ['name' => 'شنونده', 'color' => '#12A594', 'values' => array_column($o['months'], 'listeners')],
  ['name' => 'شنوندهٔ طلایی', 'color' => '#E2B85C', 'values' => array_column($o['months'], 'goldListeners')],
]])
</div>
</div>

<div class="grid g3">
<div class="card kpi"><span>کل درآمد تا امروز</span><b>{{ $toman($o['lifetime']) }}</b><em>تومان، از ماه‌های بسته‌شده</em></div>
<div class="card kpi"><span>برداشت‌شده</span><b>{{ $toman($o['paidOut']) }}</b><em>تومان</em></div>
<div class="card"><h3>✅ کامل بودن پروفایل <small>{{ $fa($business['completeness']) }}٪</small></h3>
<div class="bar"><i style="width:{{ $business['completeness'] }}%"></i></div>
@if($business['completeness'] < 100)<p class="hint">پروفایل کامل‌تر یعنی اعتماد بیشتر شنونده‌ها. <a href="{{ route('dashboard.profile') }}" style="color:var(--violet);font-weight:700">تکمیل پروفایل ←</a></p>@endif
</div>
</div>
@endsection
