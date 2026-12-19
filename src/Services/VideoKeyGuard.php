<?php

namespace HlsVideos\Services;

use Illuminate\Http\Request;

/**
 * Who may read a video's playlists and key (hls-videos.key_protection.mode):
 *
 *   off      as before: anyone, and the urls carry no tokens
 *   log      the urls carry tokens, anyone still gets in, and every request that
 *            would be refused is counted (hls-videos:key-report)
 *   enforce  a request without a good token gets a 403 (the default; "on" means this too)
 *
 * Pages opened while it was off have no token: "log" first moves them over quietly.
 *
 * The app calls one of the check methods in its stream route, then passes the
 * result to VideoService::getStreamFileContent. The segments aren't checked:
 * they are public on the CDN, and useless without the key.
 */
class VideoKeyGuard
{
    public const OFF = 'off';
    public const LOG = 'log';
    public const ENFORCE = 'enforce';

    public static function mode(): string
    {
        $mode = config('hls-videos.key_protection.mode');
        $mode = is_string($mode) ? strtolower(trim($mode)) : $mode;

        if ($mode === self::OFF || $mode === false || $mode === '0') {
            return self::OFF;
        }

        // Anything else, a typo included, must not leave the keys open.
        return $mode === self::LOG ? self::LOG : self::ENFORCE;
    }

    public static function isOn(): bool
    {
        return static::mode() !== self::OFF;
    }

    /** The stream url of a video for this viewer: the master playlist, or one quality's. */
    public static function streamUrl(string $videoId, ?string $viewer, ?string $quality = null, ?string $file = null): string
    {
        $url = route(config('hls-videos.access_route_stream'), array_values(array_filter([$videoId, $quality, $file], fn ($part) => $part !== null)));
        $token = static::pageToken($videoId, $viewer);

        return $token === null ? $url : static::withQuery($url, 'pt', $token);
    }

    public static function pageToken(string $videoId, ?string $viewer): ?string
    {
        return static::token(VideoKeyToken::PAGE, $videoId, $viewer, 'page_token_ttl', 360);
    }

    public static function keyToken(string $videoId, ?string $viewer): ?string
    {
        return static::token(VideoKeyToken::KEY, $videoId, $viewer, 'key_token_ttl', 10);
    }

    /** ?at= for the dashboard's player page. It opens every video of the tenant, so only give it to an admin. */
    public static function dashboardToken(?string $viewer): ?string
    {
        return static::token(VideoKeyToken::DASHBOARD, VideoKeyToken::ANY_VIDEO, $viewer, 'page_token_ttl', 360);
    }

    /**
     * A playlist request (?pt=). $fallback names the viewer some other way (the
     * student's Authorization header) when the token is missing or not good.
     */
    public static function checkPlaylist(Request $request, string $videoId, ?callable $fallback = null): VideoAccess
    {
        $token = $request->query('pt');
        $viewer = static::check($request, 'playlist', VideoKeyToken::PAGE, $token, $videoId, $videoId, $fallback, $byToken);

        // The same token goes on to the quality playlists. A new one here would
        // let a copied url renew itself forever.
        return new VideoAccess($viewer, $byToken ? $token : ($viewer === null ? null : static::pageToken($videoId, $viewer)));
    }

    /** A secret.key request (?kt=). */
    public static function checkKey(Request $request, string $videoId, ?callable $fallback = null): VideoAccess
    {
        return new VideoAccess(static::check($request, 'key', VideoKeyToken::KEY, $request->query('kt'), $videoId, $videoId, $fallback));
    }

    /** The dashboard's player page (?at=). $fallback: the admin's session, when the page is on the dashboard's domain. */
    public static function checkDashboardPage(Request $request, string $videoId, ?callable $fallback = null): VideoAccess
    {
        return new VideoAccess(static::check($request, 'dashboard', VideoKeyToken::DASHBOARD, $request->query('at'), VideoKeyToken::ANY_VIDEO, $videoId, $fallback));
    }

    public static function withQuery(string $url, string $name, string $value): string
    {
        return $url.(strpos($url, '?') === false ? '?' : '&').$name.'='.rawurlencode($value);
    }

    /** The viewer, or null for a request that only got in because the mode isn't "enforce". */
    private static function check(Request $request, string $target, string $type, $token, string $tokenVideo, string $videoId, ?callable $fallback = null, ?bool &$byToken = null): ?string
    {
        $byToken = false;
        if (! static::isOn()) {
            return null;
        }

        [$viewer, $refusal] = VideoKeyToken::verify($token, $type, $tokenVideo);
        $byToken = $viewer !== null;
        if (! $byToken && $fallback) {
            $viewer = static::fallbackViewer($fallback);
        }

        $outcome = $byToken ? 'token' : ($viewer !== null ? 'account' : $refusal);
        KeyAccessLog::record($request, $target, $outcome, $viewer, $videoId);

        if ($viewer === null && static::mode() === self::ENFORCE) {
            abort(403);
        }

        return $viewer;
    }

    /** While only logging, a failure here must not stop the video. */
    private static function fallbackViewer(callable $fallback): ?string
    {
        try {
            return $fallback();
        } catch (\Throwable $e) {
            if (static::mode() === self::ENFORCE) {
                throw $e;
            }
            report($e);

            return null;
        }
    }

    private static function token(string $type, string $videoId, ?string $viewer, string $ttlKey, int $defaultTtl): ?string
    {
        if (! static::isOn() || $viewer === null || $viewer === '') {
            return null;
        }

        return VideoKeyToken::make($type, $videoId, $viewer, (int) config("hls-videos.key_protection.{$ttlKey}", $defaultTtl));
    }
}
