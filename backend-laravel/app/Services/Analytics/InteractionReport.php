<?php

namespace App\Services\Analytics;

use App\Support\Sql;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InteractionReport
{
    public static function forDays(int $days): array
    {
        $today = CarbonImmutable::today('UTC');
        $from = $today->subDays($days - 1);
        $until = $today->addDay();
        $sources = [
            'bookReviews' => ['book_reviews', 'created_at', 'نظر کتاب'],
            'voiceComments' => ['voice_comments', 'created_at', 'نظر و پاسخ صوت'],
            'voiceLikes' => ['voice_likes', 'created_at', 'پسند صوت'],
            'follows' => ['follows', 'created_at', 'دنبال‌کردن'],
        ];
        $hasCoreading = Schema::hasTable('coreading_groups') && Schema::hasTable('coreading_members');
        if ($hasCoreading) {
            $sources['groups'] = ['coreading_groups', 'starts_at', 'گروه هم‌خوانی'];
        }

        $rows = [];
        $totals = [];
        foreach ($sources as $key => [$table, $column, $label]) {
            $day = Sql::day($column);
            $rows[$key] = DB::table($table)->where($column, '>=', $from)->where($column, '<', $until)
                ->selectRaw("$day as day, count(*) as total")->groupByRaw($day)->pluck('total', 'day');
            $totals[$key] = ['label' => $label, 'value' => (int) $rows[$key]->sum()];
        }

        $points = [];
        for ($date = $from; $date < $until; $date = $date->addDay()) {
            $label = $date->toDateString();
            $counts = array_map(fn ($row) => (int) ($row[$label] ?? 0), $rows);
            $points[] = ['label' => $label, 'value' => array_sum($counts), 'counts' => $counts];
        }

        $membership = null;
        if ($hasCoreading) {
            $inPeriod = DB::table('coreading_members as m')->join('coreading_groups as g', 'm.group_id', '=', 'g.id')
                ->where('g.starts_at', '>=', $from)->where('g.starts_at', '<', $until)
                ->whereColumn('m.user_id', '!=', 'g.owner_id');
            $membership = [
                'accepted' => (clone $inPeriod)->where('m.accepted', true)->count(),
                'pending' => (clone $inPeriod)->where('m.accepted', false)->count(),
            ];
        }

        return ['points' => $points, 'totals' => $totals, 'membership' => $membership];
    }
    public static function dashboard(array $data): string
    {
        $data['report'] = self::forDays($data['days']);
        return \Illuminate\Support\Facades\Blade::render(<<<'BLADE'
@extends('panel.dashboard')
@section('content')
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

@parent
@endsection
BLADE, $data, deleteCachedView: true);
    }
}
