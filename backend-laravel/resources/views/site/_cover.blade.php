@php($sources = \App\Support\SiteCovers::sources($entry['coverUrl']))
<picture>
    @if($sources)
    <source type="image/webp" srcset="{{ collect($sources)->map(fn($url,$w)=>$url.' '.$w.'w')->implode(', ') }}"
        sizes="{{ $large ? '(max-width: 720px) 65vw, 320px' : '(max-width: 480px) 44vw, 180px' }}">
    @endif
    <img width="320" height="480" src="{{ $entry['coverUrl'] }}" alt="{{ $large ? $entry['title'] : '' }}"
        @if($large) fetchpriority="high" @elseif(!request()->routeIs('site.books') || ($loop->index ?? 10) > 3) loading="lazy" @endif>
</picture>
