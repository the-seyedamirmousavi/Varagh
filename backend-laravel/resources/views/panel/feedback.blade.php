@extends('panel.layout')
@section('title', 'نظرها و نظرسنجی')
@section('heading', 'نظرها و نظرسنجی')
@section('subheading', 'نظر، پیشنهاد و انتقاد خواننده‌ها؛ از نظرسنجی دوره‌ای اپ یا از تنظیمات')
@section('actions')
@if($stats['unread'])<form method="post" action="{{ route('panel.feedback.read') }}">@csrf<button class="btn ghost">همه را خواندم ({{ \App\Support\Fa::num($stats['unread']) }})</button></form>@endif
@endsection
@section('content')
@php($K = \App\Services\Feedback\FeedbackService::CATEGORIES)
@php($q = fn (array $over) => route('panel.feedback', array_filter(array_merge(['category' => $category, 'rating' => $rating, 'unread' => $unread ? 1 : null], $over), fn ($v) => $v !== null && $v !== '')))
<div class="grid g4" style="margin-bottom:18px">
<div class="kpi"><span>میانگین امتیاز (۹۰ روز)</span><b>{{ $stats['average'] !== null ? number_format($stats['average'], 1).' ★' : '—' }}</b><em>از {{ number_format($stats['rated']) }} امتیاز</em></div>
<div class="kpi"><span>نظر در ۹۰ روز</span><b>{{ number_format($stats['count']) }}</b><em>{{ number_format($stats['fromSurvey']) }} از نظرسنجی دوره‌ای</em></div>
<div class="kpi"><span>خوانده‌نشده</span><b>{{ number_format($stats['unread']) }}</b><em><a href="{{ $q(['unread' => 1]) }}">فقط خوانده‌نشده‌ها</a></em></div>
<div class="kpi"><span>نظرسنجی در اپ</span><b style="font-size:20px">{{ $settings['enabled'] ? 'روشن' : 'خاموش' }}</b><em>@if($settings['enabled'])اول بعد از {{ \App\Support\Fa::num($settings['firstAfterDays']) }} روز، سپس هر {{ \App\Support\Fa::num($settings['everyDays']) }} روز@else دیالوگی نشان داده نمی‌شود@endif</em></div>
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>امتیازها</h3>
@include('panel._hbars', ['rows' => array_map(fn ($n, $c) => ['t' => str_repeat('★', $n), 'n' => $c], array_keys($stats['ratings']), $stats['ratings'])])
@if(count($stats['weekly']))
<h3 style="margin-top:16px">میانگین هر هفته</h3>
<div class="tablewrap"><table><thead><tr><th>هفته</th><th class="num">تعداد</th><th class="num">میانگین</th></tr></thead><tbody>
@foreach(array_reverse($stats['weekly']) as $w)<tr><td class="ltr">{{ substr($w['week'], 5) }}</td><td class="num">{{ $w['count'] }}</td><td class="num">{{ number_format($w['average'], 1) }} ★</td></tr>@endforeach
</tbody></table></div>@endif
</div>
<div class="card"><h3>نوع نظر</h3>
@forelse($stats['categories'] as $c => $n)
<a href="{{ $q(['category' => $c]) }}" style="text-decoration:none;display:block">@include('panel._hbars', ['alt' => $c === 'CRITICISM' || $c === 'BUG', 'rows' => [['t' => $K[$c], 'n' => $n]]])</a>
@empty<p class="empty">هنوز نظری نرسیده است.</p>@endforelse
</div>
<form method="post" action="{{ route('panel.feedback.settings') }}" class="card">@csrf
<h3>زمان نشان دادن نظرسنجی</h3>
<label style="display:flex;gap:8px;align-items:center;font-weight:400"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])> دیالوگ نظرسنجی در اپ نشان داده شود</label>
<div class="grid g2" style="gap:10px;margin-top:10px">
<div><label for="fb-first">اولین بار، چند روز پس از نصب</label><input type="number" id="fb-first" name="first_after_days" min="1" max="365" value="{{ $settings['firstAfterDays'] }}"></div>
<div><label for="fb-every">بعد از آن هر چند روز</label><input type="number" id="fb-every" name="every_days" min="1" max="365" value="{{ $settings['everyDays'] }}"></div>
</div>
<label for="fb-q" style="margin-top:10px">پرسش بالای دیالوگ</label>
<input type="text" id="fb-q" name="question" maxlength="120" value="{{ $settings['question'] }}">
<p class="hint">دیالوگ هیچ‌وقت در اولین اجرای اپ یا وسط خواندن نمی‌آید. خواننده می‌تواند «بعداً» یا «دیگر نپرس» بزند؛ «ارسال نظر» در تنظیمات اپ همیشه هست.</p>
<button class="btn" style="margin-top:8px">ذخیره</button>
</form>
</div>

<div class="card"><h3>نظرها @if($category || $rating || $unread)<small><a href="{{ route('panel.feedback') }}">برداشتن فیلتر ✕</a></small>@endif</h3>
<div class="row" style="margin-bottom:10px">@foreach([5, 4, 3, 2, 1] as $n)<a class="chip {{ $rating === $n ? '' : 'gray' }}" href="{{ $q(['rating' => $rating === $n ? null : $n]) }}">{{ str_repeat('★', $n) }}</a>@endforeach
@foreach($K as $k => $l)<a class="chip {{ $category === $k ? '' : 'gray' }}" href="{{ $q(['category' => $category === $k ? null : $k]) }}">{{ $l }}</a>@endforeach</div>
<div class="tablewrap"><table><thead><tr><th>امتیاز و نوع</th><th>متن</th><th>از</th><th>زمان</th></tr></thead><tbody>
@forelse($result['items'] as $f)
<tr @if(! $f['read']) style="background:var(--accent-soft)" @endif>
<td style="white-space:nowrap">@if($f['rating'])<b>{{ str_repeat('★', $f['rating']) }}</b><span class="muted">{{ str_repeat('☆', 5 - $f['rating']) }}</span><br>@endif
@if($f['category'])<span class="chip {{ in_array($f['category'], ['CRITICISM', 'BUG'], true) ? '' : 'gray' }}">{{ $K[$f['category']] ?? $f['category'] }}</span>@endif</td>
<td style="max-width:520px;white-space:pre-wrap">{{ $f['message'] ?? '—' }}</td>
<td>@if($f['userId'])<a href="{{ route('panel.users.show', $f['userId']) }}">{{ $f['user'] ?? 'کاربر' }}</a><br>@endif
@if($f['installId'])<a class="muted" href="{{ route('panel.analytics.install', $f['installId']) }}">📱 {{ $f['deviceModel'] ?? 'گوشی' }}</a>@endif
<br><span class="muted">{{ $f['trigger'] === 'periodic' ? 'نظرسنجی' : 'از تنظیمات' }} · {{ $f['appVersion'] ?? '' }}</span></td>
<td class="muted ltr" style="white-space:nowrap">{{ \App\Support\EventLabels::when($f['createdAt'], 'Y-m-d H:i') }}</td>
</tr>
@empty<tr><td colspan="4" class="empty">هنوز نظری نرسیده است.</td></tr>@endforelse
</tbody></table></div>
@include('panel.pager', ['page' => $result['page'], 'pages' => (int) ceil($result['total'] / max(1, $result['size'])), 'query' => array_filter(['category' => $category, 'rating' => $rating, 'unread' => $unread ? 1 : null])])
</div>
@endsection
