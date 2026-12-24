{{-- Lane sites (W-0748): one public page of a site. Every value an owner wrote is printed with {{ }}. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ data_get(config('locales.locales'), str_replace('_', '-', app()->getLocale()).'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- W-1035: the title, description, share card, canonical address and structured data of the page. --}}
    <title>{{ $head['title'] }}</title>
    @if ($head['description'] !== '')
        <meta name="description" content="{{ $head['description'] }}">
        <meta property="og:description" content="{{ $head['description'] }}">
        <meta name="twitter:description" content="{{ $head['description'] }}">
    @endif
    <link rel="canonical" href="{{ $head['url'] }}">
    <meta property="og:title" content="{{ $isFront ? $siteTitle : $pageTitle }}">
    <meta property="og:site_name" content="{{ $siteTitle }}">
    <meta property="og:type" content="{{ $head['og_type'] }}">
    <meta property="og:url" content="{{ $head['url'] }}">
    @if ($head['image'])
        <meta property="og:image" content="{{ $head['image'] }}">
        <meta name="twitter:image" content="{{ $head['image'] }}">
    @endif
    <meta name="twitter:card" content="{{ $head['card'] }}">
    <meta name="twitter:title" content="{{ $head['title'] }}">
    {{-- W-1107: the verification marks of the search services. Each is a checked token. --}}
    @foreach ($head['verify'] ?? [] as $mark)
        <meta name="{{ $mark['name'] }}" content="{{ $mark['content'] }}">
    @endforeach
    @if ($head['hidden'])
        <meta name="robots" content="noindex, nofollow">
    @endif
    @if ($measurementId)
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ $measurementId }}" nonce="{{ $nonce }}"></script>
        <script nonce="{{ $nonce }}">window.dataLayer = window.dataLayer || []; function gtag() { dataLayer.push(arguments); } gtag('js', new Date()); gtag('config', @json($measurementId));</script>
    @endif
    @include('sites.style', ['nonce' => $nonce, 'theme' => $theme, 'accent' => $accent])
</head>
<body class="site site--{{ $theme }}">
    {{-- W-1035: structured data of the page, as schema.org microdata. --}}
    @foreach ($head['items'] as $item)
        <div hidden itemscope itemtype="https://schema.org/{{ $item['type'] }}">
            @foreach ($item['props'] as $prop => $value)
                @if (in_array($prop, ['url', 'image'], true))
                    <link itemprop="{{ $prop }}" href="{{ $value }}">
                @else
                    <meta itemprop="{{ $prop }}" content="{{ $value }}">
                @endif
            @endforeach
        </div>
    @endforeach
    @if ($preview)
        <p class="site-preview" role="status">{{ __('Preview. Visitors do not see this version until you publish it.') }}</p>
    @endif
    <header class="site-head">
        <a class="site-name" href="{{ $home }}">{{ $siteTitle }}</a>
        @if (count($menu) > 0)
            <nav aria-label="{{ __('Site menu') }}">
                <ul class="site-menu">
                    @foreach ($menu as $item)
                        <li><a href="{{ $item['url'] }}" @if ($item['current']) aria-current="page" @endif>{{ $item['title'] }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </header>
    <main class="site-main">
        @unless ($isFront)
            <h1>{{ $pageTitle }}</h1>
        @endunless
        @foreach ($blocks as $block)
            <section class="site-block site-block--{{ $block['kind'] }}">
                @includeIf('sites.blocks.'.$block['kind'], ['b' => $block['data']])
            </section>
        @endforeach
    </main>
</body>
</html>
