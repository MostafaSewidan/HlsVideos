<?php

namespace HlsVideos\Services;

use Illuminate\Http\Request;

/**
 * Sends a video key encrypted for one player page (hls-videos.key_protection.exchange).
 *
 *   player  makes a P-256 key pair per key request and sends the public half, signed
 *           with the page's secret:  ?ck={public key}&cp={HMAC(page secret, ck)}
 *   server  answers with its own one-time public key and the video key, AES-256-GCM
 *           encrypted with what the two pairs share (ECDH, HKDF-SHA256):
 *           public key (65) | iv (12) | encrypted key (16) | tag (16)
 *
 * A player that can't do this (no crypto.subtle, or the browser's own HLS player)
 * sends the page's secret itself: ?cs={page secret}, and gets the plain key.
 *
 * The browser side is components/_key-exchange.blade.php: change both together.
 */
class VideoKeyExchange
{
    private const CURVE = 'prime256v1';

    /** Size of a P-256 public key as browsers export it ("raw"): 0x04, x, y. */
    private const PUBLIC_KEY_BYTES = 65;

    /** What comes before those bytes in a DER public key. */
    private const DER_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private const INFO = 'hls-video-key';

    /** The player's public key from ?ck=, or null when there is none to use. */
    public static function clientKey(Request $request): ?string
    {
        $value = $request->query('ck');
        $key = is_string($value) ? base64_decode(strtr($value, '-_', '+/'), true) : false;

        return $key !== false && strlen($key) === self::PUBLIC_KEY_BYTES && $key[0] === "\x04" ? $key : null;
    }

    /** Whether ?ck= comes from the page that holds this secret. */
    public static function isSigned(Request $request, string $pageSecret): bool
    {
        $proof = $request->query('cp');

        return is_string($proof)
            && static::clientKey($request) !== null
            && hash_equals(VideoKeyToken::encode(hash_hmac('sha256', $request->query('ck'), $pageSecret, true)), $proof);
    }

    /** Whether ?cs= is this secret. */
    public static function hasSecret(Request $request, string $pageSecret): bool
    {
        $secret = $request->query('cs');

        return is_string($secret) && hash_equals($pageSecret, $secret);
    }

    /** The key, readable only with the private half of $clientKey. */
    public static function encryptFor(string $clientKey, string $key): string
    {
        $peer = openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin(self::DER_PREFIX).$clientKey)."\n-----END PUBLIC KEY-----"
        );
        $own = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => self::CURVE]);
        $shared = $peer && $own ? openssl_pkey_derive($peer, $own) : false;
        if ($shared === false) {
            throw new \RuntimeException('ECDH failed: '.openssl_error_string());
        }

        $point = openssl_pkey_get_details($own)['ec'];
        $ownPublic = "\x04".str_pad($point['x'], 32, "\0", STR_PAD_LEFT).str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $secret = hash_hkdf('sha256', $shared, 32, self::INFO, $clientKey.$ownPublic);
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt($key, 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, $iv, $tag);

        return $ownPublic.$iv.$encrypted.$tag;
    }
}
