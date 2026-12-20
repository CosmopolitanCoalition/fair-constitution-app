{{-- W-1051: the video player block: the video library of the owner, by subject. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@foreach ($b['groups'] as $group)
    <h3 class="site-month">{{ $group['subject'] }}</h3>
    <ul class="site-videos">
        @foreach ($group['films'] as $film)
            <li>
                @if ($film['src'] !== null && ! $b['preview'])
                    <video controls preload="none" aria-label="{{ $film['title'] }}">
                        <source src="{{ $film['src'] }}" type="{{ $film['mime'] }}">
                    </video>
                    <p>{{ $film['title'] }}</p>
                @elseif ($film['link'] !== null)
                    <p><a href="{{ $film['link'] }}" rel="noopener">{{ $film['title'] }}</a></p>
                @else
                    <p>{{ $film['title'] }}</p>
                @endif
            </li>
        @endforeach
    </ul>
@endforeach
