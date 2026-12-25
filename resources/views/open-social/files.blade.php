@if ($files !== [])
    <div class="osp-files">
        @foreach ($files as $f)
            @if ($f['kind'] === 'Image')
                <img src="{{ $f['url'] }}" alt="{{ __('Picture :n of :count', ['n' => $loop->iteration, 'count' => $loop->count]) }}" loading="lazy">
            @elseif ($f['kind'] === 'Video')
                <video src="{{ $f['url'] }}" controls preload="metadata" aria-label="{{ __('Video of this post') }}"></video>
            @else
                <audio src="{{ $f['url'] }}" controls preload="metadata" aria-label="{{ __('Sound of this post') }}"></audio>
            @endif
        @endforeach
    </div>
@endif
