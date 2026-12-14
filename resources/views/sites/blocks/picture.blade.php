<figure class="site-figure">
    <img src="{{ $b['url'] }}" alt="{{ $b['alt'] }}" loading="lazy">
    @if ($b['caption'] !== '')
        <figcaption>{{ $b['caption'] }}</figcaption>
    @endif
</figure>
