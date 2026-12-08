<?php

namespace HlsVideos\Events;

/**
 * An encode moved to a new stage (EncodeStatus), or its ffmpeg percent moved.
 * The encoder node listens and reports it to the master, which shows it on the
 * tenant's dashboard.
 */
class VideoEncodeProgressEvent
{
    public function __construct(
        public $videoId,
        public string $stage,
        public ?int $encodePercent = null,
    ) {
    }
}
