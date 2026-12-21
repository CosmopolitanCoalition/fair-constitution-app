<figure class="site-figure">
    <img src="{{ $b['url'] }}" @if (($b['srcset'] ?? '') !== '') srcset="{{ $b['srcset'] }}" sizes="(max-width: 60rem) 100vw, 60rem" @endif alt="{{ $b['alt'] }}" loading="lazy">
    @if ($b['caption'] !== '')
        <figcaption>{{ $b['caption'] }}</figcaption>
    @endif
</figure>
