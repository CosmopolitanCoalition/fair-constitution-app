<div class="site-profile">
    @if ($b['picture'])
        <img src="{{ $b['picture'] }}" alt="{{ $b['name'] }}">
    @endif
    <div>
        <h2>{{ $b['name'] }}</h2>
        @foreach ($b['lines'] as $line)
            <p>{{ $line }}</p>
        @endforeach
    </div>
</div>
