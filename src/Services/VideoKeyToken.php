<?php

namespace HlsVideos\Services;

/**
 * Signed tokens that let a player read a video's playlists and key
 * (hls-videos.key_protection). Nothing is stored: the token itself says which
 * tenant, video and viewer it is for, and until when.
 *
 *   PAGE       ?pt=  on the playlist urls, made when the player page opens. Hours.
 *   KEY        ?kt=  on secret.key, made new each time a quality playlist is read. Minutes.
 *   DASHBOARD  ?at=  on the dashboard's player page, for any video of the tenant. Hours.
 *
 * A viewer is "s:{student id}" or "a:{admin id}".
 *
 * PAGE and KEY tokens also name the session, which says how the key is sent:
 *
 *   random id  one opened player page. The key needs that page's secret (secret(),
 *              VideoKeyExchange), which is in the page's script and in no url.
 *   NATIVE     a player that can't run our script: the app's player, iOS without MSE.
 *   null       no exchange (hls-videos.key_protection.exchange is off): the token is enough.
 */
class VideoKeyToken
{
    public const PAGE = 'p';
    public const KEY = 'k';
    public const DASHBOARD = 'd';

    /** The video of a token that is good for every video of the tenant. */
    public const ANY_VIDEO = '*';

    public const NATIVE = 'n';

    // Why a token was refused.
    public const MISSING = 'missing';
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    public const OTHER_VIDEO = 'other_video';

    public static function make(string $type, string $videoId, string $viewer, int $minutes, ?string $session = null): string
    {
        return static::makeUntil(now()->getTimestamp() + 60 * $minutes, $type, $videoId, $viewer, $session);
    }

    /** @param  int  $expires  unix time */
    public static function makeUntil(int $expires, string $type, string $videoId, string $viewer, ?string $session = null): string
    {
        $data = [$type, static::tenantId(), $videoId, $viewer, $expires];
        if ($session !== null) {
            $data[] = $session;
        }
        $payload = static::encode(json_encode($data));

        return $payload.'.'.static::sign($payload);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2?: ?string, 3?: int}
     *         [viewer, null, session, expires] when the token is good, [null, reason] when it is not
     */
    public static function verify($token, string $type, string $videoId): array
    {
        if (! is_string($token) || $token === '') {
            return [null, self::MISSING];
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || ! hash_equals(static::sign($parts[0]), $parts[1])) {
            return [null, self::INVALID];
        }

        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
        if (! is_array($data) || ! in_array(count($data), [5, 6], true)) {
            return [null, self::INVALID];
        }

        [$tokenType, $tenant, $video, $viewer, $expires] = $data;
        if ($tokenType !== $type || $tenant !== static::tenantId()) {
            return [null, self::INVALID];
        }
        if ($video !== $videoId) {
            return [null, self::OTHER_VIDEO];
        }
        if ($expires < now()->getTimestamp()) {
            return [null, self::EXPIRED];
        }

        return [$viewer, null, $data[5] ?? null, $expires];
    }

    public static function newSession(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** The secret of one player page, worked out again on every request instead of stored. */
    public static function secret(string $videoId, string $session): string
    {
        return static::sign(implode('|', ['secret', static::tenantId(), $videoId, $session]));
    }

    public static function tenantId(): string
    {
        $tenant = app()->bound('currentTenant') ? app('currentTenant') : null;

        return (string) ($tenant->id ?? $tenant->media_folder ?? 'none');
    }

    private static function sign(string $payload): string
    {
        return static::encode(hash_hmac('sha256', $payload, 'hls-key-protection|'.config('app.key'), true));
    }

    /** base64url */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
