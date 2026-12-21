@extends('panel.layout')
@section('title', 'کامپیوترهای استودیو')
@section('heading', 'کامپیوترهای استودیو')
@section('content')
<div class="card">
    <h3>سطح دسترسی کامپیوترها</h3>
    <div class="tablewrap"><table>
        <thead><tr><th>کامپیوتر</th><th>وضعیت توکن</th><th>آخرین اتصال</th><th>سطح نمایش</th></tr></thead>
        <tbody>
        @forelse($devices as $device)
            <tr><td>{{ $device['name'] }}</td><td>{{ ['ACTIVE' => 'فعال', 'EXPIRED' => 'منقضی', 'REVOKED' => 'باطل'][$device['state']] }}</td>
                <td class="ltr">{{ $device['lastUsedAt']?->format('Y-m-d H:i') ?? '—' }}</td>
                <td>
                @if($device['state'] === 'ACTIVE')
                    <form method="post" action="{{ route('panel.studio.computers.access', $device['id']) }}" class="row">
                        @csrf
                        <select name="studio_ui" aria-label="سطح نمایش {{ $device['name'] }}">
                            <option value="full" @selected($device['studioUi'] === 'full')>پیشرفته</option>
                            <option value="normal" @selected($device['studioUi'] === 'normal')>ساده</option>
                        </select>
                        <button class="btn sm">ذخیره</button>
                    </form>
                @else
                    {{ $device['studioUi'] === 'full' ? 'پیشرفته' : 'ساده' }}
                @endif
                </td></tr>
        @empty
            <tr><td colspan="4" class="empty">کامپیوتری ثبت نشده است.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
<div class="card">
    <h3>فعالیت کتاب‌ها به تفکیک کامپیوتر</h3>
    <p class="hint">برای هر کامپیوتر یک توکن توسعه‌دهنده با نام جدا بسازید تا فعالیت آن جدا ثبت شود.</p>
    <a href="{{ route('panel.developer') }}">ساخت و مدیریت توکن‌ها</a>
    <form method="get" action="{{ route('panel.studio.computers') }}" class="row">
        <label>کامپیوتر
            <select name="device">
                <option value="">همه</option>
                @foreach($devices as $device)
                    <option value="{{ $device['id'] }}" @selected($selectedDevice === $device['id'])>{{ $device['name'] }} · {{ $device['studioUi'] === 'full' ? 'پیشرفته' : 'ساده' }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn">نمایش</button>
    </form>
    <div class="tablewrap"><table>
        <thead><tr><th>کامپیوتر</th><th>کتاب</th><th>فعالیت</th><th>زمان</th></tr></thead>
        <tbody>
        @forelse($events as $event)
            @php($bookTitle = $event->title ?? $event->entity_id)
            @php($edition = strtr(substr((string) $event->details, 8), array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY))))
            <tr><td>{{ $event->device }}</td><td>{{ $bookTitle }}</td>
                <td>{{ match($event->action) {
                    'STUDIO_BOOK_ADDED' => 'افزودن کتاب ویرایش '.$edition,
                    'STUDIO_EDITION_UPDATED' => 'به‌روزرسانی به ویرایش '.$edition,
                    'BOOK_POSTER_UPLOADED' => (str_ends_with((string) $event->details, ' version=1') ? 'افزودن پوستر برای کتاب ' : 'به‌روزرسانی پوستر کتاب ').$bookTitle,
                    'BOOK_CREATED' => 'ساخت پیش‌نویس',
                    'BOOK_UPDATED' => 'به‌روزرسانی کتاب',
                    'BOOK_PUBLISHED' => 'انتشار',
                    'BOOK_UNPUBLISHED' => 'خروج از انتشار',
                    default => $event->action,
                } }}</td><td class="ltr">{{ $event->occurred_at }}</td></tr>
        @empty
            <tr><td colspan="4" class="empty">فعالیتی ثبت نشده است.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $events->links() }}
</div>
@endsection
