<section class="card" style="margin-bottom:18px">
<h3>تعامل کاربران <small>{{ \App\Support\Fa::num($days) }} روز اخیر</small></h3>
<div class="deltas" style="margin-bottom:16px">
    <div class="delta"><span>کل تعامل‌های ثبت‌شده</span><b>{{ number_format(array_sum(array_column($report['totals'], 'value'))) }}</b></div>
    @foreach($report['totals'] as $metric)
        <div class="delta"><span>{{ $metric['label'] }}</span><b>{{ number_format($metric['value']) }}</b></div>
    @endforeach
</div>
@include('panel._bars', ['points' => $report['points'], 'title' => 'تعامل'])
@if($report['membership'] !== null)
<p class="hint">در گروه‌های ساخته‌شده در این بازه، {{ number_format($report['membership']['accepted']) }} دعوت پذیرفته شده و {{ number_format($report['membership']['pending']) }} دعوت در انتظار پاسخ است.</p>
@endif
<details>
    <summary>جزئیات روزانه بر اساس نوع تعامل</summary>
    <div style="overflow-x:auto;margin-top:12px">
        <table>
            <thead><tr><th scope="col">روز (UTC)</th>@foreach($report['totals'] as $metric)<th scope="col">{{ $metric['label'] }}</th>@endforeach<th scope="col">مجموع</th></tr></thead>
            <tbody>
            @foreach(array_reverse($report['points']) as $point)
                <tr><th scope="row"><time datetime="{{ $point['label'] }}">{{ $point['label'] }}</time></th>
                    @foreach($point['counts'] as $count)<td>{{ number_format($count) }}</td>@endforeach
                    <td>{{ number_format($point['value']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</details>
<p class="hint">نمودار بر اساس زمان ایجاد رکوردهای موجود است. پسند، دنبال‌کردن یا نظر حذف‌شده در شمارش نمی‌آید.</p>
</section>
