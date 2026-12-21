@extends('panel.layout')
@section('title', 'داشبورد')
@section('heading', 'داشبورد')
@section('subheading', 'نمای کلی فروشگاه، کاربران و استفاده از اپ در '.\App\Support\Fa::num($days).' روز اخیر، در برابر '.\App\Support\Fa::num($days).' روز پیش از آن')
@section('actions')
<form method="get" action="{{ route('panel.dashboard') }}" class="tabs" style="margin:0">
@foreach([7 => '۷ روز', 14 => '۱۴ روز', 30 => '۳۰ روز', 90 => '۹۰ روز'] as $d => $l)<a href="{{ route('panel.dashboard', ['days' => $d]) }}" class="{{ $days === $d ? 'on' : '' }}">{{ $l }}</a>@endforeach
</form>
<a class="btn accent" href="{{ route('panel.books.create') }}">{!! \App\Support\Icons::svg('plus') !!} کتاب جدید</a>
<a class="btn ghost" href="{{ route('panel.import') }}">افزودن خودکار</a>
@endsection
@section('content')
@php($i = fn ($n) => \App\Support\Icons::svg($n))
@php($demo = app(\App\Services\Admin\DemoContentService::class))
@if($demo->available())
@php($demoCount = count($demo->installedIds()))
<div class="card" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">
  <div style="flex:1;min-width:240px"><h3 style="margin:0 0 4px">📚 کتاب‌های نمونه</h3>
  <p class="muted" style="margin:0">سه کتاب نمونه با چند زبان (فارسی، انگلیسی، عربی)، جلد طراحی‌شده و نسخهٔ صوتی، برای دیدن ظاهر اپ و سایت؛
  «رباعیات خیام»، «باغ کوچکِ ماه» و «هنر آهسته خواندن». هر وقت خواستید با یک کلیک حذف می‌شوند.</p></div>
  @if($demoCount)
  @if($demo->outdated())<form method="post" action="{{ route('panel.demo.install') }}" onsubmit="this.querySelector('button').disabled=true">@csrf<button class="btn">🖼 افزودن پوسترهای بنر</button></form>@endif
  <form method="post" action="{{ route('panel.demo.remove') }}" onsubmit="return confirm('همهٔ کتاب‌های نمونه حذف شوند؟')">@csrf<button class="btn ghost">🗑 حذف {{ $demoCount }} کتاب نمونه</button></form>
  @else
  <form method="post" action="{{ route('panel.demo.install') }}" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='در حال افزودن… (چند ثانیه)'">@csrf<button class="btn">＋ افزودن کتاب‌های نمونه</button></form>
  @endif
</div>
@endif
<div class="grid g6" style="margin-bottom:18px">
<div class="kpi"><div class="ico">{!! $i('book') !!}</div><span>کتاب منتشرشده</span><b>{{ number_format($counts['published']) }}</b><em>از {{ number_format($counts['books']) }} کتاب · {{ $counts['drafts'] }} پیش‌نویس</em></div>
<div class="kpi"><div class="ico">{!! $i('phone') !!}</div><span>نصب اپ</span><b>{{ number_format($summary['installsTotal']) }}</b><em class="{{ $summary['installsNew'] ? 'up' : '' }}">{{ $summary['installsNew'] ? '+'.$summary['installsNew'].' در '.\App\Support\Fa::num($days).' روز' : 'نصب تازه‌ای نبوده' }}</em></div>
<div class="kpi"><div class="ico">{!! $i('eye') !!}</div><span>فعال در ۷ روز</span><b>{{ number_format($summary['active7d']) }}</b><em>امروز: {{ $summary['active1d'] }} · ۳۰ روز: {{ $summary['active30d'] }}</em></div>
<div class="kpi"><div class="ico">{!! $i('users') !!}</div><span>حساب کاربری</span><b>{{ number_format($counts['readers']) }}</b><em class="{{ $counts['newReaders7d'] ? 'up' : '' }}">{{ $counts['newReaders7d'] ? '+'.$counts['newReaders7d'].' در ۷ روز' : 'ثبت‌نام تازه‌ای نبوده' }}</em></div>
<div class="kpi"><div class="ico">{!! $i('crown') !!}</div><span>عضو طلایی فعال</span><b>{{ number_format($counts['gold']) }}</b><em><a href="{{ route('panel.premium') }}">طلایی کردن کسی</a></em></div>
<div class="kpi"><div class="ico">{!! $i('eye') !!}</div><span>صدای منتشرشده</span><b>{{ number_format($counts['voices']) }}</b><em class="{{ $counts['voices7d'] ? 'up' : '' }}">{{ $counts['voices7d'] ? '+'.$counts['voices7d'].' در ۷ روز' : 'این هفته صدای تازه‌ای نبوده' }}</em></div>
</div>

@include('panel._reading_median', ['points' => $readingReturn])

@php($k = $trend['kpis'])
@php($tiles = [
  ['newInstalls', 'نصب تازه', false, ''], ['activeInstalls', 'گوشی فعال', false, ''], ['readers', 'خواننده (۱ دقیقه به بالا)', false, ''],
  ['readingMinutes', 'دقیقهٔ مطالعه', false, ''], ['minutesPerReader', 'دقیقه برای هر خواننده', false, ''], ['downloads', 'دانلود کتاب', false, ''],
  ['booksOpened', 'باز کردن کتاب', false, ''], ['newAccounts', 'حساب تازه', false, ''], ['errors', 'خطا و کرش در اپ', true, ''], ['rating', 'میانگین امتیاز', false, ' ★'],
])
<div class="card" style="margin-bottom:18px"><h3>روند {{ \App\Support\Fa::num($days) }} روز اخیر <small>درصد تغییر نسبت به {{ \App\Support\Fa::num($days) }} روز قبل</small></h3>
<div class="deltas">
@foreach($tiles as [$key, $label, $lowerIsBetter, $unit])
@php($m = $k[$key])
@php($good = $m['change'] === null || $m['change'] === 0 ? null : (($m['change'] > 0) !== $lowerIsBetter))
<div class="delta"><span>{{ $label }}</span><b>{{ $m['value'] === null ? '—' : (is_float($m['value']) ? number_format($m['value'], 1) : number_format($m['value'])) }}{{ $m['value'] !== null ? $unit : '' }}</b>
<em class="{{ $good === null ? '' : ($good ? 'up' : 'down') }}">@if($m['change'] !== null){{ $m['change'] > 0 ? '▲ +' : ($m['change'] < 0 ? '▼ ' : '■ ') }}{{ $m['change'] }}٪@else — @endif
<small>قبل: {{ $m['previous'] === null ? '—' : (is_float($m['previous']) ? number_format($m['previous'], 1) : number_format($m['previous'])) }}</small></em></div>
@endforeach
@php($st = $trend['stickiness'])
<div class="delta" title="میانگین گوشی‌های فعال هر روز تقسیم بر گوشی‌های فعال ۳۰ روز اخیر: چند درصد مخاطبان هر روز سر می‌زنند"><span>چسبندگی (روزانه ÷ ماهانه)</span><b>{{ $st['dauMau'] === null ? '—' : $st['dauMau'].'٪' }}</b><em>روزانه {{ $st['dau'] }} · هفتگی {{ $st['wau'] }} · ماهانه {{ $st['mau'] }}</em></div>
</div></div>

@if($roadmap && count($roadmap['phases']))
@php($rmPct = \App\Support\Fa::num((int) round($roadmap['whole'] * 100)).'٪')
<a class="card" href="{{ route('panel.roadmap') }}" style="display:block;text-decoration:none;margin-bottom:18px" aria-label="نقشهٔ اهداف: {{ $rmPct }} از مسیر">
<h3>🧭 نقشهٔ اهداف <small>دیدن نقشه ←</small></h3>
<div style="display:flex;flex-wrap:wrap;gap:6px 22px;align-items:baseline;margin-bottom:8px">
<b style="font-size:22px">{{ $rmPct }} از مسیر</b>
@if($roadmap['current'])<span>فاز فعلی: <b>{{ $roadmap['current']['title'] }}</b> · {{ \App\Support\Fa::num($roadmap['daysInPhase']) }} روز در این فاز</span>
@else<span>همهٔ مرحله‌ها تکمیل شده‌اند 🎉</span>@endif
</div>
<div style="height:10px;border-radius:99px;background:var(--soft);border:1px solid var(--line);overflow:hidden"><i style="display:block;height:100%;width:{{ round($roadmap['whole'] * 100, 1) }}%;border-radius:99px;background:linear-gradient(90deg,var(--ok),#2563eb)"></i></div>
</a>
@endif

@php($rt = $retention)
<div class="grid g21" style="margin-bottom:18px">
<div class="card">
<h3>نصب و حذف اپ <small>{{ \App\Support\Fa::num($days) }} روز اخیر</small></h3>
<div class="mini">
<div><span>نصب‌شده تا امروز</span><b>{{ number_format($rt['installsTotal']) }}</b></div>
<div title="نصب‌ها منهای حذف‌های تخمینی و گوشی‌هایی که ۳۰ روز است دیده نشده‌اند"><span>احتمالاً هنوز روی گوشی</span><b>{{ number_format($rt['stillInstalled']) }}</b></div>
<div><span>حذف‌شده (تخمینی)</span><b style="color:var(--c2)">{{ number_format($rt['removed']) }}</b></div>
<div title="فقط یک بار باز کرده‌اند و ۷ روز است برنگشته‌اند"><span>یک بار باز کردند و نماندند</span><b>{{ number_format($rt['neverReturned']) }}</b></div>
</div>
@include('panel._flow', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'up' => $d['installs'], 'down' => $d['removals'], 'final' => $d['final']], $rt['daily'])])
<p class="hint" style="margin-top:10px">اندروید حذف برنامه را به کسی خبر نمی‌دهد؛ از نسخهٔ ۱.۳ اپ هر روز یک بار در پس‌زمینه به سرور سر می‌زند و گوشی‌ای که {{ \App\Support\Fa::num($rt['silentDays']) }} روز بی‌صدا بماند «حذف‌شده» حساب می‌شود (روز آخرین نشانه‌اش).
فعلاً {{ number_format($rt['tracked']) }} گوشی از {{ number_format($rt['installsTotal']) }} نسخهٔ تازه را دارند؛ {{ number_format($rt['lost']) }} گوشیِ نسخهٔ قدیمی ۳۰ روز است دیده نشده‌اند.
عدد «دانلود» در مارکت‌ها کسانی را هم می‌شمارد که فایل را گرفته‌اند ولی اپ را هیچ‌وقت باز نکرده‌اند؛ اینجا فقط گوشی‌هایی شمرده می‌شوند که اپ را دست‌کم یک بار باز کرده‌اند.</p>
</div>
<div class="card">
<h3>نیاز به توجه</h3>
@foreach($attention as $a)
<a class="attn {{ $a['n'] > 0 ? 'hot' : '' }}" href="{{ $a['url'] }}"><span class="dot">{{ $a['n'] }}</span><span>{{ $a['label'] }}</span></a>
@endforeach
<h3 style="margin-top:20px">کار سریع</h3>
<div class="actions">
<a href="{{ route('panel.books.create') }}">{!! $i('plus') !!}<b>کتاب جدید</b><span class="muted">فرم کامل</span></a>
<a href="{{ route('panel.import') }}">{!! $i('import') !!}<b>افزودن خودکار</b><span class="muted">چند PDF یک‌جا</span></a>
<a href="{{ route('panel.push') }}">{!! $i('bell') !!}<b>ارسال اعلان</b><span class="muted">به یک گوشی یا گروه</span></a>
<a href="{{ route('panel.analytics.screens') }}">{!! $i('chart') !!}<b>رفتار کاربران</b><span class="muted">صفحه‌ها و مسیرها</span></a>
</div>
</div>
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>کاربران فعال در هر روز</h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['activeInstalls']], $summary['daily']), 'title' => 'کاربر فعال'])</div>
<div class="card"><h3>دقیقه‌های مطالعه در هر روز <small><a href="{{ route('panel.analytics.reading') }}">جزئیات ←</a></small></h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['minutes']], $reading['perDay']), 'title' => 'دقیقه'])</div>
<div class="card"><h3>باز کردن اپ در هر روز</h3>
@include('panel._bars', ['points' => array_map(fn ($d) => ['label' => $d['day'], 'value' => $d['opens']], $summary['daily']), 'title' => 'بار'])
<p class="hint">از اول، هر نصب به‌طور میانگین {{ $summary['opensPerInstall'] }} بار اپ را باز کرده است.</p></div>
  <div class="card"><h3>تعامل کاربران</h3>
    @include('panel._bars', ['points' => $interactions['points'], 'title' => 'تعامل', 'head' => false])
  </div>
</div>

<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>از باز کردن اپ تا خواندن <small>گوشی‌ها در {{ \App\Support\Fa::num($days) }} روز اخیر</small></h3>
@foreach($trend['funnel'] as $f)
<div class="funnel"><div class="t">{{ $f['label'] }}</div>
<div class="track"><div class="fill" style="width:{{ max(1, $f['ofAll']) }}%"></div></div>
<div class="n"><b>{{ number_format($f['n']) }}</b> <span>{{ $f['ofAll'] }}٪</span>@if(! $loop->first)<small title="از مرحلهٔ قبل">{{ $f['ofPrevious'] }}٪ از قبلی</small>@endif</div></div>
@endforeach
<p class="hint">بزرگ‌ترین افت بین دو مرحله، جایی است که بیشترین کاربر از دست می‌رود.</p>
</div>
<div class="card"><h3>ماندگاری بر اساس هفتهٔ نصب <small>چند درصد هنوز از اپ استفاده می‌کردند</small></h3>
<div class="tablewrap"><table class="cohort"><thead><tr><th>هفته</th><th class="num">نصب</th><th class="num" title="دست‌کم دو بار اپ را باز کردند">برگشت</th><th class="num" title="یک روز بعد از نصب هنوز استفاده می‌کردند">روز ۱</th><th class="num">روز ۷</th><th class="num">روز ۳۰</th></tr></thead><tbody>
@foreach(array_reverse($trend['cohorts']) as $c)
<tr><td class="ltr">{{ substr($c['week'], 5) }}</td><td class="num">{{ $c['installs'] }}</td>
@foreach(['returned', 'd1', 'd7', 'd30'] as $col)
<td class="num heat" @if($c[$col] !== null) style="--p:{{ $c[$col] }}%" @endif>{{ $c[$col] === null ? '—' : $c[$col].'٪' }}</td>
@endforeach</tr>
@endforeach
</tbody></table></div>
<p class="hint">«روز ۷»: چند درصد از نصب‌های آن هفته، ۷ روز بعد هنوز از اپ استفاده می‌کردند. «—»: آن هفته هنوز به این روز نرسیده. رنگ پررنگ‌تر یعنی ماندگاری بیشتر.</p>
</div>
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>دانلود کتاب و خطاهای اپ <small>هر روز</small></h3>
@include('panel._flow', ['upLabel' => 'دانلود', 'downLabel' => 'خطا یا کرش در اپ', 'points' => array_map(fn ($d) => ['label' => $d['day'], 'up' => $d['downloads'], 'down' => $d['errors'], 'final' => true], $trend['daily'])])</div>
<div class="card"><h3>ساعت‌های شلوغ <small>باز کردن اپ به وقت تهران</small></h3>
@include('panel._bars', ['head' => false, 'points' => $trend['hours'], 'title' => 'بار باز کردن'])</div>
<div class="card"><h3>پردانلودترین کتاب‌ها <small>{{ \App\Support\Fa::num($days) }} روز</small></h3>
@include('panel._hbars', ['rows' => array_map(fn ($b) => ['t' => $b['title'], 'n' => $b['downloads'], 'sub' => $b['installs'].' گوشی'], $trend['topDownloads'])])</div>
</div>

<div class="grid g2" style="margin-bottom:18px">
<div class="card"><h3>چرا رفتند؟ <small><a href="{{ route('panel.analytics.churn') }}">تحلیل کامل ←</a></small></h3>
@if($churn && $churn['total'] > 0)
<p style="margin-top:0"><b>{{ number_format($churn['total']) }}</b> گوشی در {{ \App\Support\Fa::num($churn['days']) }} روز اخیر رفته‌اند؛ <b style="color:var(--bad)">{{ $churn['fixableShare'] }}٪</b> پیش از رفتن به خطا یا کرش خورده بودند.</p>
@include('panel._hbars', ['alt' => true, 'rows' => array_slice(array_map(fn ($c, $n) => ['t' => \App\Services\Analytics\ChurnAnalysis::CAUSES[$c] ?? $c, 'n' => $n], array_keys($churn['byCause']), $churn['byCause']), 0, 5)])
@if(count($churn['errors']))<p class="hint">پرتکرارترین خطا پیش از رفتن: {{ \App\Services\Analytics\ChurnAnalysis::describe($churn['errors'][0]['sig']) }}</p>@endif
@else<p class="empty">هنوز گوشی‌ای نرفته یا داده‌ای ثبت نشده است.</p>@endif
</div>
<div class="card"><h3>نظر خواننده‌ها <small><a href="{{ route('panel.feedback') }}">همهٔ نظرها ←</a></small></h3>
<p style="margin-top:0">میانگین امتیاز: <b>{{ $feedbackStats['average'] !== null ? number_format($feedbackStats['average'], 1).' ★' : '—' }}</b> از {{ number_format($feedbackStats['rated']) }} امتیاز · {{ number_format($feedbackStats['unread']) }} نظر خوانده‌نشده</p>
@forelse($feedbackNewest as $f)
<div class="attn"><span class="dot" style="background:var(--soft);color:var(--ink)">{{ $f['rating'] ?? '—' }}</span><span>{{ \Illuminate\Support\Str::limit((string) ($f['message'] ?? \App\Services\Feedback\FeedbackService::CATEGORIES[$f['category']] ?? ''), 110) }}</span></div>
@empty<p class="empty">هنوز نظری نرسیده است.</p>@endforelse
</div>
</div>

<div class="card" style="margin-bottom:18px"><h3>پرمطالعه‌ترین‌های این هفته <small>همین فهرست در اپ برای همه دیده می‌شود</small></h3>
@forelse($leaders as $r)
<div class="rank"><span class="pos">{{ \App\Support\Fa::num($r['rank']) }}</span>@if(! empty($r['avatarUrl']))<img src="{{ $r['avatarUrl'] }}" alt="" loading="lazy">@else<span class="ph">{{ mb_substr($r['displayName'] ?? $r['username'], 0, 1) }}</span>@endif
<a class="who" href="{{ route('panel.users.show', $r['userId']) }}">{{ $r['displayName'] ?? $r['username'] }} <span class="muted ltr">{{ '@'.$r['username'] }}</span></a><span class="min">{{ \App\Support\Fa::num($r['minutes']) }} دقیقه</span></div>
@empty<p class="empty">این هفته هنوز کسی با حساب کاربری مطالعه‌ای ثبت نکرده است.</p>@endforelse
</div>

<div class="grid g3" style="margin-bottom:18px">
<div class="card"><h3>صفحه‌های پربازدید <small>۷ روز</small></h3>
@include('panel._hbars', ['rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::screen($r['screen']), 'n' => $r['visits'], 'sub' => $r['installs'].' گوشی'], $topScreens)])
<a class="btn ghost sm" style="margin-top:10px" href="{{ route('panel.analytics.screens') }}">جزئیات صفحه‌ها</a></div>
<div class="card"><h3>تب‌های پایین چند بار زده شد <small>۷ روز</small></h3>
@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => \App\Support\EventLabels::screen($r['tab']), 'n' => $r['taps'], 'sub' => $r['installs'].' گوشی'], $tabs)])</div>
<div class="card"><h3>جستجوها و کتاب‌های پرطرفدار</h3>
@include('panel._hbars', ['rows' => array_map(fn ($r) => ['t' => '🔎 '.$r['detail'], 'n' => $r['count']], $topSearches)])
@include('panel._hbars', ['alt' => true, 'rows' => array_map(fn ($r) => ['t' => $r['detail'], 'n' => $r['count'], 'sub' => \App\Support\EventLabels::event($r['name'])], $topBooks)])</div>
</div>

<div class="grid g2">
<div class="card"><h3>تازه‌ترین اعضای طلایی <a class="btn ghost sm" href="{{ route('panel.premium') }}">همه</a></h3>
@php($sources = ['ADMIN' => 'از پنل', 'PURCHASE' => 'خرید', 'GIFT' => 'هدیهٔ نصب', 'REFERRAL' => 'دعوت دوستان'])
<div class="tablewrap"><table><thead><tr><th>چه کسی</th><th>از راه</th><th>تا</th></tr></thead><tbody>
@forelse($members as $m)
<tr><td>@if($m['userId'])<a href="{{ route('panel.users.show', $m['userId']) }}">{{ $m['name'] ?? 'کاربر' }}</a>@else📱 {{ $m['device'] ?? 'گوشی' }}@endif</td><td>{{ $sources[$m['source']] ?? $m['source'] }}</td>
<td class="muted ltr">{{ $m['endsAt'] ? \App\Support\EventLabels::when(\App\Support\Util::ms($m['endsAt']), 'Y-m-d') : 'همیشگی' }}</td></tr>
@empty<tr><td colspan="3" class="empty">الان کسی اشتراک جاری ندارد.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><h3>آخرین گوشی‌های فعال <a class="btn ghost sm" href="{{ route('panel.analytics.installs') }}">همه</a></h3>
<div class="tablewrap"><table><thead><tr><th>گوشی</th><th class="num">باز کردن</th><th class="num">فروشگاه</th><th class="num">نمایه</th><th>آخرین فعالیت</th></tr></thead><tbody>
@forelse($recentInstalls as $r)
<tr><td><a href="{{ route('panel.analytics.install', $r['installId']) }}">{{ $r['deviceModel'] ?? 'نامشخص' }}</a> <span class="muted ltr">{{ substr($r['installId'], 0, 6) }}</span></td><td class="num">{{ $r['openCount'] }}</td><td class="num">{{ $r['visits']['store'] ?? 0 }}</td><td class="num">{{ $r['visits']['profile'] ?? 0 }}</td><td class="muted ltr">{{ \App\Support\EventLabels::when($r['lastSeenAt']) }}</td></tr>
@empty<tr><td colspan="5" class="empty">هنوز گوشی‌ای گزارش نداده است.</td></tr>@endforelse
</tbody></table></div></div>
</div>

<div class="card" style="margin-top:18px"><h3>آخرین رویدادها</h3>
<ul class="timeline">
@forelse($audit as $a)
<li><time>{{ \App\Support\EventLabels::when($a['at'], 'm-d H:i') }}</time><div>{{ $a['text'] }}</div></li>
@empty<li class="empty" style="display:block">—</li>@endforelse
</ul></div>
@endsection
