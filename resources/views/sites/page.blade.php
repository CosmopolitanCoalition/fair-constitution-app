{{-- Lane sites (W-0748): one public page of a site. Every value an owner wrote is printed with {{ }}. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $isFront ? $siteTitle : $pageTitle.' - '.$siteTitle }}</title>
    @if ($description !== '')
        <meta name="description" content="{{ $description }}">
        <meta property="og:description" content="{{ $description }}">
    @endif
    <meta property="og:title" content="{{ $isFront ? $siteTitle : $pageTitle }}">
    <meta property="og:site_name" content="{{ $siteTitle }}">
    <meta property="og:type" content="website">
    @if ($preview)
        <meta name="robots" content="noindex, nofollow">
    @endif
    @if ($measurementId)
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ $measurementId }}" nonce="{{ $nonce }}"></script>
        <script nonce="{{ $nonce }}">window.dataLayer = window.dataLayer || []; function gtag() { dataLayer.push(arguments); } gtag('js', new Date()); gtag('config', @json($measurementId));</script>
    @endif
    @include('sites.style', ['nonce' => $nonce, 'theme' => $theme, 'accent' => $accent])
</head>
<body class="site site--{{ $theme }}">
    @if ($preview)
        <p class="site-preview" role="status">Preview. Visitors do not see this version until you publish it.</p>
    @endif
    <header class="site-head">
        <a class="site-name" href="{{ $home }}">{{ $siteTitle }}</a>
        @if (count($menu) > 0)
            <nav aria-label="Site menu">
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
