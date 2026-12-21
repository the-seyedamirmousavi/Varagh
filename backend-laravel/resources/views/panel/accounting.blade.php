@extends('panel.layout')
@section('title', 'حسابداری و دعوت‌ها')
@section('heading', 'حسابداری و دعوت‌ها')
@section('subheading', 'پول ورودی، سهم ورق و سازندگان از اشتراک طلایی، پرداخت به سازندگان، دقیقه‌های شنیده‌شده و دعوت دوستان')
@section('content')
@php($fa = fn ($n) => strtr((string) $n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']))
@php($rial = fn ($n) => $n === null ? '—' : $fa(number_format((int) $n)))
@php($when = fn ($t) => $t ? $t->copy()->setTimezone(\App\Services\Accounting\AccountingService::timezone())->format('Y-m-d H:i') : '—')
@php($kinds = ['PREMIUM_SALE' => 'فروش اشتراک', 'BOOK_SALE' => 'فروش کتاب', 'BOOK_REFUND' => 'بازگشت وجه کتاب', 'MONTH_CLOSE' => 'بستن ماه', 'PAYOUT' => 'پرداخت به سازنده'])
@php($accountNames = \App\Services\Accounting\AccountingService::ACCOUNTS)

<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><div class="ico">{!! \App\Support\Icons::svg('money') !!}</div><span>طلب سازندگان</span><b>{{ $rial(array_sum(array_column($balances, 'balance'))) }}</b><em>ریال، پرداخت‌نشده</em></div>
<div class="kpi"><span>سهم سازندگان از هر عضو</span><b>{{ $fa($share) }}٪</b><em>بقیه سهم ورق</em></div>
<div class="kpi"><span>دقیقهٔ طلایی {{ $month }}</span><b>{{ $fa(number_format($listening['paidMinutes'])) }}</b><em>از {{ $fa(number_format($listening['listenMinutes'])) }} دقیقهٔ شنیدن</em></div>
<div class="kpi"><span>نرخ دلار</span><b style="font-size:20px">{{ $rial($rate) }}</b><em>ریال؛ برای پرداخت‌های دلاری</em></div>
</div>

@if(count($requests))
<div class="card" style="border:2px solid #E2B85C"><h3>🏦 درخواست‌های برداشت <small>{{ $fa(count($requests)) }} در انتظار</small></h3>
<div class="tablewrap"><table><thead><tr><th>سازنده</th><th class="num">مبلغ (ریال)</th><th>به حساب</th><th class="num">موجودی</th><th>زمان</th><th></th></tr></thead><tbody>
@foreach($requests as $r)
<tr><td>{{ $r['name'] }}</td><td class="num"><b>{{ $rial($r['amount']) }}</b></td>
<td><b>{{ $r['payoutName'] }}</b><br><span class="ltr" style="font-family:monospace">{{ $r['iban'] }}</span></td>
<td class="num">{{ $rial($r['balance']) }}</td><td class="ltr">{{ $when($r['createdAt']) }}</td>
<td><form method="post" action="{{ route('panel.accounting.requests.paid', $r['id']) }}" class="row" style="gap:6px;flex-wrap:nowrap">@csrf
<input type="text" name="note" maxlength="120" placeholder="شمارهٔ پیگیری واریز" style="max-width:150px"><button class="btn ok sm">واریز شد</button></form>
<form method="post" action="{{ route('panel.accounting.requests.reject', $r['id']) }}" class="row" style="gap:6px;flex-wrap:nowrap;margin-top:6px">@csrf
<input type="text" name="reason" maxlength="200" placeholder="دلیل رد" style="max-width:150px"><button class="btn bad sm">رد</button></form></td></tr>
@endforeach</tbody></table></div>
<p class="hint">مبلغ را به همین شبا واریز کنید، بعد «واریز شد» را بزنید تا در دفتر ثبت شود و از طلب سازنده کم شود.</p></div>
@endif

<div class="card"><h3>📅 ماه‌ها <small>ماه میلادی، به وقت تهران</small></h3>
<div class="tablewrap"><table><thead><tr><th>ماه</th><th class="num">اشتراک (کارت، ریال)</th><th class="num">اشتراک (ارز دیجیتال)</th><th class="num">فروش کتاب</th><th class="num">درآمد اشتراکِ این ماه</th><th class="num">سهم سازندگان</th><th class="num">سهم ورق</th><th>وضعیت</th></tr></thead><tbody>
@foreach($months as $m)
<tr class="{{ $m['month'] === $month ? 'on' : '' }}">
<td><a href="{{ route('panel.accounting', ['month' => $m['month']]) }}">{{ $m['month'] }}</a></td>
<td class="num">{{ $rial($m['premiumIrr']) }}</td>
<td class="num">@if($m['premiumUsdCents'])${{ number_format($m['premiumUsdCents'] / 100, 2) }} <span class="muted">≈ {{ $rial($m['premiumUsdIrr']) }}</span>@else — @endif</td>
<td class="num">{{ $rial($m['books']) }}</td>
<td class="num">{{ $rial($m['recognized']) }}</td><td class="num">{{ $rial($m['creators']) }}</td><td class="num">{{ $rial($m['varagh']) }}</td>
<td>@if($m['closed'])<span class="badge b-PAID">بسته شده</span>@elseif($m['month'] === $current)<span class="badge b-PENDING">در جریان</span>@else<span class="badge b-ARCHIVED">باز</span>@endif</td>
</tr>
@endforeach</tbody></table></div>
<p class="hint">پول اشتراک اول به «پیش‌دریافت» می‌رود و روزبه‌روز در طول اشتراک درآمد می‌شود. با بستن هر ماه، سهم آن ماهِ هر عضو پرداخت‌کننده جدا تقسیم می‌شود: {{ $fa($share) }}٪ بین سازندگان صداهای طلایی‌ای که همان عضو گوش داده (به نسبت دقیقه‌ها) و بقیه برای ورق. دقیقه‌های کتاب صوتی فروشگاه سهم ورق است. عضوی که دلاری پرداخته، پولش به ریال بیشتر است و وزن بیشتری دارد. هدیه‌ها و اشتراک‌های دستی پولی ندارند و تقسیم نمی‌شوند. هر ماه {{ $fa(config('varagh.accounting.close_after_days')) }} روز بعد از تمام شدن، خودکار بسته می‌شود.</p></div>



<div class="card"><h3>⚖ تقسیم {{ $month }} @if($closed)<small>بسته شده {{ $when(\Carbon\Carbon::parse($closed->closed_at, 'UTC')) }}</small>@else<small>پیش‌نمایش؛ هنوز ثبت نشده</small>@endif</h3>
<div class="grid g4" style="margin-bottom:12px">
<div class="kpi"><span>اعضای پرداخت‌کننده</span><b>{{ $fa($preview['members']) }}</b></div>
<div class="kpi"><span>درآمد اشتراکِ ماه</span><b>{{ $rial($preview['recognized']) }}</b><em>ریال</em></div>
<div class="kpi"><span>سهم سازندگان</span><b>{{ $rial($preview['recognized'] - $preview['varagh']) }}</b><em>ریال</em></div>
<div class="kpi"><span>سهم ورق</span><b>{{ $rial($preview['varagh']) }}</b><em>ریال</em></div>
</div>
@if(count($preview['creators']))
<div class="tablewrap"><table><thead><tr><th>سازنده</th><th class="num">دقیقهٔ طلایی</th><th class="num">سهم (ریال)</th></tr></thead><tbody>
@foreach(collect($preview['creators'])->sortByDesc('amount') as $id => $c)
<tr><td>{{ $names[$id] ?? '—' }}</td><td class="num">{{ $fa(number_format(intdiv($c['ms'], 60000))) }}</td><td class="num">{{ $rial($c['amount']) }}</td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">در این ماه هیچ عضو پرداخت‌کننده‌ای صدای طلایی گوش نداده است.</p>@endif
@if(! $closed && $ended)
<form method="post" action="{{ route('panel.accounting.close') }}" onsubmit="return confirm('ماه {{ $month }} بسته و سهم سازندگان ثبت شود؟ بعد از بستن تغییر نمی‌کند.')" style="margin-top:12px">@csrf
<input type="hidden" name="month" value="{{ $month }}"><button class="btn">بستن ماه {{ $month }}</button></form>
@endif</div>

@if(count($readerBookRoyalties))
<div class="card"><h3>فروش کتاب کاربران در ماه انتخابی</h3>
<div class="tablewrap"><table><thead><tr><th>کتاب</th><th>فروش خالص (ریال)</th><th>سهم نویسنده (ریال)</th><th>سهم ورق (ریال)</th></tr></thead><tbody>
@foreach($readerBookRoyalties as $sale)
<tr><td>{{ $sale->title }}</td><td>{{ $rial($sale->gross) }}</td><td>{{ $rial($sale->royalty) }}</td><td>{{ $rial($sale->gross - $sale->royalty) }}</td></tr>
@endforeach
</tbody></table></div></div>
@endif
<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>💸 طلب سازندگان</h3>
@if(count($balances))
<div class="tablewrap"><table><thead><tr><th>سازنده</th><th class="num">کسب‌شده</th><th class="num">پرداخت‌شده</th><th class="num">مانده</th><th></th></tr></thead><tbody>
@foreach($balances as $b)
<tr><td>{{ $b['name'] }} @if($b['username'])<span class="muted ltr">{{ '@'.$b['username'] }}</span>@endif</td>
<td class="num">{{ $rial($b['earned']) }}</td><td class="num">{{ $rial($b['paid']) }}</td><td class="num"><b>{{ $rial($b['balance']) }}</b></td>
<td>@if($b['balance'] > 0)
<form method="post" enctype="multipart/form-data" action="{{ route('panel.accounting.payout') }}" class="row" style="gap:6px">@csrf
<input type="hidden" name="userId" value="{{ $b['userId'] }}">
<input type="number" name="amount" min="1" max="{{ $b['balance'] }}" value="{{ $b['balance'] }}" style="max-width:130px">
<input type="text" name="note" maxlength="120" placeholder="شمارهٔ پیگیری" required style="max-width:130px">
<input type="file" name="receipt" accept="image/png,image/jpeg,application/pdf" aria-label="رسید واریز" required>
<button class="btn ok sm">ثبت پرداخت</button></form>@endif</td></tr>
@endforeach</tbody></table></div>
<p class="hint">پول را خودتان (مثلاً کارت به کارت) واریز کنید و اینجا ثبت کنید؛ از طلب سازنده کم می‌شود.</p>
@else<p class="empty">هنوز به هیچ سازنده‌ای بدهکار نیستید.</p>@endif</div>


</div>

<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>🎧 رفتار شنیدن و خواندن {{ $month }}</h3>
<div class="grid g4" style="margin-bottom:10px">
<div class="kpi"><span>شنیدن</span><b>{{ $fa(number_format($listening['listenMinutes'])) }}</b><em>دقیقه</em></div>
<div class="kpi"><span>خواندن</span><b>{{ $fa(number_format($listening['readMinutes'])) }}</b><em>دقیقه</em></div>
<div class="kpi"><span>خواننده/شنونده</span><b>{{ $fa($listening['readers']) }}</b><em>{{ $fa($listening['goldReaders']) }} طلایی</em></div>
<div class="kpi"><span>دقیقهٔ طلایی</span><b>{{ $fa(number_format($listening['paidMinutes'])) }}</b><em>«بازدید» پولی</em></div>
</div>
@if(count($listening['top']))
<div class="tablewrap"><table><thead><tr><th>عنوان</th><th class="num">دقیقه</th><th class="num">دقیقهٔ طلایی</th><th class="num">شنونده</th></tr></thead><tbody>
@foreach($listening['top'] as $t)
<tr><td>{{ $t['type'] === 'VOICE' ? '🎙' : '📚' }} {{ $t['title'] }}</td><td class="num">{{ $fa(number_format($t['minutes'])) }}</td><td class="num">{{ $fa(number_format($t['paidMinutes'])) }}</td><td class="num">{{ $fa($t['readers']) }}</td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">در این ماه هنوز کسی چیزی گوش نداده است.</p>@endif</div>

<div class="card"><h3>🤝 دعوت دوستان <small>هر {{ $fa(config('varagh.referral.every')) }} دوست = {{ $fa(config('varagh.referral.reward_days')) }} روز طلایی</small></h3>
@if(count($leaders))
<div class="tablewrap"><table><thead><tr><th>دعوت‌کننده</th><th class="num">قبول‌شده</th><th class="num">در انتظار</th><th class="num">ردشده</th><th class="num">جایزه</th></tr></thead><tbody>
@foreach($leaders as $l)
<tr><td>{{ $l['name'] }}</td><td class="num">{{ $fa($l['qualified']) }}</td><td class="num">{{ $fa($l['pending']) }}</td><td class="num">{{ $fa($l['rejected']) }}</td><td class="num">{{ $fa($l['rewards']) }}</td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">هنوز کسی با کد دعوت نیامده است.</p>@endif
<p class="hint">دوست دعوت‌شده باید حساب تازه بسازد، تا {{ $fa(config('varagh.referral.redeem_within_days')) }} روز کد را وارد کند و دست‌کم {{ $fa(config('varagh.referral.min_minutes')) }} دقیقه بخواند یا گوش دهد. حساب دوم روی همان گوشی «ردشده» حساب می‌شود.</p></div>
</div>

<details style="margin-top:18px"><summary style="cursor:pointer"><b>جزئیات حسابداری</b> <span class="muted">تراز حساب‌ها و دفتر روزنامه؛ برای حسابدار</span></summary>
<div class="card"><h3>🧾 تراز حساب‌ها <small>ریال</small></h3>
<div class="tablewrap"><table><thead><tr><th>حساب</th><th class="num">بدهکار</th><th class="num">بستانکار</th><th class="num">مانده</th></tr></thead><tbody>
@foreach($trial as $t)
<tr><td>{{ $t['name'] }}</td><td class="num">{{ $rial($t['debit']) }}</td><td class="num">{{ $rial($t['credit']) }}</td><td class="num">{{ $rial(abs($t['debit'] - $t['credit'])) }}</td></tr>
@endforeach</tbody></table></div>
<p class="hint">جمع بدهکار و بستانکار همیشه برابر است (دفتر دوطرفه).</p></div>
<div class="card"><h3>📒 دفتر روزنامه <small>آخرین سندها</small></h3>
@if(count($journal))
<div class="tablewrap"><table><thead><tr><th>زمان</th><th>نوع</th><th>شرح</th><th>حساب‌ها (ریال)</th></tr></thead><tbody>
@foreach($journal as $e)
<tr><td class="ltr">{{ $when($e['at']) }}</td><td>{{ $kinds[$e['kind']] ?? $e['kind'] }}</td>
<td>{{ $e['memo'] }} @if($e['currency'] === 'USD' && $e['original'])<span class="muted">(${{ number_format($e['original'] / 100, 2) }})</span>@endif</td>
<td style="font-size:12px;line-height:1.7">@foreach($e['lines'] as $l)<div>{{ $l['debit'] ? 'بد' : 'بس' }} · {{ $accountNames[$l['account']] ?? $l['account'] }}{{ $l['party'] ? ' ('.($names[$l['party']] ?? substr($l['party'], 0, 8)).')' : '' }}: {{ $rial($l['debit'] ?: $l['credit']) }}</div>@endforeach</td></tr>
@endforeach</tbody></table></div>
@else<p class="empty">هنوز سندی ثبت نشده است.</p>@endif</div>
</details>
@endsection
