@foreach ($b['paras'] as $para)
    <p>@include('sites.runs', ['runs' => $para])</p>
@endforeach
