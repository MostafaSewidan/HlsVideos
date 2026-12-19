<?php

namespace HlsVideos\Services;

/** What VideoKeyGuard found out about one request. */
class VideoAccess
{
    /**
     * @param  string|null  $viewer     "s:{student id}" or "a:{admin id}"; null = unknown (key protection off, or only logging)
     * @param  string|null  $pageToken  ?pt= for the playlists this one links to
     * @param  string|null  $session    session of the token (VideoKeyToken): goes into the key urls of a playlist
     * @param  string|null  $clientKey  public key to encrypt the video key for (VideoKeyExchange), null = send it plain
     */
    public function __construct(
        public ?string $viewer = null,
        public ?string $pageToken = null,
        public ?string $session = null,
        public ?string $clientKey = null,
    ) {
    }
}
