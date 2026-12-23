{{-- Lane sites (W-0748): the plain answer for a site, a page or a picture that is not there or not published. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), app()->getLocale().'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Not found') }}</title>
    @include('sites.style', ['nonce' => $nonce, 'theme' => 'light', 'accent' => '#643264'])
</head>
<body class="site site--light">
    <main class="site-main">
        <h1>{{ __('Not found') }}</h1>
        <p>{{ __('There is no page at this address.') }}</p>
    </main>
</body>
</html>
