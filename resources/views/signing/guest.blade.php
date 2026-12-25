{{-- Row W-1115: the page of a guest who signs a document with no account here. The guest reads the document, signs it
     in DocuSeal, and comes back for the signed copy. It has the language and the direction of the reader, and both themes. --}}
@php
    $locale = str_replace('_', '-', app()->getLocale());
    $label = ['document' => __('Read the document'), 'signed' => __('Download the signed PDF'), 'audit' => __('Download the audit trail')];
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ data_get(config('locales.locales'), $locale.'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <meta name="color-scheme" content="light dark">
    <title>{{ __('A document for your signature') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.125rem/1.6 system-ui, sans-serif; background: #ffffff; color: #0f172a; }
        main { box-sizing: border-box; inline-size: 100%; max-inline-size: 34rem; padding: 1.5rem; overflow-wrap: anywhere; }
        h1 { font-size: 1.6rem; line-height: 1.2; margin: 0; }
        p { margin-block: .75rem; }
        ul { list-style: none; margin: 1.25rem 0 0; padding: 0; display: grid; gap: .75rem; }
        a { display: block; padding: .8rem 1rem; border: 2px solid #1d4ed8; border-radius: .6rem; color: #1d4ed8; font-weight: 600; text-align: center; text-decoration: none; }
        a.main { background: #1d4ed8; color: #ffffff; }
        a:focus-visible { outline: 3px solid #b45309; outline-offset: 3px; }
        @media (prefers-color-scheme: dark) {
            body { background: #050a14; color: #f1f5f9; }
            a { border-color: #93c5fd; color: #93c5fd; }
            a.main { background: #93c5fd; color: #050a14; }
            a:focus-visible { outline-color: #fbbf24; }
        }
        @media (min-width: 1600px) { body { font-size: 1.5rem; } main { max-inline-size: 60rem; } }
    </style>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        <p>{{ __('This page is for :name.', ['name' => $name]) }}</p>
        <p>{{ $signed ? __('You have signed this document.') : '' }} {{ $words }}</p>
        @if ($link !== null)
            <p>{{ $whole ? __('Read the document. Then sign it with your finger or your name.') : __('Read the document first. The signing page then shows a sheet that names this document by its number, and you sign that sheet.') }}</p>
        @endif
        <ul>
            @foreach ($files as $file)
                <li><a href="{{ $file['href'] }}" rel="noreferrer">{{ $label[$file['which']] }}</a></li>
            @endforeach
            @if ($link !== null)
                <li><a class="main" href="{{ $link }}" rel="noopener noreferrer">{{ __('Sign in DocuSeal') }}</a></li>
            @endif
        </ul>
        @if ($link !== null || $signed)
            <p>{{ __('Keep this link. When everybody has signed, the signed copy is here.') }}</p>
        @endif
    </main>
</body>
</html>
