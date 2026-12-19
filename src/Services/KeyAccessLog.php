<?php

namespace HlsVideos\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Counts what VideoKeyGuard decided, per day, in Redis, where every web node
 * writes. Read with hls-videos:key-report. Never gets in the way of playback.
 *
 *   hls-key-access:{day}   hash  tenant|target|outcome|player => requests
 *   hls-key-viewers:{day}  zset  tenant|viewer => keys asked for
 *   hls-key-refused:{day}  list  the last refused requests (JSON)
 */
class KeyAccessLog
{
    private const KEEP_REFUSED = 2000;

    /** Outcomes that let the viewer in; any other is the reason of a refusal. */
    public const ALLOWED = ['token', 'account'];

    public static function record(Request $request, string $target, string $outcome, ?string $viewer, string $videoId): void
    {
        $connection = config('hls-videos.key_protection.redis');
        if (! $connection) {
            return;
        }

        try {
            $day = now()->format('Ymd');
            $tenant = VideoKeyToken::tenantId();
            $player = static::player((string) $request->userAgent());
            $keep = 86400 * (int) config('hls-videos.key_protection.keep_days', 14);

            Redis::connection($connection)->pipeline(function ($redis) use ($request, $target, $outcome, $viewer, $videoId, $day, $tenant, $player, $keep) {
                $redis->hincrby("hls-key-access:{$day}", "{$tenant}|{$target}|{$outcome}|{$player}", 1);
                $redis->expire("hls-key-access:{$day}", $keep);

                if ($target === 'key' && $viewer !== null) {
                    $redis->zincrby("hls-key-viewers:{$day}", 1, "{$tenant}|{$viewer}");
                    $redis->expire("hls-key-viewers:{$day}", $keep);
                }

                if (! in_array($outcome, self::ALLOWED, true)) {
                    $redis->lpush("hls-key-refused:{$day}", json_encode([
                        'at' => now()->format('Y-m-d H:i:s'),
                        'tenant' => $tenant,
                        'target' => $target,
                        'reason' => $outcome,
                        'video' => $videoId,
                        'ip' => $request->ip(),
                        'auth' => $request->hasHeader('Authorization'),
                        'ua' => Str::limit((string) $request->userAgent(), 200, ''),
                    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                    $redis->ltrim("hls-key-refused:{$day}", 0, self::KEEP_REFUSED - 1);
                    $redis->expire("hls-key-refused:{$day}", $keep);
                }
            });
        } catch (\Throwable $e) {
            \Log::warning('Could not record a video key request: '.$e->getMessage());
        }
    }

    /** @return array<int, array{tenant: string, target: string, outcome: string, player: string, count: int}> */
    public static function counts(array $days): array
    {
        $totals = [];
        foreach ($days as $day) {
            foreach ((array) static::redis()->hgetall("hls-key-access:{$day}") as $field => $count) {
                $totals[$field] = ($totals[$field] ?? 0) + (int) $count;
            }
        }

        $rows = [];
        foreach ($totals as $field => $count) {
            [$tenant, $target, $outcome, $player] = explode('|', $field, 4);
            $rows[] = compact('tenant', 'target', 'outcome', 'player', 'count');
        }

        return $rows;
    }

    /** @return array<string, int> "tenant|viewer" => the most keys asked for in one day, highest first */
    public static function topViewers(array $days, int $limit): array
    {
        $most = [];
        foreach ($days as $day) {
            foreach ((array) static::redis()->zrevrange("hls-key-viewers:{$day}", 0, 999, ['withscores' => true]) as $member => $count) {
                $most[$member] = max($most[$member] ?? 0, (int) $count);
            }
        }
        arsort($most);

        return array_slice($most, 0, $limit, true);
    }

    /** The last refused requests, newest first. */
    public static function refused(array $days): array
    {
        $rows = [];
        foreach ($days as $day) {
            foreach ((array) static::redis()->lrange("hls-key-refused:{$day}", 0, -1) as $row) {
                $rows[] = json_decode($row, true);
            }
        }

        return array_values(array_filter($rows));
    }

    /** What kind of player or tool asked, from the user agent. A short fixed list, so the counters stay few. */
    public static function player(string $userAgent): string
    {
        $patterns = [
            'tool' => '/curl|wget|python|yt-dlp|youtube-dl|ffmpeg|Lavf|VLC|aria2|\bIDM\b|Go-http/i',
            'ios-native' => '/AppleCoreMedia/i',
            'android-native' => '/ExoPlayer|Media3|stagefright|okhttp|Dalvik/i',
            'app-http' => '/Dart|CFNetwork/i',
            'desktop-app' => '/Electron/i',
            'android-webview' => '/; wv\)/i',
            'ios-webview' => '/(iPhone|iPad|iPod)(?!.*Safari)/i',
            'browser' => '/Mozilla/i',
        ];
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }

        return 'other';
    }

    private static function redis()
    {
        return Redis::connection(config('hls-videos.key_protection.redis') ?: 'default');
    }
}
