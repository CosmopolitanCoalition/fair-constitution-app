{{-- Lane long-posts (W-0749): the public articles of the site's owner, one page at a time. Every value is printed with {{ }}. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if (count($b['articles']) === 0)
    <p>{{ __('No articles yet.') }}</p>
@else
    <ul class="site-posts">
        @foreach ($b['articles'] as $a)
            <li>
                @if ($a['date'])
                    <time datetime="{{ $a['date'] }}">{{ $a['date'] }}</time>
                @endif
                @if ($a['edited'])
                    <span class="site-edited">{{ __('(edited)') }}</span>
                @endif
                <h3><a href="{{ $a['url'] }}">{{ $a['title'] }}</a></h3>
                @if ($a['summary'] !== '')
                    <p>{{ $a['summary'] }}</p>
                @endif
            </li>
        @endforeach
    </ul>
@endif
@if ($b['newer'] !== null || $b['older'] !== null)
    <nav class="site-paging" aria-label="{{ __('More articles') }}">
        @if ($b['newer'] !== null)
            <a href="{{ $b['newer'] }}">{{ __('Newer articles') }}</a>
        @endif
        @if ($b['older'] !== null)
            <a href="{{ $b['older'] }}">{{ __('Older articles') }}</a>
        @endif
    </nav>
@endif
