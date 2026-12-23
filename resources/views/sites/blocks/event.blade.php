{{-- W-1048: the page of one event of the owner's calendar. --}}
<p class="site-event-when"><time datetime="{{ $b['date'] }}">{{ $b['when'] }}</time></p>
@if ($b['location'] !== '')
    <p class="site-event-place">{{ $b['location'] }}</p>
@endif
@if ($b['members'])
    <p class="site-event-members">{{ __('For members') }}</p>
@endif
@foreach ($b['lines'] as $line)
    <p>{{ $line }}</p>
@endforeach
<p><a href="{{ $b['back'] }}">{{ __('Back to :site', ['site' => $b['site']]) }}</a></p>
