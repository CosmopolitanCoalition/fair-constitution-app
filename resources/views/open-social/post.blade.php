@extends('open-social.layout')
@section('title', $name)
@section('main')
    <header class="osp-head">
        @if ($picture)<img src="{{ $picture }}" alt="">@endif
        <div>
            <h1><a href="{{ $home }}">{{ $name }}</a></h1>
            <p>{{ $at }}, <time datetime="{{ $post['day'] }}">{{ $post['day'] }}</time></p>
        </div>
    </header>
    <article class="osp-post">
        {!! $post['html'] !!}
        @include('open-social.files', ['files' => $post['files']])
    </article>
@endsection
