{{-- W-1046: a donation. The bar and the chart are drawn on the server. Each amount is also printed as text. --}}
@if ($b['title'] !== '')
    <h2>{{ $b['title'] }}</h2>
@endif
@if ($b['text'] !== '')
    <p>{{ $b['text'] }}</p>
@endif
@if ($b['goal'] !== null)
    <p class="site-goal-text">{{ __(':raised of :goal (:percent percent)', ['raised' => $b['raised'], 'goal' => $b['goal'], 'percent' => $b['percent']]) }}</p>
    <svg class="site-bar site-goal" width="100%" height="16" aria-hidden="true" focusable="false">
        <rect class="site-bar-track" width="100%" height="16" rx="4"></rect>
        <rect class="site-bar-fill" width="{{ min(100, $b['percent']) }}%" height="16" rx="4"></rect>
    </svg>
@else
    <p class="site-goal-text">{{ __('Given so far: :raised', ['raised' => $b['raised']]) }}</p>
@endif
<p>{{ trans_choice('{0} No gift yet.|{1} One gift.|[2,*] :count gifts.', $b['gifts'], ['count' => $b['gifts']]) }}
    @if ($b['until'] !== null)
        {{ $b['open'] ? __('The last day is :day.', ['day' => $b['until']]) : __('This collection ended on :day.', ['day' => $b['until']]) }}
    @endif
</p>
@if ($b['open'])
    <p class="site-amounts">
        @foreach ($b['amounts'] as $amount)
            <a class="site-button" href="{{ $amount['url'] }}">{{ $amount['label'] }}</a>
        @endforeach
        <a class="site-button" href="{{ $b['url'] }}">{{ __('Choose an amount') }}</a>
    </p>
    @if ($b['interval'] !== 'once')
        <p>{{ $b['interval'] === 'month' ? __('The gift repeats every month.') : __('The gift repeats every year.') }}</p>
    @endif
@endif
@if ($b['books'] !== null)
    <p>{{ $b['books']['paid'] === '' ? __('No cost is written down for this year yet.') : __('Paid out this year: :amounts.', ['amounts' => $b['books']['paid']]) }}
        <a href="{{ $b['books']['href'] }}">{{ __('See every receipt and every cost') }}</a></p>
@endif
@if ($b['months'] !== [])
    <table class="site-gifts">
        <caption>{{ __('Gifts by month') }}</caption>
        <thead><tr><th scope="col">{{ __('Month') }}</th><td></td><th scope="col">{{ __('Amount') }}</th></tr></thead>
        <tbody>
            @foreach ($b['months'] as $month)
                <tr>
                    <th scope="row">{{ $month['name'] }}</th>
                    <td><svg class="site-bar" width="100%" height="14" aria-hidden="true" focusable="false"><rect class="site-bar-fill" width="{{ $month['width'] }}%" height="14" rx="4"></rect></svg></td>
                    <td class="site-gift-amount">{{ $month['amount'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
