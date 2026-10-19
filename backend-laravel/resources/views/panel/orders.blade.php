@extends('panel.layout')
@section('title', 'سفارش‌ها')
@section('content')
<h2>سفارش‌ها و دسترسی کاربران</h2>
<form class="card row" method="get"><select name="status" style="max-width:200px"><option value="">همهٔ وضعیت‌ها</option>@foreach(['PENDING','PAID','FAILED','CANCELLED','EXPIRED','REFUNDED','DISPUTED'] as $s)<option @selected($status===$s)>{{ $s }}</option>@endforeach</select><button class="btn ghost">فیلتر</button></form>
<div class="card"><table><tr><th>کتاب</th><th>کاربر</th><th>مبلغ</th><th>وضعیت</th><th>زمان</th><th></th></tr>
@forelse($rows as $o)
<tr><td>{{ $o['bookTitle'] ?? '—' }}</td><td class="ltr">{{ $o['user'] }}</td><td>{{ number_format($o['price']['amount']) }} {{ $o['price']['currency'] }}</td>
<td><span class="badge b-{{ $o['status'] }}">{{ $o['status'] }}</span></td><td class="muted ltr">{{ \Carbon\Carbon::createFromTimestampMs($o['createdAt'])->format('Y-m-d H:i') }}</td>
<td>@if(in_array($o['status'], ['PAID','DISPUTED']) && $o['price']['amount'] > 0)<form method="post" action="{{ route('panel.orders.refund', $o['id']) }}" class="row" onsubmit="return confirm('بازپرداخت ثبت و دسترسی کاربر برداشته شود؟')">@csrf<input type="text" name="reason" placeholder="دلیل" style="width:130px"><button class="btn bad sm">بازپرداخت</button></form>@endif</td></tr>
@empty<tr><td colspan="6" class="muted">سفارشی نیست.</td></tr>@endforelse</table>
@include('panel.pager', ['page' => $page, 'pages' => $pages, 'query' => ['status' => $status]])</div>

<form method="post" action="{{ route('panel.entitlements.grant') }}" class="card">@csrf
<h3>دادن یک کتاب به کاربر (هدیه یا پشتیبانی)</h3>
<div class="grid g3"><div><label>ایمیل کاربر</label><input type="email" name="email" class="ltr" required></div>
<div><label>کتاب</label><select name="bookId">@foreach($books as $b)<option value="{{ $b->id }}">{{ $b->title }}</option>@endforeach</select></div>
<div style="align-self:end"><button class="btn">دادن کتاب</button></div></div></form>

<div class="card"><h3>آخرین دسترسی‌های فعال</h3><table><tr><th>کاربر</th><th>کتاب</th><th>منبع</th><th></th></tr>
@forelse($grants as $g)
<tr><td class="ltr">{{ $g['user'] }}</td><td>{{ $g['title'] }}</td><td>{{ ['PURCHASE'=>'خرید','FREE'=>'رایگان','ADMIN_GRANT'=>'هدیهٔ مدیر'][$g['source']] }}</td>
<td><form method="post" action="{{ route('panel.entitlements.revoke', [$g['userId'], $g['bookId']]) }}" onsubmit="return confirm('دسترسی برداشته شود؟')">@csrf<button class="btn ghost sm">برداشتن دسترسی</button></form></td></tr>
@empty<tr><td colspan="4" class="muted">—</td></tr>@endforelse</table></div>
@endsection
