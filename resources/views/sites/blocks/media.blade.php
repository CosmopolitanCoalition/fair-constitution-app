@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
<div class="site-grid">
    @foreach ($b['items'] as $item)
        <img src="{{ $item['url'] }}" @if (($item['srcset'] ?? '') !== '') srcset="{{ $item['srcset'] }}" sizes="(max-width: 40rem) 50vw, 20rem" @endif alt="{{ $item['name'] }}" loading="lazy">
    @endforeach
</div>
