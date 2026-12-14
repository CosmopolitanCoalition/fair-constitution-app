{{-- Lane long-posts (W-0749): a quote. Every value is printed with {{ }}. --}}
<blockquote class="site-quote">
    <p>@foreach ($b['lines'] as $i => $line)@if ($i > 0)<br>@endif{{ $line }}@endforeach</p>
    @if ($b['source'] !== '')
        <cite>{{ $b['source'] }}</cite>
    @endif
</blockquote>
