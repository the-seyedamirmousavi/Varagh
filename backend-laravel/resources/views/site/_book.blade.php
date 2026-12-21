{{-- One book in a grid or a rail: cover, title, author, who may read it and languages. --}}
<a class="book rise" href="{{ route('site.book', $b['id']) }}">
  <div class="cover" aria-hidden="true">{{ $b['title'] }}@isset($b['coverUrl'])@include('site._cover', ['entry'=>$b, 'large'=>false])@endisset</div>
  <div><b>{{ $b['title'] }}</b>@if(!empty($b['author']))<small>{{ $b['author'] }}</small>@endif</div>
  <div class="meta">
    <span class="tag {{ ($b['access'] ?? 'FREE') === 'FREE' ? 'free' : '' }}">{{ match ($b['access'] ?? 'FREE') { 'GOLD'=>'👑 طلایی', 'PAID'=>'خرید در اپ', default=>'رایگان' } }}</span>
    @if(count($b['languages'] ?? []) > 1)<span class="tag">🌐 {{ \App\Support\Fa::num(count($b['languages'])) }} زبان</span>@endif
    @if(!empty($b['hasAudiobook']))<span class="tag">🎧</span>@endif
  </div>
</a>
