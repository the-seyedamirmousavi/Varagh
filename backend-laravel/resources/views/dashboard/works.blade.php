@extends('dashboard.layout')
@section('title', 'صداهای من')
@section('content')
@php($statuses = ['PUBLISHED' => 'منتشر شده', 'DRAFT' => 'پیش‌نویس', 'HIDDEN' => 'پنهان', 'REMOVED' => 'حذف‌شده'])
<h1>صداهای من</h1>
<p class="sub">بازدید، شنونده و درآمد هر صدا. صدای بهتر و کاربردی‌تر، درآمد بهتری دارد.</p>
<div class="card">
@if(count($works))
<div class="tablewrap"><table>
<thead><tr><th>عنوان</th><th>دسترسی</th><th>وضعیت</th><th class="num">شنونده (کل)</th><th class="num">دقیقه این ماه</th><th class="num">دقیقهٔ طلایی این ماه</th><th class="num">دقیقهٔ طلایی (کل)</th><th class="num">امتیاز</th><th class="num">درآمد (تومان)</th></tr></thead>
<tbody>
@foreach($works as $w)
<tr>
<td><b>{{ $w['title'] }}</b><br><span class="hint" style="margin:0">{{ $fa($w['chapters']) }} فصل · {{ $fa($w['completions']) }} نفر تا آخر گوش داده‌اند</span></td>
<td>@if($w['access'] === 'GOLD')<span class="badge b-gold">👑 طلایی</span>@else<span class="badge b-free">رایگان</span>@endif</td>
<td>{{ $statuses[$w['status']] ?? $w['status'] }}</td>
<td class="num">{{ $fa($w['listeners']) }}</td>
<td class="num">{{ $fa($w['minutesMonth']) }}</td>
<td class="num">{{ $fa($w['goldMinutesMonth']) }}</td>
<td class="num">{{ $fa($w['goldMinutesAll']) }}</td>
<td class="num">{{ $w['rating'] !== null ? $fa($w['rating'], false).' ★ ('.$fa($w['ratingCount']).')' : '—' }}</td>
<td class="num"><b>{{ $toman($w['earned']) }}</b></td>
</tr>
@endforeach
</tbody></table></div>
<p class="hint">صدای «رایگان» درآمد ندارد ولی شنوندهٔ بیشتر می‌آورد و در کاوش بالاتر می‌رود؛ برای درآمد، در اپ صدا را «فقط طلایی‌ها» کنید.</p>
@else
<p class="hint">هنوز صدایی نساخته‌اید. در اپ، از «صداها ← ضبط کن» شروع کنید.</p>
@endif
</div>
@endsection
