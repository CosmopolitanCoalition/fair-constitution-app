{{-- W-1114: the plain public page of an open profile or one of its posts. A value of the owner is printed escaped, or comes from SocialPosts::html, which escapes it. No script. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), str_replace('_', '-', app()->getLocale()).'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="light dark">
    <title>@yield('title') - {{ $at }}</title>
    @include('sites.style', ['nonce' => $nonce, 'theme' => 'light', 'accent' => $accent])
    <style nonce="{{ $nonce }}">
        body.site { background: #ffffff; color: #1b0d1b; overflow-wrap: anywhere; }
        .site a:focus-visible { outline: 3px solid var(--accent); outline-offset: 3px; }
        .osp-head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; }
        .osp-head img { inline-size: 5rem; block-size: 5rem; border-radius: 50%; }
        .osp-head h1, .osp-head p { margin: 0; }
        .osp-post { padding-block: 1rem; border-block-end: 1px solid rgba(128, 128, 128, .4); }
        .osp-post h2 { margin-block: 0 .25rem; font-size: 1.2rem; }
        .osp-files { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(16rem, 100%), 1fr)); gap: .75rem; }
        .osp-files img, .osp-files video { inline-size: 100%; block-size: auto; border-radius: 6px; }
        .osp-files audio { inline-size: 100%; }
        .osp-how { margin-block: 1.5rem; padding: .75rem 1rem; border: 1px solid rgba(128, 128, 128, .5); border-radius: 6px; }
        @media (min-width: 110rem) { body.site { font-size: 1.5rem; } }
        @media (prefers-color-scheme: dark) {
            body.site { background: #1b0d1b; color: #f6eef6; }
            .site a { color: #eed28f; }
            .site a:focus-visible { outline-color: #eed28f; }
        }
    </style>
</head>
<body class="site">
    <main class="site-main">
        @yield('main')
        <p class="osp-how">{{ __('To follow :name, search for :address in Mastodon or another app of the open social network, and press Follow there.', ['name' => $name, 'address' => $at]) }}</p>
    </main>
</body>
</html>
