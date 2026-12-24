{{-- The plain page of a refused or failed request, when the page Error.vue cannot be shown (bootstrap/app.php).
     It stands in for the page of the framework: the views errors::401 to errors::503 use it. It has the
     language and the direction of the reader. The status code never changes here. --}}
@php
    $code = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500;
    $words = [
        401 => __('Unauthorized'),
        402 => __('Payment Required'),
        403 => __('Forbidden'),
        404 => __('Not Found'),
        419 => __('Page Expired'),
        429 => __('Too Many Requests'),
        500 => __('Server Error'),
        503 => __('Service Unavailable'),
    ];
    $title = $words[$code] ?? ($code >= 500 ? __('Server Error') : __('This request could not be done.'));
    // A refusal can say why in words for the person. The message of any other failure is not for a page.
    $reason = in_array($code, [403, 409, 422], true) ? trim($exception->getMessage()) : '';
    $locale = str_replace('_', '-', app()->getLocale());
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ data_get(config('locales.locales'), $locale.'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.125rem/1.6 system-ui, sans-serif; background: #050a14; color: #f1f5f9; }
        main { max-width: 32rem; padding: 1.5rem; }
        h1 { font-size: 1.6rem; line-height: 1.2; margin: 0; }
        p { margin-block: .5rem; }
        .code { color: #cbd5e1; }
        a { color: #f6c453; }
    </style>
</head>
<body>
    <main>
        <p class="code">{{ $code }}</p>
        <h1>{{ $title }}</h1>
        @if ($reason !== '' && $reason !== $title)
            <p>{{ $reason }}</p>
        @endif
        <p><a href="/">{{ __('Go to the home page') }}</a></p>
    </main>
</body>
</html>
