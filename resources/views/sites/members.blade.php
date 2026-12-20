{{-- W-1045: the answer for a page of an organization's site that is for members only. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>For members</title>
    @include('sites.style', ['nonce' => $nonce, 'theme' => 'light', 'accent' => '#643264'])
</head>
<body class="site site--light">
    <main class="site-main">
        <h1>For members</h1>
        @if ($level)
            <p>This page of {{ $siteTitle }} is for members at the level {{ $level }}.</p>
        @else
            <p>This page of {{ $siteTitle }} is for members.</p>
        @endif
        @if (! $signedIn)
            <p><a href="{{ $login }}">Sign in</a> to read it.</p>
        @endif
    </main>
</body>
</html>
