<div class="site-columns">
    @foreach (['left', 'right'] as $side)
        <div>
            @if ($b[$side]['heading'] !== '')
                <h3>{{ $b[$side]['heading'] }}</h3>
            @endif
            @foreach ($b[$side]['paras'] as $para)
                <p>@include('sites.runs', ['runs' => $para])</p>
            @endforeach
        </div>
    @endforeach
</div>
