@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if (count($b['posts']) === 0)
    <p>{{ __('No posts yet.') }}</p>
@else
    <ul class="site-posts">
        @foreach ($b['posts'] as $post)
            <li>
                @if ($post['date'])
                    <time datetime="{{ $post['date'] }}">{{ $post['date'] }}</time>
                @endif
                <p>@foreach ($post['lines'] as $i => $line)@if ($i > 0)<br>@endif{{ $line }}@endforeach</p>
            </li>
        @endforeach
    </ul>
@endif
