@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
<div class="site-grid">
    @foreach ($b['items'] as $item)
        <img src="{{ $item['url'] }}" alt="{{ $item['name'] }}" loading="lazy">
    @endforeach
</div>
