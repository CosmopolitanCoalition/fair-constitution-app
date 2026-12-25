{{-- Row W-1115: what a person sees at the name of the signing program when it is off, or when the page is
     for the owner of the box only. It has the language and the direction of the reader, and both themes. --}}
@php
    $locale = str_replace('_', '-', app()->getLocale());
    $title = $what === 'off' ? __('The signing program is off') : __('This page is for the owner of this box');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ data_get(config('locales.locales'), $locale.'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="light dark">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.125rem/1.6 system-ui, sans-serif; background: #ffffff; color: #0f172a; }
        main { max-inline-size: 32rem; padding: 1.5rem; }
        h1 { font-size: 1.6rem; line-height: 1.2; margin: 0; }
        p { margin-block: .75rem; }
        @media (prefers-color-scheme: dark) { body { background: #050a14; color: #f1f5f9; } }
        @media (min-width: 1600px) { body { font-size: 1.5rem; } }
    </style>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        @if ($what === 'off')
            <p>{{ __('Your document is safe. Try again in some minutes, or ask the person who sent you the link.') }}</p>
        @else
            <p>{{ __('To sign a document, open the link you received. It must be the whole link.') }}</p>
            <p>{{ __('The owner of the box opens this page from the app: My node, Signing program, Open DocuSeal.') }}</p>
        @endif
    </main>
</body>
</html>
