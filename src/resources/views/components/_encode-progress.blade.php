{{-- Processing video: one progress bar, polled by HlsEncodeProgress (hls-video-maneger). $progress = EncodeStatus::forVideo(). --}}
<div class="hls-encode" data-encode-progress
     data-progress-url="{{ route('hls.videos.progress', $video->id) }}"
     data-options-url="{{ route('hls.videos.options', $video->id) }}"
     data-poll="{{ config('hls-videos.encode_progress.poll_seconds', 3) }}"
     data-stage="{{ $progress['stage'] }}" data-percent="{{ $progress['percent'] ?? 0 }}">

    <div class="hls-encode__head">
        <span class="hls-encode__icon"><i class="fa fa-film"></i></span>
        <span class="hls-encode__title" data-encode-processing>{{ __('جاري تجهيز الفيديو') }}</span>
        <span class="hls-encode__title hls-encode__title--failed" data-encode-failed hidden>{{ __('تعذّر تجهيز الفيديو') }}</span>
        <span class="hls-encode__percent" data-encode-processing><span data-encode-percent>{{ $progress['percent'] ?? 0 }}</span>%</span>
    </div>

    <div class="hls-encode__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] ?? 0 }}" data-encode-processing>
        <span data-encode-bar style="width: {{ $progress['percent'] ?? 0 }}%"></span>
    </div>

    <p class="hls-encode__hint" data-encode-processing>{{ __('تقدر تقفل الصفحة، هنكمّل التجهيز والفيديو هيظهر هنا أول ما يبقى جاهز.') }}</p>
    <p class="hls-encode__hint" data-encode-failed hidden>{{ __('احذف الفيديو وارفعه تاني، ولو المشكلة اتكررت تواصل مع الدعم.') }}</p>
</div>
