@php
    $peak = max(array_column($points, 'weighted'));
    $ticks = \App\Support\ChartScale::ticks((int) ceil($peak ?? 0));
    $top = max(1, end($ticks));
    $x = fn ($i) => 62 + 790 * $i / max(1, count($points) - 1);
    $y = fn ($value) => 190 - 156 * $value / $top;
    $groups = [];
    $group = [];
    foreach ($points as $i => $point) {
        if ($point['actual'] === null) {
            if ($group) $groups[] = $group;
            $group = [];
        } else {
            $group[$i] = $point;
        }
    }
    if ($group) $groups[] = $group;
    $coords = fn ($group, $key) => implode(' ', array_map(
        fn ($i, $point) => sprintf('%.2F,%.2F', $x($i), $y($point[$key])),
        array_keys($group), array_values($group)
    ));
    $format = fn ($value) => \App\Support\Fa::num(number_format($value, 2, '٫', ''), false);
    $readerTicks = \App\Support\ChartScale::ticks(max(array_column($points, 'readers')));
    $readerTop = max(1, end($readerTicks));
    $readerY = fn ($count) => 326 - 94 * $count / $readerTop;
    $readerCoords = implode(' ', array_map(
        fn ($i, $point) => sprintf('%.2F,%.2F', $x($i), $readerY($point['readers'])),
        array_keys($points), $points
    ));
@endphp
<section id="reading-chart" class="card" dir="rtl" style="margin-bottom:18px">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <h3>میانهٔ زمان مطالعه</h3>
        <a class="btn ghost" href="{{ route('panel.dashboard', ['days' => $days, 'export' => 'reading-csv']) }}">دانلود CSV</a>
    </div>
    @if(!$groups)
        <p class="hint">در این بازه دادهٔ مطالعه ثبت نشده است.</p>
    @endif
        <p class="hint"><span style="color:#4b9bf5">●</span> میانهٔ مطالعه
            <span style="color:#be84ef;margin-inline-start:1rem">●</span> میانهٔ تعدیل‌شده با ضریب بازگشت</p>
        <p id="reading-chart-values" class="hint" style="min-height:3em">برای دیدن مقادیر روزانه، نشانگر را روی نمودار حرکت دهید.</p>
        <svg viewBox="0 0 890 355" width="100%" aria-label="میانهٔ مطالعه و تعداد نصب‌های مطالعه‌کننده بر حسب روز" style="direction:ltr">
            <style>
                .reading-day-focus .reading-guide { opacity: 0; pointer-events: none; }
                .reading-day-focus:hover .reading-guide,
                .reading-day-focus:focus .reading-guide,
                .reading-day-focus.is-selected .reading-guide { opacity: .8; }
                .reading-day-focus { cursor: pointer; }
            </style>
            <text x="62" y="18" fill="currentColor" font-size="12">دقیقه</text>
            @foreach($ticks as $tick)
                <line x1="62" x2="852" y1="{{ $y($tick) }}" y2="{{ $y($tick) }}" stroke="currentColor" opacity=".17"/>
                <text x="53" y="{{ $y($tick) + 4 }}" text-anchor="end" fill="currentColor" font-size="12">{{ \App\Support\Fa::num($tick) }}</text>
            @endforeach
            @foreach($groups as $segment)
                @if(count($segment) > 1)
                    <polygon points="{{ $coords($segment, 'actual') }} {{ $coords(array_reverse($segment, true), 'weighted') }}" fill="#a87bec" opacity=".25"/>
                    <polyline points="{{ $coords($segment, 'actual') }}" fill="none" stroke="#4b9bf5" stroke-width="2.5"/>
                    <polyline points="{{ $coords($segment, 'weighted') }}" fill="none" stroke="#be84ef" stroke-width="2" stroke-dasharray="6 4"/>
                @endif
                @foreach($segment as $i => $point)
                    <circle cx="{{ $x($i) }}" cy="{{ $y($point['actual']) }}" r="3" fill="#4b9bf5">
                        <title>{{ $point['day'] }} · میانهٔ مطالعه {{ $format($point['actual']) }} · میانهٔ تعدیل‌شده {{ $format($point['weighted']) }}</title>
                    </circle>
                    @if($point['weighted'] > $point['actual'])
                        <circle cx="{{ $x($i) }}" cy="{{ $y($point['weighted']) }}" r="3" fill="#be84ef">
                            <title>{{ $point['day'] }} · میانهٔ مطالعه {{ $format($point['actual']) }} · میانهٔ تعدیل‌شده {{ $format($point['weighted']) }}</title>
                        </circle>
                    @endif
                @endforeach
            @endforeach
            <text x="852" y="214" text-anchor="end" fill="currentColor" font-size="13">تعداد نصب‌های مطالعه‌کننده</text>
            @foreach($readerTicks as $tick)
                <line x1="62" x2="852" y1="{{ $readerY($tick) }}" y2="{{ $readerY($tick) }}" stroke="currentColor" opacity=".17"/>
                <text x="53" y="{{ $readerY($tick) + 4 }}" text-anchor="end" fill="currentColor" font-size="12">{{ \App\Support\Fa::num($tick) }}</text>
            @endforeach
            <polyline points="{{ $readerCoords }}" fill="none" stroke="#38bfa0" stroke-width="2.5"/>
            @foreach($points as $i => $point)
                @if((count($points) - 1 - $i) % max(1, (int) ceil(count($points) / 8)) === 0 || $i === 0)
                    <text x="{{ $x($i) }}" y="347" fill="currentColor" text-anchor="middle" font-size="12">{{ \App\Support\Fa::num(substr($point['day'], 5)) }}</text>
                @endif
                @php
                    $left = $i === 0 ? $x($i) - 5 : ($x($i - 1) + $x($i)) / 2;
                    $right = $i === array_key_last($points) ? $x($i) + 5 : ($x($i) + $x($i + 1)) / 2;
                    $label = \App\Support\Fa::num($point['day']).' · '.\App\Support\Fa::num($point['readers']).' نصب مطالعه‌کننده';
                    if ($point['actual'] !== null) {
                        $label .= ' · میانه '.$format($point['actual']).' دقیقه'
                            .' · میانهٔ تعدیل‌شده '.$format($point['weighted']).' دقیقه'
                            .' · میانگین '.$format($point['mean']).' دقیقه';
                    }
                    $note = $readingNotes->get($point['day']);
                    if ($note !== null) {
                        $label .= ' · '.$note;
                    }
                @endphp
                @if($note !== null)
                    @php($color = ['#d57bf1', '#e4a449', '#32baa5', '#648fff'][$i % 4])
                    <line x1="{{ $x($i) }}" x2="{{ $x($i) }}" y1="27" y2="326" stroke="{{ $color }}" stroke-width="2" opacity=".38" pointer-events="none"/>
                    <circle cx="{{ $x($i) }}" cy="27" r="3" fill="{{ $color }}" opacity=".65" pointer-events="none"/>
                @endif
                <a class="reading-day-focus {{ $selectedReadingDay === $point['day'] ? 'is-selected' : '' }}" href="{{ route('panel.dashboard', ['days' => $days, 'readingDay' => $point['day']]) }}#reading-chart" tabindex="0" aria-label="{{ $label }}" data-day="{{ $point['day'] }}" data-note="{{ $note }}">
                    <title>{{ $label }}</title>
                    <rect x="{{ $left }}" y="34" width="{{ $right - $left }}" height="292" fill="transparent" pointer-events="all"/>
                    <line class="reading-guide" x1="{{ $x($i) }}" x2="{{ $x($i) }}" y1="34" y2="326" stroke="currentColor" stroke-dasharray="4 4"/>
                    <circle class="reading-guide" cx="{{ $x($i) }}" cy="{{ $readerY($point['readers']) }}" r="4" fill="#38bfa0"/>
                </a>
            @endforeach
        </svg>
        <form id="reading-note-form" method="post" action="{{ route('panel.readingChartNote') }}" @if(!$selectedReadingDay) hidden @endif>
            @csrf
            <input type="hidden" name="day" value="{{ $selectedReadingDay }}">
            <input type="hidden" name="days" value="{{ $days }}">
            <label>یادداشت <span id="reading-note-date">{{ $selectedReadingDay }}</span>
                <input type="text" name="body" value="{{ old('body', $readingNotes->get($selectedReadingDay)) }}" maxlength="240" required>
            </label>
            <button type="submit" class="btn">ذخیرهٔ یادداشت</button>
        </form>
        @error('body') <p class="hint">{{ $message }}</p> @enderror
        <script>
            (() => {
                const chart = document.getElementById('reading-chart');
                const values = document.getElementById('reading-chart-values');
                let selected = chart.querySelector('.reading-day-focus.is-selected');
                const form = document.getElementById('reading-note-form');
                const date = document.getElementById('reading-note-date');
                let fallback = selected?.getAttribute('aria-label') ?? values.textContent;
                values.textContent = fallback;
                for (const day of chart.querySelectorAll('.reading-day-focus')) {
                    const show = () => { values.textContent = day.getAttribute('aria-label'); };
                    const reset = () => { values.textContent = fallback; };
                    day.addEventListener('pointerenter', show);
                    day.addEventListener('pointerleave', reset);
                    day.addEventListener('focus', show);
                    day.addEventListener('blur', reset);
                    day.addEventListener('click', event => {
                        event.preventDefault();
                        if (selected !== day) {
                            selected?.classList.remove('is-selected');
                            selected = day;
                            selected.classList.add('is-selected');
                            form.elements.namedItem('day').value = day.dataset.day;
                            form.elements.namedItem('body').value = day.dataset.note;
                            date.textContent = day.dataset.day;
                        }
                        fallback = day.getAttribute('aria-label');
                        show();
                        form.hidden = false;
                    });
                }
            })();
        </script>
    @if($readingNotes->isNotEmpty())
        <ul class="hint">
            @foreach($points as $i => $point)
                @if($readingNotes->has($point['day']))
                    <li style="overflow-wrap:anywhere">
                        <span style="color:{{ ['#d57bf1', '#e4a449', '#32baa5', '#648fff'][$i % 4] }}">●</span>
                        <a href="{{ route('panel.dashboard', ['days' => $days, 'readingDay' => $point['day']]) }}#reading-chart">{{ \App\Support\Fa::num($point['day']) }}</a>
                        {{ $readingNotes->get($point['day']) }}
                    </li>
                @endif
            @endforeach
        </ul>
    @endif
</section>
