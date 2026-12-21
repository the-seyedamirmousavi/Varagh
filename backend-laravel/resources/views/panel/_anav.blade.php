<div class="tabs">
@foreach(['overview' => ['panel.analytics', 'نمای کلی'], 'screens' => ['panel.analytics.screens', 'صفحه‌ها و مسیر حرکت'], 'reading' => ['panel.analytics.reading', 'مطالعهٔ روزانه'], 'churn' => ['panel.analytics.churn', 'چرا رفتند؟'], 'installs' => ['panel.analytics.installs', 'تک‌تک گوشی‌ها'], 'events' => ['panel.analytics.events', 'همهٔ رویدادها']] as $key => [$route, $label])
<a href="{{ route($route) }}" class="{{ ($tab ?? '') === $key ? 'on' : '' }}">{{ $label }}</a>
@endforeach
</div>
