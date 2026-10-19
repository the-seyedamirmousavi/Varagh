@extends('panel.layout')
@section('title', 'همهٔ رویدادها')
@section('heading', 'همهٔ رویدادها')
@section('subheading', 'لاگ خام، جدیدترین بالا')
@section('actions')<a class="btn ghost" href="{{ route('panel.analytics.export') }}">دانلود CSV</a>@endsection
@section('content')
@include('panel._anav')
<form class="card row" method="get">
<select name="name" style="max-width:260px"><option value="">همهٔ رویدادها</option>@foreach($names as $n)<option value="{{ $n }}" @selected(($filter['name'] ?? null) === $n)>{{ \App\Support\EventLabels::event($n) }} ({{ $n }})</option>@endforeach</select>
<input type="text" name="installId" value="{{ $filter['installId'] ?? '' }}" placeholder="شناسهٔ کامل گوشی (اختیاری)" class="ltr" style="max-width:360px">
<button class="btn ghost">فیلتر</button></form>
<div class="card"><div class="tablewrap"><table><thead><tr><th>زمان</th><th>گوشی</th><th>رویداد</th><th>صفحه</th><th>جزئیات</th></tr></thead><tbody>
@forelse($rows as $e)
<tr><td class="muted ltr">{{ \App\Support\EventLabels::when($e['clientTime'], 'm-d H:i:s') }}</td>
<td><a class="ltr" href="{{ route('panel.analytics.install', $e['installId']) }}">{{ substr($e['installId'], 0, 8) }}</a>@if($e['openIndex']) <span class="chip gray">اجرای {{ $e['openIndex'] }}</span>@endif</td>
<td>{{ \App\Support\EventLabels::event($e['name']) }}</td><td>{{ \App\Support\EventLabels::screen($e['screen']) }}</td><td class="muted">{{ \App\Support\EventLabels::describe($e) }}</td></tr>
@empty<tr><td colspan="5" class="empty">رویدادی پیدا نشد.</td></tr>@endforelse
</tbody></table></div>
<div class="pager">@if($page > 0)<a class="btn ghost sm" href="?{{ http_build_query(array_filter($filter) + ['page' => $page - 1]) }}">قبلی</a>@endif
<span class="muted">صفحه {{ $page + 1 }}</span>
@if(count($rows) === 100)<a class="btn ghost sm" href="?{{ http_build_query(array_filter($filter) + ['page' => $page + 1]) }}">بعدی</a>@endif</div></div>
@endsection
