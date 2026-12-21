@extends('panel.layout')
@section('title', 'کاربران')
@section('content')
<h2>کاربران</h2>
<form class="card row" method="get"><input type="search" name="q" value="{{ $q }}" placeholder="شمارهٔ همراه، ایمیل، نام یا نام کاربری" style="max-width:380px"><button class="btn ghost">جستجو</button></form>
<div class="card"><table><tr><th>نام</th><th>ایمیل</th><th>موبایل</th><th>طلایی</th><th>نقش</th><th>وضعیت</th><th></th></tr>
@forelse($result['items'] as $u)
<tr><td><a href="{{ route('panel.users.show', $u['id']) }}"><b>{{ ($u['displayName'] ?? null) ?: $u['username'] }}</b></a> <span class="muted ltr">{{ '@'.$u['username'] }}</span></td><td class="ltr">{{ ($u['email'] ?? '') }}</td><td class="ltr">{{ ($u['phone'] ?? '') }}</td><td>{{ ($u['gold'] ?? false) ? '👑' : '' }}</td>
<td>{{ in_array('ADMIN', $u['roles']) ? 'مدیر' : 'کاربر' }}</td><td><span class="badge b-{{ $u['enabled'] ? 'ACTIVE' : 'FAILED' }}">{{ $u['enabled'] ? 'فعال' : 'غیرفعال' }}</span></td>
<td><div class="row"><a class="btn ghost sm" href="{{ route('panel.users.show', $u['id']) }}">باز کردن</a>@if($u['id'] !== $me)
<form method="post" action="{{ route('panel.users.update', $u['id']) }}">@csrf<input type="hidden" name="enabled" value="{{ $u['enabled'] ? 0 : 1 }}">@if($u['enabled'])<input name="reason" required maxlength="500" placeholder="دلیل مسدودسازی برای کاربر">@endif<button class="btn ghost sm">{{ $u['enabled'] ? 'مسدود کردن' : 'فعال‌کردن' }}</button></form>
<form method="post" action="{{ route('panel.users.update', $u['id']) }}" onsubmit="return confirm('نقش مدیر تغییر کند؟')">@csrf<input type="hidden" name="admin" value="{{ in_array('ADMIN', $u['roles']) ? 0 : 1 }}"><button class="btn ghost sm">{{ in_array('ADMIN', $u['roles']) ? 'گرفتن نقش مدیر' : 'مدیر کردن' }}</button></form>@endif</div></td></tr>
@empty<tr><td colspan="7" class="muted">کاربری پیدا نشد.</td></tr>@endforelse</table>
@include('panel.pager', ['page' => $result['page'], 'pages' => $result['totalPages'], 'query' => ['q' => $q]])</div>
@endsection
