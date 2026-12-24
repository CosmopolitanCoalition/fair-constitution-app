{{-- W-1049: a form of the owner. It posts to this node only. Every value is printed with {{ }}. --}}
<h2>{{ $b['title'] }}</h2>
{{-- W-1050: the state of one toolkit request, for the person who asked. No name, no address and no tracking code. --}}
@if ($b['request'] !== null)
    <div class="site-form-note" role="status">
        <p><strong>{{ $b['request']['making'] ? __('Your toolkit is being made. It is not sent yet.') : ['asked' => __('Your request came in. Nobody has decided on it yet.'), 'approved' => __('Your request was approved. The toolkit is not sent yet.'), 'sent' => __('Your toolkit was sent.'), 'received' => __('Your toolkit was received.'), 'refused' => __('Your request was refused.')][$b['request']['state']] ?? '' }}</strong></p>
        <p>{{ __('Place: :place. Asked on :date.', ['place' => $b['request']['place'], 'date' => $b['request']['asked']]) }}@if ($b['request']['changed'] !== null) {{ __('Last change on :date.', ['date' => $b['request']['changed']]) }}@endif</p>
        <p>{{ __('Keep the address of this page. It shows the state of your request each time you open it.') }}</p>
    </div>
@elseif ($b['asked'])
    <p class="site-form-note" role="alert">{{ __('No request was found at this address.') }}</p>
@endif
@if ($b['state'] === 'sent')
    <p class="site-form-note" role="status">{{ $b['thanks'] }}</p>
@else
    @if ($b['state'] !== '')
        <p class="site-form-note" role="alert">{{ $b['problem'] }}</p>
    @endif
    @if ($b['intro'] !== '')
        <p>{{ $b['intro'] }}</p>
    @endif
    @if ($b['action'] === null)
        <p class="site-form-note">{{ __('Visitors fill in this form on the published page.') }}</p>
    @else
        <form class="site-form" method="post" action="{{ $b['action'] }}">
            <input type="hidden" name="stamp" value="{{ $b['stamp'] }}">
            <div class="site-form-trap" aria-hidden="true">
                <label>{{ __('Leave this field empty') }} <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            @foreach ($b['fields'] as $f)
                <label>
                    <span>{{ $f['label'] }}@if ($f['required']) {{ __('(required)') }}@endif</span>
                    @if ($f['type'] === 'long')
                        <textarea name="f[{{ $f['id'] }}]" rows="6" maxlength="{{ $f['max'] }}" @if ($f['required']) required @endif></textarea>
                    @elseif ($f['type'] === 'choice')
                        <select name="f[{{ $f['id'] }}]" @if ($f['required']) required @endif>
                            <option value="">{{ __('Choose') }}</option>
                            @foreach ($f['options'] as $option)
                                <option value="{{ $option }}">{{ $option }}</option>
                            @endforeach
                        </select>
                    @elseif ($f['type'] === 'place')
                        <select name="f[{{ $f['id'] }}]" @if ($f['required']) required @endif>
                            <option value="">{{ __('Choose') }}</option>
                            @foreach ($b['places'] as $place)
                                <option value="{{ $place['id'] }}">{{ $place['name'] }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="{{ $f['type'] === 'email' ? 'email' : ($f['type'] === 'phone' ? 'tel' : 'text') }}" name="f[{{ $f['id'] }}]" maxlength="{{ $f['max'] }}" @if ($f['required']) required @endif>
                    @endif
                </label>
            @endforeach
            <button type="submit">{{ $b['button'] }}</button>
        </form>
    @endif
@endif
