{{-- W-1048: the calendar block: the next events of one calendar of the owner, by month. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if (count($b['months']) === 0)
    <p>{{ __('No upcoming events.') }}</p>
@else
    @foreach ($b['months'] as $month => $events)
        <h3 class="site-month">{{ $month }}</h3>
        <ul class="site-events">
            @foreach ($events as $event)
                <li>
                    <time datetime="{{ $event['date'] }}">{{ $event['when'] }}</time>
                    <a href="{{ $event['url'] }}">{{ $event['title'] }}</a>
                    @if ($event['location'] !== '')
                        <span class="site-event-place">{{ $event['location'] }}</span>
                    @endif
                    @if ($event['members'])
                        <span class="site-event-members">{{ __('For members') }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endforeach
@endif
