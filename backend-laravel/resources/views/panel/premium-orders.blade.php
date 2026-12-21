@extends('panel.layout')
@section('title', 'خرید اشتراک')
@section('content')
<h2>خرید اشتراک طلایی</h2>
<form class="card row" method="get">
    <label for="purchase-status">وضعیت پرداخت</label>
    <select id="purchase-status" name="status" style="max-width:200px">
        <option value="">همهٔ وضعیت‌ها</option>
        @foreach($statuses as $value)
            <option value="{{ $value }}" @selected($status === $value)>{{ \App\Support\AdminActions::status($value) }}</option>
        @endforeach
    </select>
    <button class="btn ghost">اعمال فیلتر</button>
</form>
<div class="card">
    <div class="tablewrap">
        <table>
            <thead><tr><th>کاربر</th><th>طرح</th><th>مبلغ</th><th>وضعیت پرداخت</th><th>زمان سفارش</th><th>زمان پرداخت</th><th>وضعیت اشتراک</th></tr></thead>
            <tbody>
            @forelse($orders as $order)
                @php
                    $buyer = $buyers->get($order->user_id);
                    $subscription = $subscriptions->get($order->id);
                @endphp
                <tr>
                    <td>
                        @if($buyer)
                            <a href="{{ route('panel.users.show', $buyer->id) }}">{{ $buyer->display_name ?: $buyer->username }}</a>
                            @if($contact = $buyer->phone ?: $buyer->email)<div class="muted ltr">{{ $contact }}</div>@endif
                        @elseif($order->install_id)
                            خرید بدون حساب <div class="muted ltr">{{ $order->install_id }}</div>
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $order->plan_name }}</td>
                    <td>{{ $order->currency === 'IRR' ? \App\Support\Fa::num(intdiv($order->amount, 10)).' تومان' : number_format($order->amount / 100, 2).' '.$order->currency }}</td>
                    <td><span class="badge b-{{ $order->status }}">{{ \App\Support\AdminActions::status($order->status) }}</span></td>
                    <td class="ltr">{{ $order->created_at?->timezone('Asia/Tehran')->format('Y-m-d H:i') ?? '—' }}</td>
                    <td class="ltr">{{ $order->paid_at?->timezone('Asia/Tehran')->format('Y-m-d H:i') ?? '—' }}</td>
                    <td>
                        @if(!$subscription) —
                        @elseif($subscription->revoked_at) لغو شده
                        @elseif($subscription->starts_at->isFuture()) در انتظار شروع
                        @elseif($subscription->isActive())
                            فعال
                            @if($subscription->ends_at)<div>تا <bdi>{{ $subscription->ends_at->timezone('Asia/Tehran')->format('Y-m-d H:i') }}</bdi></div>@endif
                        @else منقضی شده
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">سفارشی برای نمایش نیست.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($orders->hasPages())
        <div class="pager">
            @if($orders->previousPageUrl())<a class="btn ghost sm" href="{{ $orders->previousPageUrl() }}">قبلی</a>@endif
            <span class="muted">صفحه {{ \App\Support\Fa::num($orders->currentPage()) }} از {{ \App\Support\Fa::num($orders->lastPage()) }}</span>
            @if($orders->nextPageUrl())<a class="btn ghost sm" href="{{ $orders->nextPageUrl() }}">بعدی</a>@endif
        </div>
    @endif
</div>
@endsection
