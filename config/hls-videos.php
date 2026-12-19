<?php

use HlsVideos\Repositories\HlsFolderRepository;
use HlsVideos\Services\Qualities\Mp4ToService;
use HlsVideos\Services\Storages\R2StorageService;

return [
    'access_route_stream' => 'dashboard.video.stream',
    'uploader_access_middleware' => [],
    'uploader_access_url' => env('HLS_VIDEO_UPLOADER_ACCESS_URL', ''),
    'video_folder_middleware' => [],
    'mp4_to_token' => env("HLS_VIDEO_MP4_TO_TOKEN"),
    'temp_disk' => env("HLS_VIDEO_TEMP_DISK", 'temp_video'),
    'thumb_disk' => env("HLS_VIDEO_THUMB_DISK", 'thumbnails'),
    'stream_disk' => env("HLS_VIDEO_STREAM_DISK", 'r2'),

    /*
    |--------------------------------------------------------------------------
    | Disk that holds the ORIGINAL (pre-transcode) video file
    |--------------------------------------------------------------------------
    | Referenced by UploadToStepsLocalencoderService and by the direct upload
    | flow. Must be an S3-compatible disk (R2) when upload_driver is "direct".
    */
    'uploaded_videos_disk' => env("HLS_VIDEO_UPLOADED_DISK", 'r2'),

    /*
    |--------------------------------------------------------------------------
    | Prefix under which original videos are stored on the remote disk
    |--------------------------------------------------------------------------
    | Final key => {prefix}/{tenant->media_folder}/{video_id}/{file_name}
    | Do NOT change on an existing installation: already-uploaded originals
    | live under the old prefix.
    */
    'temp_videos_prefix' => env("HLS_VIDEO_TEMP_PREFIX", 'temp-videos'),

    'video_player_optionstatus' => true,

    /*
    |--------------------------------------------------------------------------
    | Student video player (<x-hls-video>)
    |--------------------------------------------------------------------------
    | player           plyr    = the current player (Plyr 3).
    |                  videojs = the new player (Video.js 10). Needs Chrome/WebView
    |                            111+ or Safari 16.4+; older tablets need plyr.
    | videojs.version  the Video.js CDN version. Every Video.js file is loaded
    |                  with this same version.
    | videojs.skin     default = modern, frosted look
    |                  neutral = lighter, closer to a classic control bar
    |                  compat  = plain, built for older browsers
    */
    'player' => env('HLS_VIDEO_PLAYER', 'plyr'),

    // Start playing as soon as the first segment is in, without waiting for the
    // student to press play. The WebView may still refuse (no user gesture); the
    // student then presses play as before.
    'autoplay' => (bool) env('HLS_VIDEO_AUTOPLAY', true),
    // Where the players' npm files (Video.js, hls.js) come from: the base url, with
    // the package path after it. unpkg = https://unpkg.com,
    // jsDelivr = https://cdn.jsdelivr.net/npm (was down on 2026-12-12).
    'npm_cdn' => env('HLS_VIDEO_NPM_CDN', 'https://unpkg.com'),
    'videojs' => [
        'version' => env('HLS_VIDEO_VIDEOJS_VERSION', '10.2.0'),
        'skin' => env('HLS_VIDEO_PLAYER_SKIN', 'neutral'),
        'accent_color' => env('HLS_VIDEO_PLAYER_ACCENT_COLOR', '#ffc629'),
    ],
    'repositories' => [
        'hls_folder' => HlsFolderRepository::class
    ],
    'steps_encoder_token' => env("HLS_VIDEO_STEPS_ENCODER_TOKEN"),
    'local_server_password' => env("HLS_VIDEO_LOCAL_SERVER_PASSWORD"),
    'steps_encoder_urls' => [],
    'tenant_model' => null,
    'convert_quality_queue_name' => env("HLS_VIDEO_CONVERT_QUEUE", 'default'),

    // How many files are uploaded to R2 at the same time after a video is converted.
    'upload_concurrency' => (int) 5,

    // An encode that writes no new segment for this many minutes is taken as
    // frozen: ffmpeg is killed and the video fails right away instead of at the
    // 2-hour worker timeout. 0 turns the watchdog off.
    'encode_stall_minutes' => (int) env("HLS_ENCODE_STALL_MINUTES", 10),

    // Normalize variable/too-high frame rates inside the HLS encode instead of a
    // separate full re-encode first. Set to false to go back to the separate pass.
    'inline_fps_normalization' => (bool) env("HLS_VIDEO_INLINE_FPS_NORMALIZATION", true),

    // Sources above this frame rate are encoded at 30fps. 60 = keep 60fps videos
    // as they are; 30 = also bring 60fps recordings down to 30 (about half the encode time).
    'max_fps' => (int) env("HLS_VIDEO_MAX_FPS", 30),

    // Some uploads have an MP4 index that points at the wrong bytes: the thumbnail
    // looks fine but the encode fails with "Invalid NAL unit size". The index is
    // rebuilt from the data before encoding; anything it can't fix is left as is.
    'repair_broken_mp4_index' => (bool) env("HLS_VIDEO_REPAIR_BROKEN_MP4_INDEX", true),

    // Tenants that get a zip of the top quality after conversion. Everyone else
    // has their temp files removed as soon as the video is READY.
    'compress_tenant_ids' => array_map('intval', array_filter(explode(',', env("HLS_VIDEO_COMPRESS_TENANT_IDS", '11,42,48,5005')))),

    /*
    |--------------------------------------------------------------------------
    | Upload driver
    |--------------------------------------------------------------------------
    | "server" (default) -> legacy behaviour. The browser POSTs the whole file
    |                       to PHP, which stores it locally, extracts thumb and
    |                       duration, then streams it up to the remote disk.
    |
    | "direct"           -> the browser uploads straight to R2 using a signed
    |                       S3 multipart upload. The file never touches PHP.
    |                       Thumbnail and duration are supplied later by the
    |                       encoder node (see docs/DIRECT_UPLOAD.md).
    |
    | Nothing about the "server" path changes when this is left at its default,
    | so existing installations are unaffected.
    */
    'upload_driver' => env("HLS_VIDEO_UPLOAD_DRIVER", 'server'),

    'direct_upload' => [

        /*
        | Base URL for the five signing endpoints. Empty means "same origin as
        | the page", which is almost always what you want:
        |
        |   - the browser sends the session cookie, so route middleware such as
        |     auth: works normally
        |   - no CORS entry and no CSRF exemption are needed
        |   - the tenant resolves from the subdomain like every other request
        |
        | The separate upload host that `uploader_access_url` points at exists
        | because whole video files used to be POSTed to PHP. These calls are a
        | few hundred bytes of JSON, so they have no reason to leave the origin.
        */
        'base_url' => env("HLS_VIDEO_DIRECT_BASE_URL", ''),

        // Fixed size for every part except the last one. R2 requires all parts
        // to be equal in size, minimum 5 MiB, maximum 10,000 parts.
        'part_size' => (int) env("HLS_VIDEO_PART_SIZE", 32 * 1024 * 1024),

        // Hard ceiling enforced both in the browser and in /init.
        'max_file_size' => (int) env("HLS_VIDEO_MAX_FILE_SIZE", 1400 * 1024 * 1024),

        // Lifetime of each presigned UploadPart URL.
        'url_ttl_minutes' => (int) env("HLS_VIDEO_URL_TTL", 30),

        // Rate limit applied to the signing routes. The Laravel default of
        // 60/minute WILL break large uploads.
        'throttle' => env("HLS_VIDEO_UPLOAD_THROTTLE", '600,1'),

        // A pending upload older than this is probed with HeadObject: present
        // on R2 -> completed, absent -> left alone until abort_after_hours.
        'reconcile_after_minutes' => (int) env("HLS_VIDEO_RECONCILE_AFTER", 15),

        // A pending upload older than this is aborted and marked failed.
        'abort_after_hours' => (int) env("HLS_VIDEO_ABORT_AFTER", 24),

        // Optional authorization hook, called as fn($request, $folderId): bool
        // before a new upload is initialised. e.g. [Policy::class, 'canUpload']
        'authorize' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | MP4 exports (download a library video as MP4)
    |--------------------------------------------------------------------------
    | An export remuxes one HLS quality into an MP4 (no re-encode) and caches it.
    |
    | disk                 where the MP4s go. null = stream_disk. Files sit under
    |                      {media}/{video}/exports/{random}/, so DeleteHlsVideoFiles
    |                      removes them with the video, and the random part keeps
    |                      the path unguessable on a publicly served bucket.
    | ttl_days             how long a ready MP4 is kept; each new request for it
    |                      pushes this back. Run `hls-videos:prune-exports` daily.
    | queue                its own queue, so exports never delay encoding. Needs
    |                      a worker with ffmpeg and room for one video in temp_disk.
    | stale_after_minutes  a pending/processing export older than this is taken
    |                      as a dead worker and may be dispatched again.
    | middleware           MUST be the app's dashboard auth: the MP4 is not
    |                      encrypted.
    */
    'exports' => [
        'disk' => env('HLS_VIDEO_EXPORT_DISK'),
        'ttl_days' => (int) env('HLS_VIDEO_EXPORT_TTL_DAYS', 7),
        'url_ttl_minutes' => 60,
        'queue' => env('HLS_VIDEO_EXPORT_QUEUE', 'hls-video-exports'),
        'timeout' => 3600,
        'stale_after_minutes' => 120,
        'middleware' => ['web'],
    ],

    /*
    |--------------------------------------------------------------------------
    | CDN fallback (Cloudflare -> backup server)
    |--------------------------------------------------------------------------
    | Some networks in Egypt can't reach the Cloudflare stream domain
    | (storage_stream_domain). Before the video loads, the player tests both
    | CDNs and picks one for the whole page: Cloudflare, or backup_domain (our
    | nginx cache server, same paths). Nothing switches CDN while the video
    | plays. Every new video page runs the test again.
    |
    | backup_domain  empty = no fallback at all.
    |
    | report: every time the test picks the backup, the player POSTs it to
    | /hls/videos/cdn-switch, then it is sent from the queue as a signed webhook
    | to steps_monitoring.
    |   middleware   route middleware. Must NOT include CSRF/session (no web).
    |   user_guards  guards tried, in order, to find who was watching.
    */
    'cdn_fallback' => [
        'enabled' => (bool) env('HLS_VIDEO_CDN_FALLBACK', true),
        'backup_domain' => env('HLS_VIDEO_STREAM_BACKUP_URL', 'streamer.stepsio.com'),
        // Before playing, the page requests probe_path from both CDNs at once.
        // Cloudflare answers first: play from it. The backup answers first: Cloudflare
        // gets thumb_probe_timeout_ms more, then the video plays from the backup.
        // Any answer counts (even a 404): this tests the connection, not the file.
        // No answer from either within probe_max_ms: play from Cloudflare. 0 = off.
        'thumb_probe_timeout_ms' => (int) env('HLS_VIDEO_CDN_PROBE_MS', 2000),
        'probe_path' => env('HLS_VIDEO_CDN_PROBE_PATH', 'cdn-probe.gif'),
        'probe_max_ms' => (int) env('HLS_VIDEO_CDN_PROBE_MAX_MS', 8000),

        'report' => [
            'enabled' => (bool) env('HLS_VIDEO_CDN_REPORT', true),
            'middleware' => ['throttle:30,1'],
            'user_guards' => [],
            'webhook_url' => env('HLS_VIDEO_CDN_SWITCH_WEBHOOK_URL'),
            'webhook_secret' => env('HLS_VIDEO_CDN_SWITCH_WEBHOOK_SECRET'),
            'queue' => env('HLS_VIDEO_CDN_SWITCH_QUEUE', 'default'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Player debug logging (one student at a time)
    |--------------------------------------------------------------------------
    | `hls-videos:debug-player {student id} --hours=48` turns it on for one
    | viewer. Their player pages then post every event (player, network, CDN
    | switches, JS errors) to /hls/videos/player-log, written to the log channel
    | below (storage/logs/player-debug-YYYY-MM-DD.log by default).
    |   middleware  route middleware. No `web`: the WebView page has no session.
    |   redis       Redis connection that also keeps the events, shared by every
    |               web node behind the load balancer, so
    |               `hls-videos:player-log {student id}` shows them all from any
    |               node. null = log file only.
    */
    'player_debug' => [
        'enabled' => (bool) env('HLS_VIDEO_PLAYER_DEBUG', true),
        'log_channel' => 'hls-player-debug',
        'max_events' => 4000,
        'middleware' => ['throttle:120,1'],
        'redis' => env('HLS_VIDEO_PLAYER_DEBUG_REDIS', 'default'),
        'keep_days' => 14,
        'keep_events' => 50000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Key protection: who may read the playlists and secret.key
    |--------------------------------------------------------------------------
    | mode            off     = anyone, no tokens in the urls
    |                 log     = tokens in the urls, nobody refused, every request that
    |                           would be refused is counted (hls-videos:key-report)
    |                 enforce = 403 without a good token (default; "on" is the same)
    | page_token_ttl  minutes a player page can load playlists (?pt=)
    | key_token_ttl   minutes a secret.key url works (?kt=)
    | exchange        true  = the key is sent encrypted to the page that plays the video:
    |                         a url copied from it doesn't play anywhere else (default)
    |                 false = the tokens in the urls are enough
    | redis           connection holding the counters, null = don't count
    |
    | The app's stream route must call VideoKeyGuard, and give <x-hls-video> its
    | viewer ("s:{student id}" or "a:{admin id}").
    */
    'key_protection' => [
        'mode' => env('HLS_KEY_PROTECTION', 'enforce'),
        'page_token_ttl' => (int) env('HLS_KEY_PAGE_TTL_MINUTES', 360),
        'key_token_ttl' => (int) env('HLS_KEY_TOKEN_TTL_MINUTES', 10),
        'exchange' => env('HLS_KEY_EXCHANGE', true),
        'redis' => env('HLS_KEY_PROTECTION_REDIS', 'default'),
        'keep_days' => 14,
    ],

    /*
    |--------------------------------------------------------------------------
    | Video archive (R2 -> Hetzner Storage Box)
    |--------------------------------------------------------------------------
    | Runs where rclone is installed and configured (the archive worker), never on
    | a web server. Plan: base_backend docs/video-archive-plan.md.
    |
    | sources          rclone path of each bucket a video can play from, by
    |                  hls_videos.storage_bucket, e.g. "r2:steps".
    | test_target      rclone path that `hls-videos:unarchive --test` restores to.
    |                  Must be a separate bucket: R2 tokens can't be scoped to a prefix.
    | box.remote       rclone path of the archive root on the Storage Box.
    | box.ssh_*        used to run sha256sum on the box. Without ssh_host, every tar
    |                  is read back to verify it (slower).
    | delete_enabled   off = archive() keeps the segments on R2. Stays off until the
    |                  migration phase.
    */
    'archive' => [
        'rclone_binary' => env('HLS_ARCHIVE_RCLONE', 'rclone'),
        'rclone_config' => env('HLS_ARCHIVE_RCLONE_CONFIG'),
        'sources' => [
            'legacy' => env('HLS_ARCHIVE_SOURCE_LEGACY'),
        ],
        'test_target' => env('HLS_ARCHIVE_TEST_TARGET'),
        'box' => [
            'name' => env('HLS_ARCHIVE_BOX_NAME', 'default'),
            'remote' => env('HLS_ARCHIVE_BOX_REMOTE'),
            'ssh_host' => env('HLS_ARCHIVE_BOX_SSH_HOST'),
            'ssh_port' => (int) env('HLS_ARCHIVE_BOX_SSH_PORT', 23),
            'ssh_key' => env('HLS_ARCHIVE_BOX_SSH_KEY'),
            'ssh_base' => env('HLS_ARCHIVE_BOX_SSH_BASE'),
            'verify' => env('HLS_ARCHIVE_VERIFY', 'auto'),
        ],
        'work_dir' => env('HLS_ARCHIVE_WORK_DIR', storage_path('app/video-archive')),
        'r2_transfers' => (int) env('HLS_ARCHIVE_R2_TRANSFERS', 16),
        'process_timeout' => 7200,
        'keep_work' => false,
        'delete_enabled' => (bool) env('HLS_ARCHIVE_DELETE_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline download (one file per quality, no zip)
    |--------------------------------------------------------------------------
    | The app downloads one .ts made of a quality's segments from the download
    | Worker (steps-io/steps-download-worker), through two signed links: url
    | (Cloudflare) and backup_url (our server, nginx /dl/ -> the Worker).
    | Plan: base_backend docs/hls-offline-download-plan.md.
    |
    | secret           same value as the Worker's DOWNLOAD_URL_SECRET.
    | url_ttl_minutes  how long a link can start a download. A started one
    |                  keeps going; a resume after that needs a new link.
    */
    'offline_download' => [
        'enabled' => (bool) env('HLS_OFFLINE_DOWNLOAD', true),
        'url' => env('HLS_OFFLINE_DOWNLOAD_URL', 'https://dl.stepsio-stream.org'),
        'backup_url' => env('HLS_OFFLINE_DOWNLOAD_BACKUP_URL', 'https://streamer.stepsio.com/dl'),
        'secret' => env('HLS_OFFLINE_DOWNLOAD_SECRET'),
        'url_ttl_minutes' => (int) env('HLS_OFFLINE_DOWNLOAD_TTL', 60),
    ],

    /*
    | The dashboard's progress card while a video is processing (EncodeStatus).
    | Only the encode stage is real progress; the others fill by time, towards
    | the stage's end in about expected_seconds. Kept short on purpose: the bar
    | should move quickly at the start, so the wait for a server doesn't feel
    | slow. poll_seconds: how often the page asks for the latest percent.
    */
    'encode_progress' => [
        'poll_seconds' => (int) env('HLS_ENCODE_PROGRESS_POLL_SECONDS', 3),
        'expected_seconds' => [
            'queued' => (int) env('HLS_ENCODE_PROGRESS_QUEUED_SECONDS', 40),
            'download' => (int) env('HLS_ENCODE_PROGRESS_DOWNLOAD_SECONDS', 20),
            'analyze' => (int) env('HLS_ENCODE_PROGRESS_ANALYZE_SECONDS', 10),
            'upload' => (int) env('HLS_ENCODE_PROGRESS_UPLOAD_SECONDS', 30),
        ],
    ],

    'storages' => [
        'r2' => [
            'disk_name' => 'r2',
            'service' => R2StorageService::class
        ]
    ],
    'qualities' => [
        'original' => [
            'quality' => 'original',
            'convert_service' => Mp4ToService::class
        ]
    ]
];

