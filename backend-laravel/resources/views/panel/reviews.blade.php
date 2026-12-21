@extends('panel.layout')
@section('title', 'نظر کتاب‌ها')
@section('heading', 'نظر خواننده‌ها دربارهٔ کتاب‌ها')
@section('subheading', $bookTitle ? 'نظرهای «'.$bookTitle.'»' : 'نظرهای گزارش‌شده اول؛ نظری که چند نفر گزارشش کنند تا تصمیم شما پنهان می‌ماند')
@section('actions')
@if($book)<a class="btn ghost" href="{{ route('panel.reviews') }}">همهٔ کتاب‌ها</a><a class="btn ghost" href="{{ route('panel.books.edit', $book) }}">صفحهٔ کتاب</a>@endif
@endsection
@section('content')
<div class="card"><div class="tablewrap"><table><thead><tr><th>کتاب</th><th>امتیاز</th><th>متن</th><th>از</th><th class="num">گزارش</th><th>وضعیت</th><th></th></tr></thead><tbody>
@forelse($items as $r)
<tr @if($r['reports'] > 0) style="background:var(--bad-soft)" @endif>
<td><a href="{{ route('panel.reviews', ['book' => $r['bookId']]) }}">{{ $r['bookTitle'] }}</a></td>
<td style="white-space:nowrap">{{ str_repeat('★', $r['stars']) }}<span class="muted">{{ str_repeat('☆', 5 - $r['stars']) }}</span></td>
<td style="max-width:460px;white-space:pre-wrap">{{ $r['body'] ?? '—' }}</td>
<td>@if($r['userId'])<a href="{{ route('panel.users.show', $r['userId']) }}">{{ $r['user'] ?? 'کاربر' }}</a>@endif<br><span class="muted ltr">{{ \App\Support\EventLabels::when($r['createdAt'], 'Y-m-d') }}</span></td>
<td class="num">{{ $r['reports'] }}</td>
<td>{{ $r['hidden'] ? 'پنهان' : 'نمایش' }}</td>
<td style="white-space:nowrap">
<form method="post" action="{{ route('panel.reviews.decide', $r['id']) }}" class="row" style="gap:6px">@csrf
@if($r['hidden'] || $r['reports'] > 0)<button class="btn sm" name="action" value="SHOW">نمایش</button>@endif
@if(! $r['hidden'])<button class="btn ghost sm" name="action" value="HIDE">پنهان</button>@endif
<button class="btn ghost sm" name="action" value="DELETE" onclick="return confirm('این نظر حذف شود؟')">حذف</button>
</form></td>
</tr>
@empty<tr><td colspan="7" class="empty">هنوز نظری ثبت نشده است.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
