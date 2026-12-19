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
 * With key_protection.exchange on (the default), a url copied out of the player page
 * is no use on its own: the key is only sent to the page's script (VideoKeyExchange),
 * or to a native player (VideoKeyToken::NATIVE), and nothing opens as a browser tab.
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

    // Why a request with a good token was refused (exchange on).
    public const OPENED = 'opened';             // as a page of its own: a browser tab, an iframe
    public const NO_EXCHANGE = 'no_exchange';   // not by the player page the url was made for
    public const WRONG_PLAYER = 'wrong_player'; // a native player's url, in a browser or a download tool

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

    /** Whether the key is encrypted for the page that asks (VideoKeyExchange). */
    public static function exchangeIsOn(): bool
    {
        $setting = config('hls-videos.key_protection.exchange', true);
        $setting = is_string($setting) ? strtolower(trim($setting)) : $setting;

        return static::isOn() && ! in_array($setting, [false, 0, '0', 'off', 'false'], true);
    }

    /**
     * The stream url of a video for this viewer, for a native player (the app's):
     * the master playlist, or one quality's. Our player page uses playerPage().
     */
    public static function streamUrl(string $videoId, ?string $viewer, ?string $quality = null, ?string $file = null): string
    {
        return static::urlWithToken(static::pageToken($videoId, $viewer), $videoId, $quality, $file);
    }

    /**
     * For one opening of the player page.
     *
     * @return array{0: string, 1: ?string} [stream url, secret for the page's script (null = no exchange)]
     */
    public static function playerPage(string $videoId, ?string $viewer): array
    {
        $session = static::exchangeIsOn() ? VideoKeyToken::newSession() : null;
        $token = static::pageToken($videoId, $viewer, $session);

        return [
            static::urlWithToken($token, $videoId),
            $token !== null && $session !== null ? VideoKeyToken::secret($videoId, $session) : null,
        ];
    }

    /** $session: null = a native player's. */
    public static function pageToken(string $videoId, ?string $viewer, ?string $session = null): ?string
    {
        return static::token(VideoKeyToken::PAGE, $videoId, $viewer, 'page_token_ttl', 360, $session ?? static::nativeSession());
    }

    /** $session: of the token that opened the playlist (VideoAccess::$session). */
    public static function keyToken(string $videoId, ?string $viewer, ?string $session = null): ?string
    {
        return static::token(VideoKeyToken::KEY, $videoId, $viewer, 'key_token_ttl', 10, $session);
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
        $rule = fn ($session) => static::isOpenedAlone($request, $session) ? self::OPENED : null;
        $access = static::check($request, 'playlist', VideoKeyToken::PAGE, $token, $videoId, $videoId, $fallback, $rule, $expires);

        if ($access->viewer === null) {
            return $access;
        }
        if ($expires === null) {
            $access->pageToken = static::pageToken($videoId, $access->viewer);

            return $access;
        }

        // The quality playlists get the same token, or one with the same end. A longer
        // one here would let a copied url renew itself forever.
        $access->pageToken = $token;
        if (static::isPageSession($access->session) && VideoKeyExchange::hasSecret($request, VideoKeyToken::secret($videoId, $access->session))) {
            // The page has to use the browser's own HLS player.
            $access->session = VideoKeyToken::NATIVE;
            $access->pageToken = VideoKeyToken::makeUntil($expires, VideoKeyToken::PAGE, $videoId, $access->viewer, $access->session);
        }

        return $access;
    }

    /** A secret.key request (?kt=). Give the result to VideoService::keyResponse, which encrypts the key for the player. */
    public static function checkKey(Request $request, string $videoId, ?callable $fallback = null): VideoAccess
    {
        $rule = fn ($session) => static::keyRefusal($request, $videoId, $session);
        $access = static::check($request, 'key', VideoKeyToken::KEY, $request->query('kt'), $videoId, $videoId, $fallback, $rule);
        // Also when it got in some other way: the page's script is waiting for an encrypted key.
        $access->clientKey = VideoKeyExchange::clientKey($request);

        return $access;
    }

    /** The dashboard's player page (?at=). $fallback: the admin's session, when the page is on the dashboard's domain. */
    public static function checkDashboardPage(Request $request, string $videoId, ?callable $fallback = null): VideoAccess
    {
        return static::check($request, 'dashboard', VideoKeyToken::DASHBOARD, $request->query('at'), VideoKeyToken::ANY_VIDEO, $videoId, $fallback);
    }

    public static function withQuery(string $url, string $name, string $value): string
    {
        return $url.(strpos($url, '?') === false ? '?' : '&').$name.'='.rawurlencode($value);
    }

    /**
     * The viewer is null for a request that only got in because the mode isn't "enforce".
     *
     * @param  callable|null  $rule     gets the session of a good token, returns why to refuse it anyway, or null
     * @param  int|null       $expires  set when the token was accepted
     */
    private static function check(Request $request, string $target, string $type, $token, string $tokenVideo, string $videoId, ?callable $fallback = null, ?callable $rule = null, ?int &$expires = null): VideoAccess
    {
        $expires = null;
        if (! static::isOn()) {
            return new VideoAccess;
        }

        [$viewer, $refusal, $session, $tokenExpires] = VideoKeyToken::verify($token, $type, $tokenVideo) + [2 => null, 3 => null];
        // A token without a session is from before the exchange was switched on.
        if ($viewer !== null && $session !== null && $rule && static::exchangeIsOn() && ($refusal = $rule($session)) !== null) {
            $viewer = null;
        }

        if ($viewer !== null) {
            $outcome = 'token';
            $expires = $tokenExpires;
        } else {
            $viewer = $fallback ? static::fallbackViewer($fallback) : null;
            $outcome = $viewer !== null ? 'account' : $refusal;
            $session = static::nativeSession();
        }
        KeyAccessLog::record($request, $target, $outcome, $viewer, $videoId);

        if ($viewer === null && static::mode() === self::ENFORCE) {
            abort(403);
        }

        return new VideoAccess($viewer, null, $session);
    }

    private static function keyRefusal(Request $request, string $videoId, string $session): ?string
    {
        if (static::isOpenedAlone($request, $session)) {
            return self::OPENED;
        }
        if (! static::isPageSession($session)) {
            return static::isBrowserOrTool($request) ? self::WRONG_PLAYER : null;
        }

        $secret = VideoKeyToken::secret($videoId, $session);

        return VideoKeyExchange::isSigned($request, $secret) || VideoKeyExchange::hasSecret($request, $secret) ? null : self::NO_EXCHANGE;
    }

    /** True for one opened player page, false for a native player. */
    private static function isPageSession(?string $session): bool
    {
        return $session !== null && $session !== VideoKeyToken::NATIVE;
    }

    /**
     * Opened as a document instead of being loaded by a player. An app may open a
     * native url in a WebView, so there only a browser is refused.
     */
    private static function isOpenedAlone(Request $request, string $session): bool
    {
        return in_array($request->header('Sec-Fetch-Dest'), ['document', 'iframe', 'frame', 'embed', 'object'], true)
            && (static::isPageSession($session) || static::isBrowserOrTool($request));
    }

    private static function isBrowserOrTool(Request $request): bool
    {
        return in_array(KeyAccessLog::player((string) $request->userAgent()), ['browser', 'desktop-app', 'tool'], true);
    }

    private static function nativeSession(): ?string
    {
        return static::exchangeIsOn() ? VideoKeyToken::NATIVE : null;
    }

    private static function urlWithToken(?string $token, string $videoId, ?string $quality = null, ?string $file = null): string
    {
        $url = route(config('hls-videos.access_route_stream'), array_values(array_filter([$videoId, $quality, $file], fn ($part) => $part !== null)));

        return $token === null ? $url : static::withQuery($url, 'pt', $token);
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

    private static function token(string $type, string $videoId, ?string $viewer, string $ttlKey, int $defaultTtl, ?string $session = null): ?string
    {
        if (! static::isOn() || $viewer === null || $viewer === '') {
            return null;
        }

        return VideoKeyToken::make($type, $videoId, $viewer, (int) config("hls-videos.key_protection.{$ttlKey}", $defaultTtl), $session);
    }
}
