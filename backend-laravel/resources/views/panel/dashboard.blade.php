@extends('panel.layout')
@section('title', 'داشبورد')
@section('heading', 'داشبورد')
@section('subheading', 'نمای کلی فروشگاه، کاربران و استفاده از اپ در ۱۴ روز اخیر')
@section('actions')
<a class="btn accent" href="{{ route('panel.books.create') }}">{!! \App\Support\Icons::svg('plus') !!} کتاب جدید</a>
<a class="btn ghost" href="{{ route('panel.import') }}">افزودن خودکار</a>
@endsection
@section('content')
@php($i = fn ($n) => \App\Support\Icons::svg($n))
<div class="grid g6" style="margin-bottom:18px">
<div class="kpi"><div class="ico">{!! $i('book') !!}</div><span>کتاب منتشرشده</span><b>{{ number_format($counts['published']) }}</b><em>از {{ number_format($counts['books']) }} کتاب · {{ $counts['drafts'] }} پیش‌نویس</em></div>
<div class="kpi"><div class="ico">{!! $i('phone') !!}</div><span>نصب اپ</span><b>{{ number_format($summary['installsTotal']) }}</b><em class="{{ $summary['installsNew'] ? 'up' : '' }}">{{ $summary['installsNew'] ? '+'.$summary['installsNew'].' در ۱۴ روز' : 'نصب تازه‌ای نبوده' }}</em></div>
<div class="kpi"><div class="ico">{!! $i('eye') !!}</div><span>فعال در ۷ روز</span><b>{{ number_format($summary['active7d']) }}</b><em>امروز: {{ $summary['active1d'] }} · ۳۰ روز: {{ $summary['active30d'] }}</em></div>
<div class="kpi"><div class="ico">{!! $i('users') !!}</div><span>حساب کاربری</span><b>{{ number_format($counts['readers']) }}</b><em class="{{ $counts['newReaders7d'] ? 'up' : '' }}">{{ $counts['newReaders7d'] ? '+'.$counts['newReaders7d'].' در ۷ روز' : 'ثبت‌نام تازه‌ای نبوده' }}</em></div>
<div class="kpi"><div class="ico">{!! $i('cart') !!}</div><span>فروش موفق</span><b>{{ number_format($counts['paidOrders']) }}</b><em class="{{ $counts['paidOrders7d'] ? 'up' : '' }}">{{ $counts['paidOrders7d'] ? '+'.$counts['paidOrders7d'].' در ۷ روز' : 'این هفته فروشی نبوده' }}</em></div>
<div class="kpi"><div class="ico">{!! $i('money') !!}</div><span>جمع فروش (ریال)</span><b>{{ number_format($counts['revenue']) }}</b><em>۷ روز: {{ number_format($counts['revenue7d']) }}</em></div>
</div>

<div class="grid g21" style="margin-bottom:18px">
<div class="card">
<h3>کاربران فعال در هر روز <small>{{ $summary['opensTotal'] }} بار باز کردن اپ · میانگین {{ $summary['opensPerInstall'] }} بار برای هر نصب</small></h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['activeInstalls']], $summary['daily']), 'title' => 'کاربر فعال'])
<h3 style="margin-top:16px">دقیقه‌های مطالعه در هر روز <small>{{ $reading['activeReaders'] }} مطالعه‌کننده · <a href="{{ route('panel.analytics.reading') }}">جزئیات هر گوشی</a></small></h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['minutes']], $reading['perDay']), 'title' => 'دقیقه مطالعه'])
<h3 style="margin-top:16px">دفعات باز کردن اپ در هر روز</h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['opens']], $summary['daily']), 'title' => 'بار باز کردن'])
</div>
<div class="card">
<h3>نیاز به توجه</h3>
@foreach($attention as $a)
<a class="attn {{ $a['n'] > 0 ? 'hot' : '' }}" href="{{ $a['url'] }}"><span class="dot">{{ $a['n'] }}</span><span>{{ $a['label'] }}</span></a>
@endforeach
<h3 style="margin-top:20px">کار سریع</h3>
<div class="actions">
<a href="{{ route('panel.books.create') }}">{!! $i('plus') !!}<b>کتاب جدید</b><span class="muted">فرم کامل</span></a>
<a href="{{ route('panel.import') }}">{!! $i('import') !!}<b>افزودن خودکار</b><span class="muted">چند PDF یک‌جا</span></a>
<a href="{{ route('panel.books') }}">{!! $i('money') !!}<b>قیمت‌گذاری گروهی</b><span class="muted">از فهرست کتاب‌ها</span></a>
<a href="{{ route('panel.analytics.screens') }}">{!! $i('chart') !!}<b>رفتار کاربران</b><span class="muted">صفحه‌ها و مسیرها</span></a>
</div>
</div>
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>صفحه‌های پربازدید <small>۷ روز</small></h3>
@include('panel._hbars', ['rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::screen($r['screen']), 'n' => $r['visits'], 'sub' => $r['installs'].' گوشی'], $topScreens)])
<a class="btn ghost sm" style="margin-top:10px" href="{{ route('panel.analytics.screens') }}">جزئیات صفحه‌ها</a></div>
<div class="card"><h3>تب‌های پایین چند بار زده شد <small>۷ روز</small></h3>
@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::screen($r['tab']), 'n' => $r['taps'], 'sub' => $r['installs'].' گوشی'], $tabs)])</div>
<div class="card"><h3>جستجوها و کتاب‌های پرطرفدار</h3>
@include('panel._hbars', ['rows' => array_map(fn ($r) => ['t' => '🔎 '.$r['detail'], 'n' => $r['count']], $topSearches)])
@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => $r['detail'], 'n' => $r['count'], 'sub' => \App\Support\EventLabels::event($r['name'])], $topBooks)])</div>
</div>

<div class="grid g2">
<div class="card"><h3>آخرین سفارش‌ها <a class="btn ghost sm" href="{{ route('panel.orders') }}">همه</a></h3>
<div class="tablewrap"><table><thead><tr><th>کتاب</th><th class="num">مبلغ</th><th>وضعیت</th><th>زمان</th></tr></thead><tbody>
@forelse($orders as $o)
<tr><td>{{ $o['bookTitle'] ?? '—' }}</td><td class="num">{{ number_format($o['price']['amount']) }} {{ $o['price']['currency'] }}</td><td><span class="badge b-{{ $o['status'] }}">{{ $o['status'] }}</span></td><td class="muted ltr">{{ \App\Support\EventLabels::when($o['createdAt']) }}</td></tr>
@empty<tr><td colspan="4" class="empty">هنوز سفارشی ثبت نشده است.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><h3>آخرین گوشی‌های فعال <a class="btn ghost sm" href="{{ route('panel.analytics.installs') }}">همه</a></h3>
<div class="tablewrap"><table><thead><tr><th>گوشی</th><th class="num">باز کردن</th><th class="num">فروشگاه</th><th class="num">نمایه</th><th>آخرین فعالیت</th></tr></thead><tbody>
@forelse($recentInstalls as $r)
<tr><td><a href="{{ route('panel.analytics.install', $r['installId']) }}">{{ $r['deviceModel'] ?? 'نامشخص' }}</a> <span class="muted ltr">{{ substr($r['installId'], 0, 6) }}</span></td><td class="num">{{ $r['openCount'] }}</td><td class="num">{{ $r['visits']['store'] ?? 0 }}</td><td class="num">{{ $r['visits']['profile'] ?? 0 }}</td><td class="muted ltr">{{ \App\Support\EventLabels::when($r['lastSeenAt']) }}</td></tr>
@empty<tr><td colspan="5" class="empty">هنوز گوشی‌ای گزارش نداده است.</td></tr>@endforelse
</tbody></table></div></div>
</div>

<div class="card" style="margin-top:18px"><h3>آخرین کارهای مدیریتی و امنیتی</h3>
<ul class="timeline">
@forelse($audit as $a)
<li><time>{{ \App\Support\EventLabels::when($a['at'], 'm-d H:i') }}</time><div><span class="chip gray">{{ $a['entity'] }}</span><b>{{ $a['action'] }}</b> <span class="muted">{{ $a['details'] }}</span></div></li>
@empty<li class="empty" style="display:block">—</li>@endforelse
</ul></div>
@endsection
