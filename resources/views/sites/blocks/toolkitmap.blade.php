{{-- W-1050: the toolkit map. Counts by place only: no name, no address, no point of a person. Every value is printed with {{ }}. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if ($b['intro'] !== '')
    <p>{{ $b['intro'] }}</p>
@endif
@if ($b['places'] === [])
    <p class="site-form-note">No place has {{ $b['min'] }} requests or more yet.</p>
@else
    @if ($b['total'] > 0)
        <p><strong>{{ number_format($b['total']) }}</strong> toolkits were asked for.</p>
    @endif
    @if ($b['dots'] !== [])
        <svg class="site-toolkit-map" viewBox="0 0 720 360" role="img" aria-label="A world sheet with one dot for each place. The table below gives the same counts.">
            <rect x="0" y="0" width="720" height="360" fill="none" stroke="currentColor" stroke-opacity=".4"></rect>
            <line x1="0" y1="180" x2="720" y2="180" stroke="currentColor" stroke-opacity=".2"></line>
            <line x1="360" y1="0" x2="360" y2="360" stroke="currentColor" stroke-opacity=".2"></line>
            @foreach ($b['dots'] as $p)
                <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="{{ round(4 + 12 * sqrt($p['count'] / max(1, $b['max'])), 1) }}" fill="currentColor" fill-opacity=".45"><title>{{ $p['name'] }}: {{ $p['count'] }}</title></circle>
            @endforeach
        </svg>
    @endif
    <table class="site-toolkit-counts">
        <caption>Toolkit requests by place</caption>
        <thead><tr><th scope="col">Place</th><th scope="col">Requests</th><th scope="col"><span class="site-toolkit-hide">Share</span></th></tr></thead>
        <tbody>
            @foreach ($b['places'] as $p)
                <tr><th scope="row">{{ $p['name'] }}</th><td>{{ number_format($p['count']) }}</td><td><meter min="0" max="{{ $b['max'] }}" value="{{ $p['count'] }}">{{ $p['count'] }}</meter></td></tr>
            @endforeach
        </tbody>
    </table>
    @if ($b['hidden'])
        <p class="site-form-note">A place with fewer than {{ $b['min'] }} requests is not shown.</p>
    @endif
@endif
