<?php

namespace HlsVideos\Tests\KeyProtection;

use HlsVideos\Models\HlsVideo;
use HlsVideos\Providers\HlsVideoServiceProvider;
use HlsVideos\Services\KeyAccessLog;
use HlsVideos\Services\VideoKeyGuard;
use HlsVideos\Services\VideoService;
use HlsVideos\Tests\Archive\TempDirs;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;

/** A tenant with two videos, and the app's stream route in front of them. */
abstract class KeyProtectionTestCase extends TestCase
{
    use TempDirs;

    protected const VIDEO = '774cb7fd-5b87-41d9-919c-c093a3d9b41b';
    protected const OTHER = '11111111-5b87-41d9-919c-c093a3d9b41b';
    protected const KEY = '0123456789abcdef';

    protected FakeRedis $redis;

    /** @var callable|null the app's "who is this account" check */
    protected $account = null;

    protected function getPackageProviders($app)
    {
        return [HlsVideoServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $root = $this->tempDir();
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('filesystems.disks.stream_test', ['driver' => 'local', 'root' => $root]);
        $app['config']->set('hls-videos.stream_disk', 'stream_test');
        $app['config']->set('hls-videos.storage_stream_domain', 'cdn.example.test');
        $app['config']->set('hls-videos.cdn_fallback.backup_domain', 'backup.example.test');
        $app['config']->set('hls-videos.access_route_stream', 'stream');
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
        $app->instance('currentTenant', (object) ['id' => 3, 'media_folder' => 'acme', 'subdomain' => 'acme']);

        foreach ([self::VIDEO, self::OTHER] as $id) {
            @mkdir("$root/acme/$id/720", 0777, true);
            file_put_contents("$root/acme/$id/index.m3u8", "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1,RESOLUTION=1280x720\nhttp://localhost/api/vd/$id/stream/720/vd.m3u8\n");
            file_put_contents("$root/acme/$id/720/vd.m3u8", "#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"https://old.test/api/vd/$id/stream/720/secret.key\",IV=0x1\n#EXTINF:10,\nindex-720-1-0-000.ts\n#EXT-X-ENDLIST\n");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = new FakeRedis;
        Redis::shouldReceive('connection')->andReturn($this->redis);

        // What the app's stream route does.
        Route::get('api/vd/{id}/stream/{quality?}/{file?}', function (Request $request, $id, $quality = null, $file = null) {
            if ($file === 'secret.key') {
                $access = VideoKeyGuard::checkKey($request, $id, $this->account);

                return VideoService::keyResponse($this->video($id), $access);
            }

            return VideoService::getStreamFileContent($id, $quality, $file, access: VideoKeyGuard::checkPlaylist($request, $id, $this->account));
        })->name('stream');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function mode(string $mode): void
    {
        config(['hls-videos.key_protection.mode' => $mode]);
    }

    protected function quality(string $id): string
    {
        return "http://localhost/api/vd/$id/stream/720/vd.m3u8";
    }

    protected function key(string $id): string
    {
        return "http://localhost/api/vd/$id/stream/720/secret.key";
    }

    protected function lastLine(string $playlist): string
    {
        return trim(array_slice(explode("\n", trim($playlist)), -1)[0]);
    }

    /** The key url a player ends up with, starting from the master url. */
    protected function walkToKey(string $master, array $headers = []): string
    {
        $quality = $this->lastLine($this->get($master, $headers)->assertOk()->getContent());
        $this->assertStringContainsString('vd.m3u8?', $quality);
        preg_match('/URI="([^"]+)"/', $this->get($quality, $headers)->assertOk()->getContent(), $m);

        return substr($quality, 0, strpos($quality, 'vd.m3u8')).$m[1];
    }

    protected function counted(): array
    {
        $counts = [];
        foreach (KeyAccessLog::counts([now()->format('Ymd')]) as $r) {
            $counts[$r['target']][$r['outcome']] = ($counts[$r['target']][$r['outcome']] ?? 0) + $r['count'];
        }

        return $counts;
    }

    protected function video(string $id): HlsVideo
    {
        return (new HlsVideo)->forceFill(['id' => $id, 'status' => HlsVideo::READY, 'stream_data' => ['duration' => 60, 'hls_key' => base64_encode(self::KEY), 'hls_key_id' => 'kid']]);
    }
}

class FakeRedis
{
    public array $data = [];
    public bool $fails = false;

    public function pipeline(callable $callback)
    {
        if ($this->fails) {
            throw new \RuntimeException('redis is down');
        }
        $callback($this);
    }

    public function hincrby($key, $field, $by)
    {
        $this->data[$key][$field] = ($this->data[$key][$field] ?? 0) + $by;
    }

    public function zincrby($key, $by, $member)
    {
        $this->hincrby($key, $member, $by);
    }

    public function lpush($key, $value)
    {
        $this->data[$key] = array_merge([$value], $this->data[$key] ?? []);
    }

    public function ltrim($key, $start, $stop)
    {
        $this->data[$key] = array_slice($this->data[$key], $start, $stop - $start + 1);
    }

    public function expire($key, $seconds)
    {
    }

    public function hgetall($key)
    {
        return $this->data[$key] ?? [];
    }

    public function zrevrange($key, $start, $stop, $options)
    {
        $set = $this->data[$key] ?? [];
        arsort($set);

        return $set;
    }

    public function lrange($key, $start, $stop)
    {
        return $this->data[$key] ?? [];
    }
}
