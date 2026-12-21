<?php

return <<<'BOOKS_BLADE'
@extends('panel.layout')
@section('title', 'کتاب‌ها')
@section('content')
<div class="row" style="justify-content:space-between;margin-bottom:12px"><h2 style="margin:0">کتاب‌ها</h2>
<div class="row"><a class="btn" href="{{ route('panel.books.create') }}">+ کتاب جدید</a><a class="btn ghost" href="{{ route('panel.import') }}">افزودن خودکار</a><form id="gutenberg-import" method="post" enctype="multipart/form-data" action="{{ route('panel.gutenberg.step') }}" style="margin:0">@csrf<label>فایل CSV گوتنبرگ <input name="catalog" type="file" accept=".csv,text/csv"></label><button class="btn ghost" type="submit" data-mode="manual">آپلود دستی کتاب‌های گوتنبرگ</button><button class="btn ghost" type="submit" data-mode="auto">افزودن خودکار کتاب‌های گوتنبرگ</button></form></div></div>
<div id="gutenberg-status" class="card" hidden>
<progress max="100" value="0" aria-label="پیشرفت واردسازی گوتنبرگ"></progress>
<span role="status"></span>
</div>
<script>
(() => {
    const form = document.getElementById('gutenberg-import');
    const card = document.getElementById('gutenberg-status');
    const buttons = form.querySelectorAll('button');
    const progress = card.querySelector('progress');
    const status = card.querySelector('[role=status]');
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const manual = event.submitter?.dataset.mode === 'manual';
        if (manual && !form.elements.catalog.files.length) {
            form.elements.catalog.focus();
            card.hidden = false;
            status.textContent = 'ابتدا فایل CSV را انتخاب کنید. برای ادامهٔ واردسازی قبلی، دکمهٔ خودکار را بزنید.';
            return;
        }
        buttons.forEach(button => button.disabled = true);
        progress.value = 0;
        card.hidden = false;
        status.textContent = 'در حال آماده‌سازی کاتالوگ…';
        let start = true, failures = 0;
        try {
            for (;;) {
                const body = new FormData(form);
                if (start) body.set('start', '1');
                if (!manual || !start) body.delete('catalog');
                const response = await fetch(form.action, {method: 'POST', body, headers: {Accept: 'application/json'}})
                    .catch(() => null);
                if (!response || [409, 429, 502, 503, 504].includes(response.status)) {
                    const reason = response ? 'HTTP ' + response.status : 'قطع اتصال';
                    if (++failures > 3) throw new Error(reason);
                    const retryAfter = Number(response?.headers.get('Retry-After')) || 5 * failures;
                    status.textContent = reason + ' · تلاش دوباره تا ' + retryAfter + ' ثانیه دیگر…';
                    await new Promise(resolve => setTimeout(resolve, retryAfter * 1000));
                    continue;
                }
                failures = 0;
                if (!response.ok) {
                    const failure = await response.json().catch(() => ({}));
                    throw new Error('HTTP ' + response.status + (failure.message ? ' · ' + failure.message : '') + (failure.reference ? ' · ' + failure.code + ' · شناسهٔ گزارش ' + failure.reference : ''));
                }
                const state = await response.json();
                start = false;
                if (manual) form.elements.catalog.value = '';
                progress.value = state.percent;
                status.textContent = state.percent + '٪ · ' + state.added.toLocaleString('fa-IR') + ' کتاب اضافه شد';
                if (state.done) break;
                await new Promise(resolve => setTimeout(resolve, 600));
            }
        } catch (error) {
            status.textContent = 'واردسازی متوقف شد: ' + error.message + ' · برای ادامه دوباره دکمه را بزنید.';
        } finally {
            buttons.forEach(button => button.disabled = false);
        }
    });
})();
</script>
<form class="card row" method="get">
<input type="search" name="q" value="{{ $q }}" placeholder="جستجوی عنوان یا نویسنده" style="max-width:320px">
<select name="status" style="max-width:180px"><option value="">همه وضعیت‌ها</option>@foreach(['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'] as $v=>$l)<option value="{{ $v }}" @selected($status===$v)>{{ $l }}</option>@endforeach</select>
<button class="btn ghost" type="submit">فیلتر</button></form>

<form method="post" action="{{ route('panel.books.access') }}" class="card">@csrf
<h3>دسترسی گروهی</h3>
<p class="muted" style="margin-top:0">کتاب‌ها را در جدول تیک بزنید و بگویید برای همه رایگان باشند یا فقط برای اعضای طلایی.</p>
<div class="row">
<select name="access" style="max-width:240px"><option value="FREE">رایگان برای همه</option><option value="GOLD">👑 فقط اعضای طلایی</option></select>
<button class="btn" type="submit">اعمال روی کتاب‌های انتخاب‌شده</button></div>
<table style="margin-top:14px"><tr><th style="width:36px"><input type="checkbox" onclick="document.querySelectorAll('.pick').forEach(c=>c.checked=this.checked)"></th><th>عنوان</th><th>نویسنده</th><th>دسترسی</th><th class="num">بازدید طلایی این ماه</th><th>زبان‌ها</th><th>فایل‌ها</th><th>وضعیت</th><th></th></tr>
@forelse($result['items'] as $b)
<tr><td><input class="pick" type="checkbox" name="ids[]" value="{{ $b['id'] }}"></td>
<td><a href="{{ route('panel.books.edit', $b['id']) }}"><b>{{ $b['title'] }}</b></a></td><td class="muted">{{ $b['author'] ?? '' }}</td>
<td>@if(($b['access'] ?? 'FREE') === 'GOLD')<span class="badge" style="background:linear-gradient(135deg,#FFE7A6,#E2B85C);color:#1C1B1F">👑 طلایی</span>@else<span class="badge b-PUBLISHED">رایگان</span>@endif</td><td class="num">{{ number_format($goldViews[$b['id']] ?? 0) }} دقیقه</td>
<td>@php($others = count($b['editions'] ?? []))<span title="{{ collect($b['editions'] ?? [])->map(fn ($e) => \App\Support\Languages::name($e['language']))->prepend(\App\Support\Languages::name($b['language'] ?? 'fa'))->implode('، ') }}">🌐 {{ explode(' (', \App\Support\Languages::name($b['language'] ?? 'fa'))[0] }}@if($others) <span class="badge b-PUBLISHED">+{{ $others }}</span>@endif</span></td>
<td class="muted">{{ $b['hasPdf'] ? 'PDF' : '' }} {{ $b['audiobookAvailable'] ? '· صوتی' : '' }} {{ $b['hasCover'] ? '· جلد' : '' }}</td>
<td><span class="badge b-{{ $b['status'] }}">{{ ['PUBLISHED'=>'منتشرشده','DRAFT'=>'پیش‌نویس','ARCHIVED'=>'بایگانی'][$b['status']] }}</span></td>
<td><div class="row" style="gap:4px;flex-wrap:nowrap"><a class="btn ghost sm" href="{{ route('panel.books.edit', $b['id']) }}">ویرایش</a>
<button class="btn ghost sm" type="submit" form="move-top-{{ $b['id'] }}" title="بالاترین جایگاه فروشگاه">بالاترین</button>
<button class="btn ghost sm" type="submit" form="move-up-{{ $b['id'] }}" title="یک جایگاه بالاتر">↑</button>
<button class="btn ghost sm" type="submit" form="move-down-{{ $b['id'] }}" title="یک جایگاه پایین‌تر">↓</button></div></td></tr>
@empty<tr><td colspan="9" class="muted">کتابی پیدا نشد.</td></tr>@endforelse
</table>
</form>
{{-- The move buttons above submit these forms (a form cannot sit inside the access form). --}}
@foreach($result['items'] as $b)@foreach(['top', 'up', 'down'] as $direction)
<form id="move-{{ $direction }}-{{ $b['id'] }}" method="post" action="{{ route('panel.books.move', [$b['id'], $direction]) }}" hidden>@csrf</form>
@endforeach @endforeach
@include('panel.pager', ['page' => $result['page'], 'pages' => $result['totalPages'], 'query' => ['q' => $q, 'status' => $status]])
@endsection
BOOKS_BLADE;
