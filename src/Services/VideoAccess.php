<?php

namespace HlsVideos\Services;

/** What VideoKeyGuard found out about one request. */
class VideoAccess
{
    /**
     * @param  string|null  $viewer     "s:{student id}" or "a:{admin id}"; null = unknown (key protection off, or only logging)
     * @param  string|null  $pageToken  ?pt= for the playlists this one links to
     */
    public function __construct(public ?string $viewer = null, public ?string $pageToken = null)
    {
    }
}
