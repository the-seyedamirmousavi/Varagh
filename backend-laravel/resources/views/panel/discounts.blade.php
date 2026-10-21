@extends('panel.layout')
@section('title', 'تخفیف‌ها')
@section('heading', 'تخفیف‌ها')
@section('subheading', 'تخفیف با شرط: کدام کتاب‌ها، برای چه کسانی، چند نفر و تا کی — از اینجا یا با گفت‌وگو در Claude Code (بخش توسعه‌دهنده)')
@section('actions')<a class="btn accent" href="{{ route('panel.discounts.create') }}">{!! \App\Support\Icons::svg('plus') !!} تخفیف جدید</a>@endsection
@section('content')
@php($status = ['RUNNING' => ['در جریان', 'PAID'], 'SCHEDULED' => ['زمان‌بندی‌شده', 'PENDING'], 'ENDED' => ['تمام‌شده', 'ARCHIVED'], 'OFF' => ['خاموش', 'FAILED']])
@php($fa = fn ($n) => strtr((string) $n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']))
@forelse($rows as $d)
<div class="card">
<div class="row" style="justify-content:space-between;align-items:flex-start">
<div style="flex:1;min-width:240px">
<h3 style="margin:0 0 4px"><a href="{{ route('panel.discounts.edit', $d['id']) }}">{{ $d['name'] }}</a>
<span class="badge b-{{ $status[$d['status']][1] }}">{{ $status[$d['status']][0] }}</span>
@if($d['occasion'])<span class="chip">{{ $d['occasion'] }}</span>@endif
@if($d['createdVia'] === 'MCP')<span class="chip gray">ساخته‌شده با MCP</span>@endif</h3>
<p style="margin:0">{{ $d['summary'] }}</p>
<p class="muted" style="margin:4px 0 0;font-size:13px">{{ $fa($d['books']['count']) }} کتاب پولی را پوشش می‌دهد@if($d['books']['sample']) ({{ implode('، ', array_slice($d['books']['sample'], 0, 3)) }}{{ $d['books']['count'] > 3 ? '، ...' : '' }})@endif</p>
</div>
<div class="row">
<div class="kpi" style="min-width:110px;padding:10px 14px"><span>استفاده‌کننده</span><b style="font-size:22px">{{ $fa($d['people']) }}</b>@if($d['remaining'] !== null)<em>{{ $fa($d['remaining']) }} جای خالی</em>@endif</div>
@if($d['installsCountedSoFar'] !== null)<div class="kpi" style="min-width:110px;padding:10px 14px"><span>نصب‌های شمرده‌شده</span><b style="font-size:22px">{{ $fa($d['installsCountedSoFar']) }}</b><em>از {{ $fa($d['firstInstalls']) }}</em></div>@endif
<div style="display:flex;flex-direction:column;gap:6px">
<a class="btn ghost sm" href="{{ route('panel.discounts.edit', $d['id']) }}">ویرایش و جزئیات</a>
<form method="post" action="{{ route('panel.discounts.toggle', $d['id']) }}">@csrf<button class="btn {{ $d['active'] ? 'ghost' : 'ok' }} sm" style="width:100%">{{ $d['active'] ? 'خاموش کردن' : 'روشن کردن' }}</button></form>
</div></div></div></div>
@empty
<div class="card empty">هنوز تخفیفی نساخته‌اید. «تخفیف جدید» را بزنید، یا از Claude Code بخواهید بسازد.</div>
@endforelse
<div class="card"><h3>چند نمونه</h3>
<ul style="margin:0;padding-right:18px;line-height:2">
<li>۱۰۰ نصب اول اپ، تا یک ماه بعد از نصب، همهٔ کتاب‌ها رایگان: «همهٔ کتاب‌ها» + «نصب‌های اول ۱۰۰» + «۳۰ روز» + ۱۰۰٪.</li>
<li>شب یلدا، کتاب‌های انگیزشی ۵۰٪ برای ۱۰۰ نفر اول: «دسته‌ها» + «همه» + «۱۰۰ نفر اول» + ۵۰٪ + تاریخ شب یلدا.</li>
</ul>
<p class="hint">در این نسخهٔ اپ ورود و پرداخت خاموش است؛ پس فعلاً فقط تخفیف ۱۰۰٪ (رایگان) واقعاً به کاربر می‌رسد. تخفیف کمتر در اپ به‌صورت قیمت کمتر دیده می‌شود ولی دکمهٔ خرید «به‌زودی» است.</p></div>
@endsection
