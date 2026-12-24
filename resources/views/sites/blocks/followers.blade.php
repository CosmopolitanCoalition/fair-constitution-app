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
                <span>{{ match ($row['noun']) {
                    'members' => trans_choice('{1} :count member|[0,*] :count members', (int) $row['count'], ['count' => \App\Support\ReaderLanguage::number($row['count'])]),
                    'subscribers' => trans_choice('{1} :count subscriber|[0,*] :count subscribers', (int) $row['count'], ['count' => \App\Support\ReaderLanguage::number($row['count'])]),
                    default => trans_choice('{1} :count follower|[0,*] :count followers', (int) $row['count'], ['count' => \App\Support\ReaderLanguage::number($row['count'])]),
                } }}</span>
            </li>
        @endforeach
    </ul>
@endif
