{{-- Processing video: stage + percent, polled by HlsEncodeProgress (hls-video-maneger). $progress = EncodeStatus::forVideo(). --}}
<div class="hls-encode" data-encode-progress
     data-progress-url="{{ route('hls.videos.progress', $video->id) }}"
     data-options-url="{{ route('hls.videos.options', $video->id) }}"
     data-poll="{{ config('hls-videos.encode_progress.poll_seconds', 4) }}"
     data-stage="{{ $progress['stage'] }}" data-percent="{{ $progress['percent'] ?? 0 }}">

    <div class="hls-encode__media">
        <img class="hls-encode__thumb" src="{{ $video->thumb_url }}" alt="" onerror="this.remove()">
        <div class="hls-encode__overlay">
            <div class="hls-encode__percent"><span data-encode-percent>{{ $progress['percent'] ?? 0 }}</span><small>%</small></div>
            <div class="hls-encode__label" data-encode-label>{{ $progress['label'] }}</div>
        </div>
    </div>

    <div class="hls-encode__body">
        <div class="hls-encode__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] ?? 0 }}">
            <span data-encode-bar style="width: {{ $progress['percent'] ?? 0 }}%"></span>
        </div>

        <ol class="hls-encode__steps">
            <li data-encode-step="queued,download"><span class="hls-encode__dot"></span>{{ __('تجهيز') }}</li>
            <li data-encode-step="analyze"><span class="hls-encode__dot"></span>{{ __('تحليل') }}</li>
            <li data-encode-step="encode"><span class="hls-encode__dot"></span>{{ __('تحويل الجودات') }}</li>
            <li data-encode-step="upload"><span class="hls-encode__dot"></span>{{ __('النشر') }}</li>
        </ol>

        <div class="hls-encode__note" data-encode-note>
            <i class="fa fa-info-circle"></i>
            <span>{{ __('تقدر تقفل الصفحة أو لوحة التحكم براحتك، المعالجة شغالة على سيرفراتنا ومش هتتأثر. الفيديو هيظهر هنا جاهز أول ما يخلص.') }}</span>
        </div>

        <div class="hls-encode__note hls-encode__note--failed" data-encode-failed hidden>
            <i class="fa fa-exclamation-triangle"></i>
            <span>{{ __('احذف الفيديو وارفعه تاني، ولو المشكلة اتكررت تواصل مع الدعم.') }}</span>
        </div>
    </div>
</div>
