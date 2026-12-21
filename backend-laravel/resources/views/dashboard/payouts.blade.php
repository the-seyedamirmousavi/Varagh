@extends('dashboard.layout')
@section('title', 'درآمد و برداشت')
@section('content')
@php($statuses = ['PENDING' => 'در انتظار واریز', 'PAID' => 'پرداخت شد', 'REJECTED' => 'رد شد', 'CANCELLED' => 'لغو شد'])
@php($when = fn ($t) => $t ? $fa($t->copy()->setTimezone(\App\Services\Accounting\AccountingService::timezone())->format('Y/m/d H:i'), false) : '—')
<h1>درآمد و برداشت</h1>
@if($manualPayouts->isNotEmpty())
<div class="card"><h3>واریزهای ثبت‌شده</h3>
<div class="tablewrap"><table><thead><tr><th>زمان واریز</th><th>مبلغ (تومان)</th><th>شمارهٔ پیگیری</th><th>رسید</th></tr></thead><tbody>
@foreach($manualPayouts as $p)
<tr><td>{{ $when(\Carbon\Carbon::parse($p->created_at)) }}</td><td>{{ $toman($p->debit) }}</td><td>{{ $p->reference }}</td>
<td><a href="{{ route('dashboard.payouts.receipt', $p->entry_id) }}">دانلود رسید · پرداخت شد</a></td></tr>
@endforeach
</tbody></table></div></div>
@endif
<p class="sub">درآمد هر ماه چند روز بعد از تمام شدن ماه قطعی می‌شود و به موجودی شما اضافه می‌شود؛ هرچه صداهایتان بهتر و کاربردی‌تر باشند، این عدد بزرگ‌تر می‌شود.</p>

<div class="grid g4" style="margin-bottom:16px">
<div class="card kpi gold"><span>قابل برداشت</span><b>{{ $toman($o['available']) }}</b><em>تومان</em></div>
<div class="card kpi"><span>در انتظار واریز</span><b>{{ $toman($o['pending']) }}</b><em>تومان</em></div>
<div class="card kpi"><span>برداشت‌شده تا امروز</span><b>{{ $toman($o['paidOut']) }}</b><em>تومان</em></div>
<div class="card kpi"><span>این ماه تا امروز (تخمینی)</span><b>{{ $toman($o['estimate']) }}</b><em>تومان</em></div>
</div>

<div class="grid g2" style="margin-bottom:16px">
<div class="card"><h3>💸 درخواست برداشت</h3>
@if($business['ibanLast4'])
<p style="margin:0 0 12px">به حساب <b>{{ $business['payoutName'] }}</b> · شبا <span class="ltr" style="display:inline-block">IR…{{ $business['ibanLast4'] }}</span></p>
<form method="post" action="{{ route('dashboard.payouts.request') }}">@csrf
<label>مبلغ (تومان)<input name="amount" inputmode="numeric" class="ltr" value="{{ old('amount', intdiv($o['available'], 10)) }}" required></label>
<button class="btn gold-b" @disabled($o['available'] < $minimum)>ثبت درخواست</button>
</form>
<p class="hint">کمترین برداشت {{ $toman($minimum) }} تومان است. واریز معمولاً تا چند روز کاری انجام می‌شود.</p>
@else
<p class="hint" style="margin-top:0">اول شمارهٔ شبا و نام صاحب حساب را در <a href="{{ route('dashboard.profile') }}" style="color:var(--violet);font-weight:700">پروفایل کسب‌وکار</a> ثبت کنید.</p>
@endif
</div>
<div class="card"><h3>📅 درآمد هر ماه</h3>
<div class="tablewrap"><table><thead><tr><th>ماه</th><th class="num">دقیقهٔ طلایی</th><th class="num">شنوندهٔ طلایی</th><th class="num">درآمد (تومان)</th></tr></thead><tbody>
@foreach(array_reverse($o['months']) as $m)
@if($m['earned'] || $m['goldMinutes'])
<tr><td class="ltr" style="text-align:start">{{ $fa($m['month'], false) }} @if($m['estimate'])<span class="badge b-PENDING">تخمینی</span>@endif</td>
<td class="num">{{ $fa($m['goldMinutes']) }}</td><td class="num">{{ $fa($m['goldListeners']) }}</td><td class="num"><b>{{ $toman($m['earned']) }}</b></td></tr>
@endif
@endforeach
</tbody></table></div></div>
</div>

<div class="card"><h3>🧾 تاریخچهٔ برداشت</h3>
@if(count($history))
<div class="tablewrap"><table><thead><tr><th>زمان درخواست</th><th class="num">مبلغ (تومان)</th><th>وضعیت</th><th>توضیح</th><th></th></tr></thead><tbody>
@foreach($history as $h)
<tr><td>{{ $when($h['createdAt']) }}</td><td class="num">{{ $toman($h['amount']) }}</td>
<td><span class="badge b-{{ $h['status'] }}">{{ $statuses[$h['status']] ?? $h['status'] }}</span> @if($h['decidedAt'])<span class="hint">{{ $when($h['decidedAt']) }}</span>@endif</td>
<td>{{ $h['note'] }}</td>
<td>@if($h['status'] === 'PENDING')<form method="post" action="{{ route('dashboard.payouts.cancel', $h['id']) }}">@csrf<button class="btn ghost sm">لغو</button></form>@endif</td></tr>
@endforeach
</tbody></table></div>
@else<p class="hint" style="margin:0">هنوز برداشتی نداشته‌اید.</p>@endif
</div>
@endsection
