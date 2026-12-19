@push('hls-styles')
    @include('hls-videos::components._cssvideo')
@endpush
@php
    $videoType = isset($videoType) ? $videoType : 'hls';
    $password = isset($password) ? $password : null;
    $authToken = isset($authToken) ? $authToken : null;
    $version = isset($version) ? $version : null;
@endphp
<div class="video-container">
    {{-- <div class="video-overlay-left" onclick="alert('here')">
        <i class="fa fa-chevron-left"></i>
        <i class="fa fa-chevron-left"></i>
        <i class="fa fa-chevron-left"></i>
        <i class="fa fa-chevron-left"></i>
        <i class="fa fa-chevron-left"></i>
    </div>
    <div class="video-overlay-right" onclick="alert('here')"></div> --}}
    {{-- The poster is set by the script once the CDN to use is known (chooseStartCdn). --}}
    <video id="player" playsinline controls data-poster="{{ $video->thumb_url }}" class="plyr"
        @if ($videoType === 'hls') data-src="{{ $streamUrl }}" @endif>
        {{-- Not a <source> for HLS: newer Chrome would start playing it by itself, next to hls.js. --}}
        @if ($videoType !== 'hls')
            <source src="{{ $video->original_video_link }}" type="video/mp4" />
        @endif
    </video>
    <div class="video-loading-overlay" id="video-loader">
        <div class="spinner"></div>
    </div>
</div>
@push('hls-scripts')
    @include('hls-videos::components._jsvideo', ['videoType' => $videoType, 'password' => $password, 'authToken' => $authToken, 'version' => $version])
@endpush
