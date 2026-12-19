<?php

namespace HlsVideos\Tests\KeyProtection;

use HlsVideos\Services\VideoKeyExchange;
use HlsVideos\Services\VideoKeyGuard;
use HlsVideos\Services\VideoKeyToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;

/** The key goes only to the page that plays the video: a url copied from it is no use. */
class KeyExchangeTest extends KeyProtectionTestCase
{
    private const CHROME = ['User-Agent' => 'Mozilla/5.0 (Macintosh) Chrome/150.0 Safari/537.36', 'Sec-Fetch-Dest' => 'empty'];
    private const TAB = ['Sec-Fetch-Dest' => 'document'] + self::CHROME;
    private const IPHONE = ['User-Agent' => 'AppleCoreMedia/1.0.0.21F90 (iPhone)', 'Sec-Fetch-Dest' => 'video'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mode('enforce');
    }

    public function test_the_page_gets_the_key_encrypted_and_can_read_it(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');
        $client = $this->client($secret);

        $reply = $this->get($this->walkToKey($master, self::CHROME).$client['query'], self::CHROME)->assertOk()->getContent();

        $this->assertSame(109, strlen($reply));
        $this->assertStringNotContainsString(self::KEY, $reply);
        $this->assertSame(self::KEY, $this->decrypt($reply, $client));
        $this->assertNull($this->decrypt($reply, $this->client($secret)));
        $this->assertSame(['playlist' => ['token' => 2], 'key' => ['token' => 1]], $this->counted());
    }

    public function test_the_secret_is_in_no_url(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');

        $this->assertStringNotContainsString($secret, $master);
        $this->assertStringNotContainsString($secret, $this->walkToKey($master));
        // Nor is it the same for another page, video or tenant.
        $this->assertNotSame($secret, VideoKeyGuard::playerPage(self::VIDEO, 's:7')[1]);
        $session = VideoKeyToken::newSession();
        $this->assertNotSame(VideoKeyToken::secret(self::VIDEO, $session), VideoKeyToken::secret(self::OTHER, $session));
    }

    public function test_a_url_copied_from_the_page_does_not_open_in_a_tab(): void
    {
        [$master] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');

        foreach (['document', 'iframe', 'embed', 'object', 'frame'] as $dest) {
            $this->get($master, ['Sec-Fetch-Dest' => $dest] + self::CHROME)->assertStatus(403);
        }
        $this->assertSame(['playlist' => ['opened' => 5]], $this->counted());
    }

    public function test_a_copied_url_played_by_anything_else_does_not_get_the_key(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');
        $key = $this->walkToKey($master, self::CHROME);
        $other = $this->client(VideoKeyGuard::playerPage(self::VIDEO, 's:7')[1]);
        $mine = $this->client($secret);

        $this->get($key, self::CHROME)->assertStatus(403);
        $this->get($key, self::IPHONE)->assertStatus(403);
        // Signed by another page, or not at all, or for another key.
        $this->get($key.$other['query'], self::CHROME)->assertStatus(403);
        $this->get($key.'&ck='.$mine['ck'], self::CHROME)->assertStatus(403);
        $this->get($key.'&ck='.$other['ck'].'&cp='.$mine['cp'], self::CHROME)->assertStatus(403);
        $this->get($key.'&ck[]=1&cp[]=1&cs[]=1', self::CHROME)->assertStatus(403);
        $this->get($key.'&ck=AAAA&cp=AAAA&cs=', self::CHROME)->assertStatus(403);
        $this->assertSame(['no_exchange' => 7], $this->counted()['key']);

        // The whole request copied: an answer only the page can read. In a tab, not even that.
        $this->assertNull($this->decrypt($this->get($key.$mine['query'], self::CHROME)->assertOk()->getContent(), $other));
        $this->get($key.$mine['query'], self::TAB)->assertStatus(403);
    }

    public function test_a_page_without_webcrypto_sends_its_secret_and_gets_the_plain_key(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');

        $this->assertSame(self::KEY, $this->get($this->walkToKey($master, self::CHROME).'&cs='.$secret, self::CHROME)->assertOk()->getContent());
    }

    public function test_a_page_on_the_browsers_own_player_gets_native_urls_that_end_with_the_page(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');
        $native = $master.'&cs='.$secret;
        $key = $this->walkToKey($native, self::IPHONE);

        $this->assertStringNotContainsString($secret, $key);
        $this->assertSame(self::KEY, $this->get($key, self::IPHONE)->assertOk()->getContent());
        $this->get($key, self::CHROME)->assertStatus(403);
        $this->get($native, self::TAB)->assertStatus(403);

        Carbon::setTestNow(now()->addMinutes(350));
        $quality = $this->lastLine($this->get($native, self::IPHONE)->assertOk()->getContent());
        Carbon::setTestNow(now()->addMinutes(20));
        $this->get($quality, self::IPHONE)->assertStatus(403);
    }

    public function test_the_apps_url_plays_in_the_app_but_not_in_a_browser_or_a_download_tool(): void
    {
        $url = VideoKeyGuard::streamUrl(self::VIDEO, 's:7');

        foreach (['AppleCoreMedia/1.0 (iPhone)', 'ExoPlayerLib/2.18.7 (Linux; Android 13)', 'Dart/3.4 (dart:io)', 'SomeApp/1.0', 'Mozilla/5.0 (Linux; Android 14; wv) Chrome/130.0 Mobile Safari/537.36'] as $app) {
            $this->assertSame(self::KEY, $this->get($this->walkToKey($url, ['User-Agent' => $app]), ['User-Agent' => $app])->assertOk()->getContent(), $app);
        }
        foreach ([self::CHROME['User-Agent'], 'Lavf/60.16.100', 'VLC/3.0.20', 'yt-dlp/2026', 'curl/8'] as $other) {
            $this->get($this->walkToKey($url, ['User-Agent' => $other]), ['User-Agent' => $other])->assertStatus(403);
        }
        $this->get($url, self::TAB)->assertStatus(403);
        // An app may open the url itself in a WebView.
        $this->get($url, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; wv) Chrome/130.0 Mobile Safari/537.36', 'Sec-Fetch-Dest' => 'document'])->assertOk();
        $this->assertSame(['token' => 5, 'wrong_player' => 5], $this->counted()['key']);
    }

    public function test_the_students_account_still_gets_the_key_and_encrypted_when_asked_to(): void
    {
        $this->account = fn () => 's:9';

        // A video downloaded by an old app.
        $this->assertSame(self::KEY, $this->get($this->key(self::VIDEO))->assertOk()->getContent());

        // A page left open until its token expired.
        $client = $this->client('whatever');
        $this->assertSame(self::KEY, $this->decrypt($this->get($this->key(self::VIDEO).'?'.ltrim($client['query'], '&'), self::CHROME)->assertOk()->getContent(), $client));
    }

    public function test_pages_opened_before_the_exchange_was_switched_on_keep_playing(): void
    {
        config(['hls-videos.key_protection.exchange' => false]);
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');
        $this->assertNull($secret);

        config(['hls-videos.key_protection.exchange' => true]);
        $this->assertSame(self::KEY, $this->get($this->walkToKey($master, self::CHROME), self::CHROME)->assertOk()->getContent());
    }

    public function test_switching_the_exchange_off_lets_every_open_page_continue(): void
    {
        [$master, $secret] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');
        $client = $this->client($secret);

        foreach ([false, 'off', '0', 'false', 0] as $off) {
            config(['hls-videos.key_protection.exchange' => $off]);
            $this->assertFalse(VideoKeyGuard::exchangeIsOn());
        }
        $key = $this->walkToKey($master, self::CHROME);
        $this->assertSame(self::KEY, $this->get($key, self::CHROME)->assertOk()->getContent());
        $this->assertSame(self::KEY, $this->decrypt($this->get($key.$client['query'], self::CHROME)->getContent(), $client));

        foreach ([true, 'on', '1', null, 'tru'] as $on) {
            config(['hls-videos.key_protection.exchange' => $on]);
            $this->assertTrue(VideoKeyGuard::exchangeIsOn());
        }
    }

    public function test_log_mode_refuses_nobody_and_counts(): void
    {
        $this->mode('log');
        [$master] = VideoKeyGuard::playerPage(self::VIDEO, 's:7');

        $key = $this->walkToKey($master, self::CHROME);
        $this->assertSame(self::KEY, $this->get($key, self::CHROME)->assertOk()->getContent());
        $this->get($master, self::TAB)->assertOk();

        $this->assertSame(['playlist' => ['token' => 2, 'opened' => 1], 'key' => ['no_exchange' => 1]], $this->counted());
    }

    public function test_the_player_page_carries_the_secret_only_in_its_script(): void
    {
        foreach (['plyr', 'videojs'] as $player) {
            config(['hls-videos.player' => $player]);
            $html = Blade::render('<x-hls-video :video="$video" viewer="s:7" />@stack("hls-scripts")', ['video' => $this->video(self::VIDEO)]);

            $this->assertSame(1, preg_match('#data-src="(http://localhost/api/vd/[^"]+)"#', $html, $url), $player);
            $this->assertStringNotContainsString('<source src="http://localhost/api/vd', $html);
            $this->assertSame(1, preg_match('#\}\)\("([\w-]{43})"\);#', $html, $secret), $player);
            $this->assertSame(1, substr_count($html, $secret[1]), $player);

            $client = $this->client($secret[1]);
            $reply = $this->get($this->walkToKey(html_entity_decode($url[1]), self::CHROME).$client['query'], self::CHROME)->assertOk()->getContent();
            $this->assertSame(self::KEY, $this->decrypt($reply, $client), $player);
        }
    }

    /** The real script of the page against the real server code: both have to agree on every byte. */
    public function test_the_browser_script_reads_what_the_server_sends(): void
    {
        exec('node -e "process.exit(globalThis.crypto && crypto.subtle ? 0 : 1)" 2>/dev/null', $_, $missing);
        if ($missing) {
            $this->markTestSkipped('node 20+ is not installed');
        }
        $html = Blade::render("@include('hls-videos::components._key-exchange', ['keySecret' => 'page-secret'])");
        $file = $this->tempDir().'/page.js';
        file_put_contents($file, trim(preg_replace('#</?script>#', '', substr($html, strpos($html, '<script>')))));

        $run = function (array $env) use ($file) {
            $process = proc_open(['node', __DIR__.'/key-exchange-page.js', $file], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + getenv());
            $url = trim((string) fgets($pipes[1]));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $request = \Illuminate\Http\Request::create($url);
            $reply = isset($query['ck'])
                ? (VideoKeyExchange::isSigned($request, 'page-secret') ? VideoKeyExchange::encryptFor(VideoKeyExchange::clientKey($request), self::KEY) : 'not signed')
                : (VideoKeyExchange::hasSecret($request, 'page-secret') ? self::KEY : 'no secret');
            fwrite($pipes[0], base64_encode(($env['PLAIN'] ?? '') ? self::KEY : $reply)."\n");
            fclose($pipes[0]);
            $out = trim(stream_get_contents($pipes[1]));
            $errors = stream_get_contents($pipes[2]);
            proc_close($process);
            $this->assertSame('', $errors);

            return [array_keys($query), json_decode($out, true)];
        };

        $good = ['key' => self::KEY, 'sameContext' => true, 'others' => 'untouched', 'aborted' => 1];
        $this->assertSame([['kt', 'ck', 'cp'], $good], $run([]));
        $this->assertSame([['kt', 'ck', 'cp'], $good], $run(['PLAIN' => '1']));
        $this->assertSame([['kt', 'cs'], $good], $run(['NO_SUBTLE' => '1']));
    }

    /** What the page's script does, in PHP. */
    private function client(string $secret): array
    {
        $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ec = openssl_pkey_get_details($pair)['ec'];
        $public = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $ck = VideoKeyToken::encode($public);
        $cp = VideoKeyToken::encode(hash_hmac('sha256', $ck, $secret, true));

        return ['pair' => $pair, 'public' => $public, 'ck' => $ck, 'cp' => $cp, 'query' => "&ck=$ck&cp=$cp"];
    }

    private function decrypt(string $reply, array $client): ?string
    {
        $theirs = substr($reply, 0, 65);
        $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$theirs)."\n-----END PUBLIC KEY-----");
        $secret = hash_hkdf('sha256', openssl_pkey_derive($peer, $client['pair']), 32, 'hls-video-key', $client['public'].$theirs);
        $key = openssl_decrypt(substr($reply, 77, -16), 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, substr($reply, 65, 12), substr($reply, -16));

        return $key === false ? null : $key;
    }
}
