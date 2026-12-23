{{-- Lane long-posts (W-0749): a short message page for the links in article mail. Every value is printed with {{ }}. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), app()->getLocale().'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    @include('sites.style', ['nonce' => $nonce, 'theme' => $theme, 'accent' => $accent])
</head>
<body class="site site--{{ $theme }}">
    <main class="site-main">
        <h1>{{ $title }}</h1>
        <p>{{ $text }}</p>
        @if ($action)
            <form method="post" action="{{ $action }}">
                <input type="hidden" name="_token" value="{{ $csrf }}">
                <button type="submit" class="site-button">{{ __('Confirm my address') }}</button>
            </form>
        @endif
    </main>
</body>
</html>
