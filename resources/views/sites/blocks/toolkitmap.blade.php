{{-- W-1050: the toolkit map. Counts by place only: no name, no address, no point of a person. Every value is printed with {{ }}. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if ($b['intro'] !== '')
    <p>{{ $b['intro'] }}</p>
@endif
@if ($b['places'] === [])
    <p class="site-form-note">{{ trans_choice('{1} No place has :count request or more yet.|[2,*] No place has :count requests or more yet.', (int) $b['min'], ['count' => $b['min']]) }}</p>
@else
    @if ($b['total'] > 0)
        <p>{{ __('Toolkits asked for: :count.', ['count' => \App\Support\ReaderLanguage::number($b['total'])]) }}</p>
    @endif
    @if ($b['dots'] !== [])
        <svg class="site-toolkit-map" viewBox="0 0 720 360" role="img" aria-label="{{ __('A world sheet with one dot for each place. The table below gives the same counts.') }}">
            <rect x="0" y="0" width="720" height="360" fill="none" stroke="currentColor" stroke-opacity=".4"></rect>
            <line x1="0" y1="180" x2="720" y2="180" stroke="currentColor" stroke-opacity=".2"></line>
            <line x1="360" y1="0" x2="360" y2="360" stroke="currentColor" stroke-opacity=".2"></line>
            @foreach ($b['dots'] as $p)
                <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="{{ round(4 + 12 * sqrt($p['count'] / max(1, $b['max'])), 1) }}" fill="currentColor" fill-opacity=".45"><title>{{ $p['name'] }}: {{ $p['count'] }}</title></circle>
            @endforeach
        </svg>
    @endif
    <table class="site-toolkit-counts">
        <caption>{{ __('Toolkit requests by place') }}</caption>
        <thead><tr><th scope="col">{{ __('Place') }}</th><th scope="col">{{ __('Requests') }}</th><th scope="col"><span class="site-toolkit-hide">{{ __('Share') }}</span></th></tr></thead>
        <tbody>
            @foreach ($b['places'] as $p)
                <tr><th scope="row">{{ $p['name'] }}</th><td>{{ \App\Support\ReaderLanguage::number($p['count']) }}</td><td><meter min="0" max="{{ $b['max'] }}" value="{{ $p['count'] }}">{{ $p['count'] }}</meter></td></tr>
            @endforeach
        </tbody>
    </table>
    @if ($b['hidden'])
        <p class="site-form-note">{{ trans_choice('{1} A place with fewer than :count request is not shown.|[2,*] A place with fewer than :count requests is not shown.', (int) $b['min'], ['count' => $b['min']]) }}</p>
    @endif
@endif
