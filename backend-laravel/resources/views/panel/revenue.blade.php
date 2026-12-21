@extends('panel.layout')
@section('title', 'مدل درآمد')
@section('heading', 'مدل درآمد')
@section('subheading', 'قیمت‌ها، تقسیم پول، حمایت از سازنده‌ها، دعوت و شرط محتوای طلایی؛ هر چه ذخیره کنید همان لحظه به کار می‌رود')
@section('content')
@php($fa = fn ($n) => strtr(number_format((float) $n), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']))
@php($days = collect($stages)->flatMap(fn ($s) => array_keys($s['prices']))->unique()->sort()->values())
@php($dayNames = [30 => 'یک‌ماهه', 90 => 'سه‌ماهه', 180 => 'شش‌ماهه', 365 => 'یک‌ساله'])
<style>
.stage{border:1px solid var(--line);border-radius:14px;padding:12px;cursor:pointer}
.stage:has(input:checked){border-color:var(--ink);background:var(--soft)}
.stage .head{display:flex;gap:8px;align-items:center;font-weight:700;margin-bottom:8px}
.stage .head input{width:auto}
.stage .price{display:flex;align-items:center;gap:8px;margin-top:6px}
.stage .price span{min-width:70px;font-size:13px;color:var(--mute)}
.field{margin-bottom:14px}
.toggle{display:flex;gap:10px;align-items:flex-start;font-weight:600}
.toggle input{width:auto;margin-top:4px}
.calc output{font-weight:800;font-size:18px}
</style>

<div class="grid g4">
<div class="kpi"><span>مشترک پرداخت‌کننده الان</span><b>{{ $fa($paidMembers) }}</b><em>اشتراک خریده و در جریان</em></div>
<div class="kpi"><span>جایزهٔ دعوت</span><b style="font-size:18px">{{ $paidMode ? 'فقط با خرید دوست' : 'با استفادهٔ دوست' }}</b><em>از {{ $fa($values['referral.paid_after_members']) }} مشترک به بعد: فقط با خرید</em></div>
<div class="kpi"><span>سهم سازنده‌ها</span><b>٪{{ $fa($values['accounting.creator_share_percent']) }}</b><em>از پول هر مشترک</em></div>
<div class="kpi"><span>مرحلهٔ قیمت</span><b style="font-size:18px">{{ $stages[$stage]['name'] ?? 'هنوز انتخاب نشده' }}</b><em>{{ $stage === '' ? 'پلن‌ها همان قیمت فعلی‌شان را دارند' : 'روی پلن‌ها اعمال شده' }}</em></div>
</div>

<form method="post" action="{{ route('panel.revenue.prices') }}">@csrf
<div class="card"><h3>قیمت اشتراک طلایی (تومان)</h3>
<p class="muted" style="margin-top:0">با رشد کتابخانه مرحله را عوض کنید. مرحلهٔ انتخاب‌شده روی پلن‌های همان مدت نوشته می‌شود (پلن نبود، ساخته می‌شود).</p>
<div class="grid g3">
@foreach($stages as $code => $s)
<label class="stage"><div class="head"><input type="radio" name="stage" value="{{ $code }}" @checked(old('stage', $stage === '' ? array_key_first($stages) : $stage) === $code)> {{ $s['name'] }}</div>
@foreach($s['prices'] as $d => $toman)
<div class="price"><span>{{ $dayNames[$d] ?? $fa($d).' روزه' }}</span><input type="text" inputmode="numeric" name="prices[{{ $code }}][{{ $d }}]" value="{{ old("prices.$code.$d", $toman) }}"></div>
@endforeach
</label>
@endforeach
</div>
<div style="margin-top:12px"><span class="muted">پلن‌های فعلی: </span>
@foreach($plans as $p)<span class="badge {{ ($p['active'] ?? true) ? 'b-PAID' : 'b-ARCHIVED' }}">{{ $p['name'] }} · {{ $fa(intdiv((int) $p['price']['amount'], 10)) }} تومان{{ ($p['recommended'] ?? false) ? ' · پیش‌فرض' : '' }}</span> @endforeach
</div>
<button class="btn" style="margin-top:14px" onclick="return confirm('قیمت پلن‌ها عوض شود؟')">اعمال قیمت‌ها</button>
</div>
</form>

<form method="post" action="{{ route('panel.revenue.save') }}">@csrf
<div class="grid g2">
@foreach($groups as $key => $group)
<div class="card"><h3>{{ $group['title'] }}</h3>
@foreach($group['fields'] as $path => [$type, $label, $help])
@php($name = str_replace('.', '__', $path))
<div class="field">
@if($type === 'bool')
<input type="hidden" name="{{ $name }}" value="0">
<label class="toggle"><input type="checkbox" name="{{ $name }}" value="1" @checked(old($name, $values[$path]))> {{ $label }}</label>
@else
<label for="{{ $name }}">{{ $label }}</label>
<input id="{{ $name }}" type="text" inputmode="{{ $type === 'month' ? 'text' : 'decimal' }}" name="{{ $name }}" value="{{ old($name, $values[$path]) }}" @if($type === 'month') placeholder="2026-11" dir="ltr" @endif>
@endif
@if($help !== '')<div class="hint">{{ $help }}</div>@endif
</div>
@endforeach
</div>
@endforeach
</div>
<button class="btn" data-save>ذخیرهٔ تنظیمات</button>
@unless($saved)<span class="muted" style="margin-inline-start:12px">هنوز چیزی ذخیره نشده؛ مقدارهای پیش‌فرض سرور به کار می‌روند.</span>@endunless
</form>

<div class="card calc" style="margin-top:18px"><h3>درآمد مورد انتظار (تخمین)</h3>
<p class="muted" style="margin-top:0">با قیمت پلن پیش‌فرض و سهم سازنده‌های بالا. پیش از کسر کارمزد درگاه، هاست، پهنای باند، پیامک و مالیات.</p>
<div class="grid g4">
<div><label>کاربر فعال ماهانه</label><input type="text" inputmode="numeric" id="c-users" value="1000"></div>
<div><label>درصد مشترک شدن</label><input type="text" inputmode="decimal" id="c-rate" value="3"></div>
<div><label>قیمت پلن پیش‌فرض (تومان)</label><input type="text" inputmode="numeric" id="c-price" value="{{ collect($plans)->firstWhere('recommended', true)['price']['amount'] ?? 0 ? intdiv((int) collect($plans)->firstWhere('recommended', true)['price']['amount'], 10) : 690000 }}"></div>
<div><label>مدت پلن (روز)</label><input type="text" inputmode="numeric" id="c-days" value="{{ $values['premium.default_plan_days'] }}"></div>
</div>
<div class="grid g4" style="margin-top:14px">
<div class="kpi"><span>مشترک</span><output id="o-members">—</output></div>
<div class="kpi"><span>درآمد ماهانه</span><output id="o-month">—</output></div>
<div class="kpi"><span>سهم سازنده‌ها</span><output id="o-creators">—</output></div>
<div class="kpi"><span>سهم ورق</span><output id="o-varagh">—</output></div>
</div>
</div>
<script>
(() => {
  const share = {{ (int) $values['accounting.creator_share_percent'] }} / 100;
  const n = id => parseFloat((document.getElementById(id).value || '0').replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[,٬]/g, '')) || 0;
  const fa = v => Math.round(v).toLocaleString('fa-IR');
  const run = () => {
    const members = Math.round(n('c-users') * n('c-rate') / 100);
    const monthly = members * n('c-price') * 30 / Math.max(1, n('c-days'));
    document.getElementById('o-members').textContent = fa(members);
    document.getElementById('o-month').textContent = fa(monthly) + ' تومان';
    document.getElementById('o-creators').textContent = fa(monthly * share) + ' تومان';
    document.getElementById('o-varagh').textContent = fa(monthly * (1 - share)) + ' تومان';
  };
  document.querySelectorAll('.calc input').forEach(i => i.addEventListener('input', run));
  run();
})();
</script>
@endsection
