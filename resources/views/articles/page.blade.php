{{-- Lane long-posts (W-0749): the page of one article. Every value a writer wrote is printed with {{ }}. The page loads no script. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), str_replace('_', '-', app()->getLocale()).'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $a['title'] }} - {{ $a['writer'] }}</title>
    @if ($a['summary'] !== '')
        <meta name="description" content="{{ $a['summary'] }}">
        <meta property="og:description" content="{{ $a['summary'] }}">
    @endif
    <meta property="og:title" content="{{ $a['title'] }}">
    <meta property="og:type" content="article">
    @unless ($a['public'])
        <meta name="robots" content="noindex, nofollow">
    @endunless
    @include('sites.style', ['nonce' => $nonce, 'theme' => $theme, 'accent' => $accent])
    <style nonce="{{ $nonce }}">
        .lpo-byline { opacity: .8; font-size: .95rem; }
        .lpo-summary { font-size: 1.15rem; }
        .lpo-cover { margin: 0 0 1.5rem; }
        .lpo-cover img { max-width: 100%; height: auto; display: block; border-radius: 6px; }
        .lpo-box { margin-top: 2rem; padding: 1rem; border: 1px solid rgba(128, 128, 128, .4); border-radius: 6px; }
        .lpo-box input[type="email"] { padding: .4rem; min-width: 16rem; max-width: 100%; }
        .lpo-box button { padding: .45rem 1rem; }
        .lpo-notice { padding: .5rem 1rem; background: #e7f3ec; color: #12351f; border-radius: 6px; }
        .lpo-problem { padding: .5rem 1rem; background: #fbe4e4; color: #4a1010; border-radius: 6px; }
    </style>
</head>
<body class="site site--{{ $theme }}">
    @if ($a['draft'])
        <p class="site-preview" role="status">{{ __('Draft. Only you read this until you publish it.') }}</p>
    @endif
    <main class="site-main">
        <article>
            <h1>{{ $a['title'] }}</h1>
            <p class="lpo-byline">{{ __('By :name', ['name' => $a['writer']]) }}@if ($a['date']), <time datetime="{{ $a['date'] }}">{{ $a['date'] }}</time>@endif
                @if ($a['edited'])<span class="lpo-edited">({{ __('edited') }} <time datetime="{{ $a['edited'] }}">{{ $a['edited'] }}</time>)</span>@endif
            </p>
            @if ($a['cover'])
                <figure class="lpo-cover"><img src="{{ $a['cover'] }}" alt=""></figure>
            @endif
            @if ($a['summary'] !== '')
                <p class="lpo-summary">{{ $a['summary'] }}</p>
            @endif
            @foreach ($a['blocks'] as $block)
                <section class="site-block site-block--{{ $block['kind'] }}">
                    @includeIf('sites.blocks.'.$block['kind'], ['b' => $block['data']])
                </section>
            @endforeach
        </article>

        @if ($notice !== '')
            <p class="lpo-notice" role="status">{{ $notice }}</p>
        @endif
        @if ($problem !== '')
            <p class="lpo-problem" role="alert">{{ $problem }}</p>
        @endif

        @if (! $a['draft'])
            @if ($signedIn && ! $mine)
                <section class="lpo-box" aria-label="{{ __('Follow') }}">
                    <form method="post" action="{{ $address }}/follow">
                        <input type="hidden" name="_token" value="{{ $csrf }}">
                        <input type="hidden" name="follow" value="{{ $follows ? '0' : '1' }}">
                        <button type="submit">{{ $follows ? __('Stop following :name', ['name' => $a['writer']]) : __('Follow :name', ['name' => $a['writer']]) }}</button>
                    </form>
                </section>
            @endif
            @if ($a['public'])
                <section class="lpo-box" aria-label="{{ __('New articles by mail') }}">
                    <h2>{{ __('New articles by mail') }}</h2>
                    @if ($mailAvailable)
                        <form method="post" action="{{ $address }}/mail">
                            <input type="hidden" name="_token" value="{{ $csrf }}">
                            <label for="lpo-email">{{ __('Your mail address') }}</label><br>
                            <input id="lpo-email" type="email" name="email" maxlength="254" autocomplete="email" required>
                            <button type="submit">{{ __('Ask for mail') }}</button>
                        </form>
                        <p class="lpo-byline">{{ __('A mail asks you to confirm the address first. Every mail has a link that stops the mail. The writer never sees your address.') }}</p>
                    @else
                        <p>{{ __('Mail is not available on this box.') }}</p>
                    @endif
                </section>
            @endif
        @endif
    </main>
</body>
</html>
