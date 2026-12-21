@extends('panel.layout')
@section('title','صف خودکار استودیو')
@section('heading','صف خودکار استودیو')
@section('content')
<section class="card" dir="rtl">
<h2>کارهای واگذارشده</h2>
<p>درخواست ترجمهٔ خواننده‌ها همیشه در اولویت است. در صورت وجود هر دو نوع کار، سهم هدف آماده‌سازی متن ۷۰٪ و ساخت جلد و پوستر ۳۰٪ است.</p>
<table><thead><tr><th>کتاب</th><th>کار</th><th>مرحله</th><th>استودیو</th><th>پایان رزرو</th></tr></thead>
<tbody>
@forelse($jobs as $job)
<tr><td>{{ $job->title }}</td><td>{{ ['reader'=>'ترجمهٔ کاربر','text'=>'آماده‌سازی متن','art'=>'جلد و پوستر'][$job->auto_kind] ?? 'رزرو قبلی' }} {{ $job->preparation_language }}</td>
<td>{{ \App\Http\Controllers\Panel\StudioCommandController::STAGES[$job->preparation_stage] ?? 'واگذارشده' }}</td>
<td dir="ltr">{{ substr($job->studio_instance ?? '',0,8) }}</td><td dir="ltr">{{ $job->lease_until }}</td></tr>
@empty
<tr><td colspan="5">اکنون کاری در حال اجرا نیست.</td></tr>
@endforelse
</tbody></table>
{{ $jobs->links() }}
</section>
@endsection
