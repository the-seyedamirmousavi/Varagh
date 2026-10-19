@extends('panel.layout')
@section('title', 'گوشی‌ها')
@section('heading', 'تک‌تک گوشی‌ها')
@section('subheading', 'هر نصب اپ یک شناسهٔ ناشناس دارد؛ روی هر ردیف بزنید تا همهٔ کارهایش را ببینید')
@section('content')
@include('panel._anav')
<form class="card row" method="get"><input type="search" name="q" value="{{ $q }}" placeholder="شناسه، مدل گوشی یا نسخهٔ اپ" style="max-width:340px"><button class="btn ghost">جستجو</button></form>
<div class="card"><div class="tablewrap"><table><thead><tr><th>گوشی</th><th>نسخه</th><th class="num">دفعات باز کردن</th><th class="num">رویداد</th><th class="num">فروشگاه</th><th class="num">نمایه</th><th class="num">تاریخچه</th><th class="num">تنظیمات</th><th class="num">کتابخانه</th><th>اولین</th><th>آخرین</th></tr></thead><tbody>
@forelse($result['items'] as $r)
<tr onclick="location='{{ route('panel.analytics.install', $r['installId']) }}'" style="cursor:pointer">
<td><a href="{{ route('panel.analytics.install', $r['installId']) }}"><b>{{ $r['deviceModel'] ?? 'نامشخص' }}</b></a><div class="muted ltr" style="font-size:12px">{{ substr($r['installId'], 0, 8) }} · Android {{ $r['osVersion'] }}</div></td>
<td class="ltr">{{ $r['appVersion'] }}</td><td class="num">{{ $r['openCount'] }}</td><td class="num">{{ $r['eventCount'] }}</td>
@foreach(['store','profile','history','settings','library'] as $sc)<td class="num">{{ $r['visits'][$sc] ?? 0 }}</td>@endforeach
<td class="muted ltr">{{ \App\Support\EventLabels::when($r['firstSeenAt']) }}</td><td class="muted ltr">{{ \App\Support\EventLabels::when($r['lastSeenAt']) }}</td></tr>
@empty<tr><td colspan="11" class="empty">گوشی‌ای پیدا نشد.</td></tr>@endforelse
</tbody></table></div>
@include('panel.pager', ['page' => $result['page'], 'pages' => $result['totalPages'], 'query' => ['q' => $q]])</div>
@endsection
