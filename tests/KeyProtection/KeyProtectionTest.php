<?php

namespace HlsVideos\Tests\KeyProtection;

use HlsVideos\Models\HlsVideo;
use HlsVideos\Providers\HlsVideoServiceProvider;
use HlsVideos\Services\KeyAccessLog;
use HlsVideos\Services\VideoKeyGuard;
use HlsVideos\Services\VideoKeyToken;
use HlsVideos\Services\VideoService;
use HlsVideos\Tests\Archive\TempDirs;
use HlsVideos\Transformers\FolderVideoResource;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;

/** Walks the urls the way a player does: master playlist -> quality playlist -> key. */
class KeyProtectionTest extends TestCase
{
    use TempDirs;

    private const VIDEO = '774cb7fd-5b87-41d9-919c-c093a3d9b41b';
    private const OTHER = '11111111-5b87-41d9-919c-c093a3d9b41b';
    private const KEY = '0123456789abcdef';

    private FakeRedis $redis;

    /** @var callable|null the app's "who is this account" check */
    private $account = null;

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
                VideoKeyGuard::checkKey($request, $id, $this->account);

                return VideoService::keyResponse($this->video($id));
            }

            return VideoService::getStreamFileContent($id, $quality, $file, access: VideoKeyGuard::checkPlaylist($request, $id, $this->account));
        })->name('stream');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_on_unless_switched_off(): void
    {
        $this->assertSame('enforce', VideoKeyGuard::mode());
        foreach (['on' => 'enforce', 'enforce' => 'enforce', 'enfroce' => 'enforce', '' => 'enforce', 'Log' => 'log', 'OFF' => 'off', '0' => 'off'] as $value => $mode) {
            config(['hls-videos.key_protection.mode' => (string) $value]);
            $this->assertSame($mode, VideoKeyGuard::mode(), "'$value'");
        }
        // What env() makes of true / false / null.
        foreach ([[true, 'enforce'], [null, 'enforce'], [false, 'off']] as [$value, $mode]) {
            config(['hls-videos.key_protection.mode' => $value]);
            $this->assertSame($mode, VideoKeyGuard::mode(), var_export($value, true));
        }
    }

    public function test_off_changes_nothing(): void
    {
        $this->mode('off');
        $url = VideoKeyGuard::streamUrl(self::VIDEO, 's:7');

        $this->assertSame('http://localhost/api/vd/'.self::VIDEO.'/stream', $url);
        $this->assertStringNotContainsString('pt=', $this->get($url)->assertOk()->getContent());
        $this->assertStringContainsString('URI="secret.key"', $this->get($this->quality(self::VIDEO))->assertOk()->getContent());
        $this->assertSame(self::KEY, $this->get($this->key(self::VIDEO))->assertOk()->getContent());
        $this->assertSame([], $this->redis->data);
    }

    /** @dataProvider onModes */
    public function test_a_player_opened_by_a_viewer_reaches_the_key(string $mode): void
    {
        $this->mode($mode);

        $this->assertSame(self::KEY, $this->get($this->walkToKey(VideoKeyGuard::streamUrl(self::VIDEO, 's:7')))->assertOk()->getContent());
        $this->assertSame(['playlist' => ['token' => 2], 'key' => ['token' => 1]], $this->counted());
        $this->assertSame(['3|s:7' => 1], KeyAccessLog::topViewers([now()->format('Ymd')], 5));
    }

    public function onModes(): array
    {
        return [['log'], ['enforce']];
    }

    public function test_the_tokens_survive_the_backup_cdn(): void
    {
        $this->mode('enforce');
        $master = $this->get(VideoKeyGuard::streamUrl(self::VIDEO, 's:7').'&cdn=backup')->assertOk()->getContent();

        $this->assertStringContainsString('vd.m3u8?cdn=backup&pt=', $master);
        $quality = $this->get($this->lastLine($master))->assertOk()->getContent();
        $this->assertStringContainsString('https://backup.example.test/acme/'.self::VIDEO.'/720/index-', $quality);
        $this->assertStringContainsString('URI="secret.key?kt=', $quality);
    }

    public function test_enforce_refuses_every_url_without_a_token(): void
    {
        $this->mode('enforce');

        $this->get('api/vd/'.self::VIDEO.'/stream')->assertStatus(403);
        $this->get($this->quality(self::VIDEO))->assertStatus(403);
        $this->get($this->key(self::VIDEO))->assertStatus(403);
        $this->assertSame(['playlist' => ['missing' => 2], 'key' => ['missing' => 1]], $this->counted());
    }

    public function test_log_lets_the_same_requests_in_and_counts_them(): void
    {
        $this->mode('log');

        $this->get('api/vd/'.self::VIDEO.'/stream')->assertOk();
        $this->get($this->key(self::VIDEO), ['User-Agent' => 'yt-dlp/2026'])->assertOk();

        $this->assertSame(['playlist' => ['missing' => 1], 'key' => ['missing' => 1]], $this->counted());
        $this->assertSame('yt-dlp/2026', KeyAccessLog::refused([now()->format('Ymd')])[0]['ua']);
    }

    public function test_a_copied_key_url_dies_in_minutes_and_a_copied_playlist_url_after_the_page_ttl(): void
    {
        $this->mode('enforce');
        $master = VideoKeyGuard::streamUrl(self::VIDEO, 's:7');
        $key = $this->walkToKey($master);

        Carbon::setTestNow(now()->addMinutes(11));
        $this->get($key)->assertStatus(403);
        // The page is still open: reading the playlist again gives a new key url.
        $this->get($this->walkToKey($master))->assertOk();

        Carbon::setTestNow(now()->addMinutes(350));
        $this->get($master)->assertStatus(403);
    }

    public function test_reading_the_playlists_does_not_extend_the_page_token(): void
    {
        $this->mode('enforce');
        $master = VideoKeyGuard::streamUrl(self::VIDEO, 's:7');

        Carbon::setTestNow(now()->addMinutes(350));
        $quality = $this->lastLine($this->get($master)->assertOk()->getContent());

        Carbon::setTestNow(now()->addMinutes(20));
        $this->get($quality)->assertStatus(403);
    }

    public function test_a_token_opens_only_its_own_video_tenant_and_kind(): void
    {
        $this->mode('enforce');
        $page = VideoKeyGuard::pageToken(self::VIDEO, 's:7');
        $key = VideoKeyGuard::keyToken(self::VIDEO, 's:7');

        $this->get($this->quality(self::OTHER)."?pt=$page")->assertStatus(403);
        $this->get($this->key(self::OTHER)."?kt=$key")->assertStatus(403);
        // A page token is not a key token, nor the other way round.
        $this->get($this->key(self::VIDEO)."?kt=$page")->assertStatus(403);
        $this->get($this->quality(self::VIDEO)."?pt=$key")->assertStatus(403);

        $this->app->instance('currentTenant', (object) ['id' => 4, 'media_folder' => 'acme', 'subdomain' => 'acme']);
        $this->get($this->quality(self::VIDEO)."?pt=$page")->assertStatus(403);
    }

    public function test_a_changed_or_broken_token_is_refused(): void
    {
        $token = VideoKeyToken::make(VideoKeyToken::PAGE, self::VIDEO, 's:7', 10);
        [$payload, $signature] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode(json_encode(['p', '3', self::VIDEO, 's:8', time() + 9999])), '+/', '-_'), '=');

        $this->assertSame(['s:7', null], VideoKeyToken::verify($token, VideoKeyToken::PAGE, self::VIDEO));
        foreach (["$forged.$signature", $payload, "$payload.", '.', 'x.y.z', ['array'], 'ünicode.x'] as $bad) {
            $this->assertNull(VideoKeyToken::verify($bad, VideoKeyToken::PAGE, self::VIDEO)[0]);
        }
    }

    public function test_the_account_is_accepted_when_there_is_no_token(): void
    {
        $this->mode('enforce');
        $this->account = fn () => 's:9';

        // A video downloaded by an old app: a plain key url, plus Authorization.
        $this->get($this->key(self::VIDEO))->assertOk();
        // Its playlists get tokens too, so the player that follows them is let in.
        $this->account = null;
        $master = VideoKeyGuard::checkPlaylist(Request::create('/'), self::VIDEO, fn () => 's:9');
        $this->assertSame('s:9', VideoKeyToken::verify($master->pageToken, VideoKeyToken::PAGE, self::VIDEO)[0]);

        $this->account = fn () => null;
        $this->get($this->key(self::VIDEO))->assertStatus(403);
    }

    public function test_while_logging_a_failing_account_check_or_redis_does_not_stop_the_video(): void
    {
        $this->mode('log');
        $this->account = function () {
            throw new \RuntimeException('database is down');
        };
        $this->redis->fails = true;

        $this->get($this->key(self::VIDEO))->assertOk();
    }

    public function test_the_dashboard_page_needs_its_own_token(): void
    {
        $this->mode('enforce');
        $open = fn ($token) => VideoKeyGuard::checkDashboardPage(Request::create('/?at='.$token), self::VIDEO)->viewer;

        $this->assertSame('a:1', $open(VideoKeyGuard::dashboardToken('a:1')));
        $this->expectExceptionMessage('');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $open(VideoKeyGuard::pageToken(self::VIDEO, 's:7'));
    }

    public function test_both_players_load_the_url_with_the_token(): void
    {
        $this->mode('enforce');
        foreach (['plyr', 'videojs'] as $player) {
            config(['hls-videos.player' => $player]);
            $html = Blade::render('<x-hls-video :video="$video" viewer="s:7" />', ['video' => $this->video(self::VIDEO)]);

            $this->assertSame(1, preg_match('#src="(http://localhost/api/vd/[^"]+)"#', $html, $m), $player);
            $this->get($this->walkToKey(html_entity_decode($m[1])))->assertOk();
        }
    }

    public function test_the_library_list_never_contains_the_key(): void
    {
        $video = $this->video(self::VIDEO);
        $video->setRelation('pivot', (object) ['id' => 1, 'title' => 't', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $json = json_encode((new FolderVideoResource($video))->toArray(new Request));

        $this->assertStringContainsString('"duration":60', $json);
        $this->assertStringNotContainsString('hls_key', $json);
        $this->assertStringNotContainsString(base64_encode(self::KEY), $json);
    }

    public function test_the_report_shows_what_enforce_would_refuse(): void
    {
        $this->mode('log');
        $this->get($this->walkToKey(VideoKeyGuard::streamUrl(self::VIDEO, 's:7')), ['User-Agent' => 'AppleCoreMedia/1.0 (iPhone)'])->assertOk();
        $this->get($this->key(self::VIDEO), ['User-Agent' => 'curl/8'])->assertOk();

        $this->artisan('hls-videos:key-report')
            ->expectsOutput('Mode: log')
            ->expectsTable(['Request', 'Allowed', 'Refused', 'Refused %'], [['key', 1, 1, 50.0], ['playlist', 2, 0, 0.0]])
            ->expectsTable(['Tenant', 'Request', 'Reason', 'Player', 'Count'], [['3', 'key', 'missing', 'tool', 1]])
            ->expectsTable(['Tenant', 'Viewer', 'Keys'], [['3', 's:7', 1]])
            ->assertExitCode(0);
        $this->artisan('hls-videos:key-report', ['--tenant' => 4])->expectsOutput('No requests recorded.')->assertExitCode(0);
    }

    public function test_players_are_told_apart(): void
    {
        foreach ([
            'AppleCoreMedia/1.0.0.21F90 (iPhone; U; CPU OS 17_5 like Mac OS X; en_us)' => 'ios-native',
            'Mozilla/5.0 (Linux; Android 14; SM-A155F; wv) AppleWebKit/537.36 Version/4.0 Chrome/130.0 Mobile Safari/537.36' => 'android-webview',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148' => 'ios-webview',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Version/17.5 Mobile/15E148 Safari/604.1' => 'browser',
            'ExoPlayerLib/2.18.7 (Linux; Android 13)' => 'android-native',
            'Dart/3.4 (dart:io)' => 'app-http',
            'Lavf/60.16.100' => 'tool',
            '' => 'other',
        ] as $ua => $player) {
            $this->assertSame($player, KeyAccessLog::player($ua), $ua);
        }
    }

    private function mode(string $mode): void
    {
        config(['hls-videos.key_protection.mode' => $mode]);
    }

    private function quality(string $id): string
    {
        return "http://localhost/api/vd/$id/stream/720/vd.m3u8";
    }

    private function key(string $id): string
    {
        return "http://localhost/api/vd/$id/stream/720/secret.key";
    }

    private function lastLine(string $playlist): string
    {
        return trim(array_slice(explode("\n", trim($playlist)), -1)[0]);
    }

    /** The key url a player ends up with, starting from the master url. */
    private function walkToKey(string $master): string
    {
        $quality = $this->lastLine($this->get($master)->assertOk()->getContent());
        $this->assertStringContainsString('vd.m3u8?', $quality);
        preg_match('/URI="([^"]+)"/', $this->get($quality)->assertOk()->getContent(), $m);

        return substr($quality, 0, strpos($quality, 'vd.m3u8')).$m[1];
    }

    private function counted(): array
    {
        $counts = [];
        foreach (KeyAccessLog::counts([now()->format('Ymd')]) as $r) {
            $counts[$r['target']][$r['outcome']] = ($counts[$r['target']][$r['outcome']] ?? 0) + $r['count'];
        }

        return $counts;
    }

    private function video(string $id): HlsVideo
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
