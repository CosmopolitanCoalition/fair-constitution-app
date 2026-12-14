<div class="site-grid">
    @foreach ($b['items'] as $item)
        <img src="{{ $item['url'] }}" alt="{{ $item['alt'] }}" loading="lazy">
    @endforeach
</div>
