{{-- W-1045: the answer for a page of an organization's site that is for members only. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), app()->getLocale().'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('For members') }}</title>
    @include('sites.style', ['nonce' => $nonce, 'theme' => 'light', 'accent' => '#643264'])
</head>
<body class="site site--light">
    <main class="site-main">
        <h1>{{ __('For members') }}</h1>
        @if ($level)
            <p>{{ __('This page of :site is for members at the level :level.', ['site' => $siteTitle, 'level' => $level]) }}</p>
        @else
            <p>{{ __('This page of :site is for members.', ['site' => $siteTitle]) }}</p>
        @endif
        @if (! $signedIn)
            <p><a href="{{ $login }}">{{ __('Sign in to read it.') }}</a></p>
        @endif
    </main>
</body>
</html>
