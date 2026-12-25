@extends('open-social.layout')
@section('title', $name)
@section('main')
    <header class="osp-head">
        @if ($picture)<img src="{{ $picture }}" alt="">@endif
        <div>
            <h1>{{ $name }}</h1>
            <p>{{ $at }}</p>
        </div>
    </header>
    {!! \App\Services\OpenSocial\SocialPosts::html((string) $about) !!}
    @forelse ($posts as $post)
        <article class="osp-post">
            @if ($post['title'])<h2>{{ $post['title'] }}</h2>@endif
            {!! $post['html'] !!}
            @include('open-social.files', ['files' => $post['files']])
            <p><a href="{{ $post['link'] }}"><time datetime="{{ $post['day'] }}">{{ \Illuminate\Support\Carbon::parse($post['day'])->locale(app()->getLocale())->isoFormat('LL') }}</time></a></p>
        </article>
    @empty
        <p>{{ __('There is no public post here yet.') }}</p>
    @endforelse
    @if ($next)
        <p><a href="{{ $home }}?after={{ $next }}">{{ __('Older posts') }}</a></p>
    @endif
@endsection
