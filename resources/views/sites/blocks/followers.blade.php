{{-- Lane follower-counts: the kept number of each account the owner chose for the site. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if ($b['rows'] === [])
    <p>{{ __('Choose an account that the site may show.') }}</p>
@else
    <ul class="site-support">
        @foreach ($b['rows'] as $row)
            <li><strong>{{ $row['service_name'] }}</strong>
                <span>{{ \App\Support\ReaderLanguage::number($row['count']) }} {{ ['members' => __('members'), 'subscribers' => __('subscribers')][$row['noun']] ?? __('followers') }}</span>
            </li>
        @endforeach
    </ul>
@endif
