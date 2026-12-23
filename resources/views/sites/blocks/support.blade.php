{{-- W-0750: the pay buttons and the payment handles the owner shows to everyone. A button opens the pay page of the node. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if ($b['text'] !== '')
    <p>{{ $b['text'] }}</p>
@endif
@if ($b['handles'] === [] && $b['buttons'] === [])
    <p>{{ __('The owner has no pay button and no public payment handle yet.') }}</p>
@endif
@if ($b['buttons'] !== [])
    <ul class="site-support">
        @foreach ($b['buttons'] as $button)
            <li>
                <a class="site-button" href="{{ $button['url'] }}">{{ $button['name'] }}</a>
                <span>{{ $button['amount'] !== null ? $button['amount'].' '.$button['currency'] : __('An amount you choose') }},
                    {{ ['once' => __('one time'), 'month' => __('every month'), 'year' => __('every year')][$button['interval']] ?? '' }}</span>
            </li>
        @endforeach
    </ul>
@endif
@if ($b['handles'] !== [])
    <ul class="site-support">
        @foreach ($b['handles'] as $handle)
            <li><strong>{{ $handle['label'] }}</strong>
                @if ($handle['url'] !== null)
                    <a href="{{ $handle['url'] }}" rel="noopener noreferrer nofollow" target="_blank">{{ $handle['text'] }}</a>
                @else
                    <span>{{ $handle['text'] }}</span>
                @endif
            </li>
        @endforeach
    </ul>
@endif
