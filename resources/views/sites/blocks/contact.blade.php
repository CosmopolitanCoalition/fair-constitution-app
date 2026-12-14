<p class="site-contact">
    @if ($b['label'] !== '')
        <span>{{ $b['label'] }}:</span>
    @endif
    @if ($b['href'])
        <a href="{{ $b['href'] }}" rel="noopener noreferrer" @if ($b['external']) target="_blank" @endif>{{ $b['value'] }}</a>
    @else
        {{ $b['value'] }}
    @endif
</p>
