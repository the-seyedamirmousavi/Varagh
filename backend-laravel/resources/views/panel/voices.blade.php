@extends('panel.layout')
@section('title', 'صداها')
@section('heading', 'صداها و گزارش‌ها')
@section('subheading', 'کتاب‌های صوتی که کاربران ضبط کرده‌اند فوراً منتشر می‌شوند؛ با ' . config('varagh.voices.hide_after_reports') . ' گزارش باز تا تصمیم شما پنهان می‌مانند')
@section('content')
@php($fa = fn ($n) => strtr(number_format((int) $n), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']))
@php($reasonNames = ['COPYRIGHT' => 'حق نشر', 'INAPPROPRIATE' => 'نامناسب', 'SPAM' => 'هرزنامه', 'OTHER' => 'دیگر'])
@php($statusNames = ['DRAFT' => ['پیش‌نویس', 'PENDING'], 'PUBLISHED' => ['منتشرشده', 'PAID'], 'HIDDEN' => ['پنهان', 'ARCHIVED'], 'REMOVED' => ['حذف‌شده', 'FAILED']])
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>منتشرشده</span><b>{{ $fa($totals['published']) }}</b><em>{{ $fa($totals['listeners']) }} شنونده</em></div>
<div class="kpi"><span>گزارش باز</span><b>{{ $fa(count($reports)) }}</b><em>منتظر تصمیم شما</em></div>
<div class="kpi"><span>پنهان</span><b>{{ $fa($totals['hidden']) }}</b><em>با گزارش یا به خواست سازنده</em></div>
<div class="kpi"><span>حذف‌شده</span><b>{{ $fa($totals['removed']) }}</b><em>با تأیید گزارش</em></div>
</div>

@if($pendingGold->count())
<div class="card"><h3>👑 اولین صدای طلایی سازنده‌ها</h3>
<p class="muted" style="margin-top:0">تا تأیید شما برای همه رایگان پخش می‌شود و دقیقه‌هایش طلایی حساب نمی‌شود. این بررسی را در «مدل درآمد» می‌شود خاموش کرد.</p>
@foreach($pendingGold as $w)
<div class="row" style="justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--line)">
<div><b>🎧 {{ $w->title }}</b> <span class="muted">· {{ ($c = $creators->get($w->creator_id)) ? ($c->display_name ?: $c->username) : '—' }} · {{ $fa($w->chapter_count) }} فصل · {{ $fa(intdiv((int) $w->duration_ms, 60000)) }} دقیقه</span></div>
<div class="row">
<form method="post" action="{{ route('panel.voices.gold', $w->id) }}">@csrf<input type="hidden" name="accept" value="1"><button class="btn sm">تأیید طلایی</button></form>
<form method="post" action="{{ route('panel.voices.gold', $w->id) }}">@csrf<input type="hidden" name="accept" value="0"><button class="btn ghost sm">رایگان بماند</button></form>
</div></div>
@endforeach</div>
@endif

<div class="card"><h3>🚩 گزارش‌ها</h3>
@forelse($reports as $r)
<div class="row" style="justify-content:space-between;align-items:flex-start;padding:12px 0;border-bottom:1px solid var(--line)">
<div style="flex:1;min-width:260px">
<b>{{ $r['targetType'] === 'WORK' ? '🎧 ' : '💬 ' }}{{ $r['title'] }}</b>
@if($r['hidden'])<span class="badge b-ARCHIVED">پنهان شده</span>@endif
<div class="muted" style="font-size:13px;margin-top:4px">{{ $fa($r['count']) }} گزارش: @foreach($r['reasons'] as $reason => $n){{ $reasonNames[$reason] ?? $reason }} ({{ $fa($n) }}) @endforeach</div>
@foreach($r['details'] as $d)<div style="font-size:13px;margin-top:4px">«{{ $d }}»</div>@endforeach
</div>
<div class="row">
<form method="post" action="{{ route('panel.voices.decide') }}" onsubmit="return confirm('حذف شود؟')">@csrf<input type="hidden" name="targetType" value="{{ $r['targetType'] }}"><input type="hidden" name="targetId" value="{{ $r['targetId'] }}"><input type="hidden" name="uphold" value="1"><button class="btn bad sm">حذف</button></form>
<form method="post" action="{{ route('panel.voices.decide') }}">@csrf<input type="hidden" name="targetType" value="{{ $r['targetType'] }}"><input type="hidden" name="targetId" value="{{ $r['targetId'] }}"><input type="hidden" name="uphold" value="0"><button class="btn ghost sm">مشکلی ندارد</button></form>
</div></div>
@empty
<p class="empty">گزارش بازی نیست. 🎉</p>
@endforelse</div>

<div class="card"><h3>تازه‌ترین صداها</h3>
@if($works->count())
<div class="tablewrap"><table><thead><tr><th>عنوان</th><th>سازنده</th><th class="num">فصل</th><th>دسترسی</th><th class="num">شنونده</th><th class="num">امتیاز</th><th>وضعیت</th></tr></thead><tbody>
@foreach($works as $w)
<tr><td>{{ $w->title }}</td><td>{{ ($c = $creators->get($w->creator_id)) ? ($c->display_name ?: $c->username) : '—' }}</td>
<td class="num">{{ $fa($w->chapter_count) }}</td><td>{{ $w->access === 'GOLD' ? ($w->gold_status === 'PENDING' ? '👑 منتظر بررسی' : '👑 طلایی') : 'رایگان' }}</td>
<td class="num">{{ $fa($w->listeners) }}</td><td class="num">{{ $w->rating() ?? '—' }}</td>
<td><span class="badge b-{{ $statusNames[$w->status][1] ?? 'PENDING' }}">{{ $statusNames[$w->status][0] ?? $w->status }}</span></td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">هنوز کسی صدایی ضبط نکرده.</p>@endif</div>
@endsection
