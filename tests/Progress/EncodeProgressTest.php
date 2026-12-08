<?php

namespace HlsVideos\Tests\Progress;

use HlsVideos\Events\VideoEncodeProgressEvent;
use HlsVideos\Models\HlsVideo;
use HlsVideos\Providers\HlsVideoServiceProvider;
use HlsVideos\Services\EncodeProgress;
use HlsVideos\Services\EncodeStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;

/**
 * The dashboard's progress card while a video encodes
 * (base_backend docs/encode-progress-plan.md).
 */
class EncodeProgressTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [HlsVideoServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('hls-videos.encode_progress.expected_seconds', [
            'queued' => 40, 'download' => 20, 'analyze' => 10, 'upload' => 30,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../../src/Database/migrations'), '--realpath' => true])->run();
        Carbon::setTestNow('2026-12-08 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @test */
    public function a_fake_stage_fills_by_time_but_never_reaches_its_end()
    {
        $this->assertSame(0, EncodeStatus::percent(EncodeStatus::QUEUED, null, 0));
        $this->assertSame(3, EncodeStatus::percent(EncodeStatus::QUEUED, null, 10));
        $this->assertSame(8, EncodeStatus::percent(EncodeStatus::QUEUED, null, 40));
        $this->assertSame(9, EncodeStatus::percent(EncodeStatus::QUEUED, null, 100000));
        $this->assertSame(13, EncodeStatus::percent(EncodeStatus::DOWNLOAD, null, 100000));
        $this->assertSame(99, EncodeStatus::percent(EncodeStatus::UPLOAD, null, 100000));
    }

    /** @test */
    public function the_encode_stage_follows_ffmpeg()
    {
        $this->assertSame(16, EncodeStatus::percent(EncodeStatus::ENCODE, 0, 500));
        $this->assertSame(55, EncodeStatus::percent(EncodeStatus::ENCODE, 50, 0));
        $this->assertSame(95, EncodeStatus::percent(EncodeStatus::ENCODE, 100, 0));
        $this->assertSame(95, EncodeStatus::percent(EncodeStatus::ENCODE, 140, 0));
    }

    /** @test */
    public function stages_only_move_forward_and_failed_can_start_over()
    {
        $this->assertTrue(EncodeStatus::isForward(null, EncodeStatus::DOWNLOAD));
        $this->assertTrue(EncodeStatus::isForward(EncodeStatus::DOWNLOAD, EncodeStatus::ENCODE));
        $this->assertTrue(EncodeStatus::isForward(EncodeStatus::ENCODE, EncodeStatus::ENCODE));
        $this->assertFalse(EncodeStatus::isForward(EncodeStatus::ENCODE, EncodeStatus::DOWNLOAD));
        $this->assertTrue(EncodeStatus::isForward(EncodeStatus::FAILED, EncodeStatus::DOWNLOAD));
    }

    /** @test */
    public function the_card_reads_the_stage_off_the_video()
    {
        $video = $this->video(['encode_stage' => EncodeStatus::ENCODE, 'encode_percent' => 50, 'encode_stage_at' => now()->subMinute()]);
        $this->assertSame(['stage' => 'encode', 'percent' => 55, 'is_ready' => false, 'is_failed' => false],
            $video->encode_progress);

        $failed = $this->video(['encode_stage' => EncodeStatus::FAILED]);
        $this->assertTrue($failed->encode_progress['is_failed']);

        $ready = $this->video(['status' => HlsVideo::READY, 'encode_stage' => EncodeStatus::UPLOAD]);
        $this->assertSame(100, $ready->encode_progress['percent']);
        $this->assertTrue($ready->encode_progress['is_ready']);
    }

    /** @test */
    public function a_video_without_a_stage_is_queued_since_its_last_update()
    {
        $video = $this->video(['updated_at' => now()->subSeconds(40)]);

        $this->assertSame(EncodeStatus::QUEUED, $video->encode_progress['stage']);
        $this->assertSame(8, $video->encode_progress['percent']);
    }

    /** @test */
    public function mark_encode_queued_starts_the_bar_over()
    {
        $video = $this->video(['encode_stage' => EncodeStatus::FAILED, 'encode_percent' => 30]);
        $video->markEncodeQueued();

        $video->refresh();
        $this->assertSame(EncodeStatus::QUEUED, $video->encode_stage);
        $this->assertNull($video->encode_percent);
        $this->assertTrue($video->encode_stage_at->eq(now()));
    }

    /** @test */
    public function the_progress_endpoint_returns_the_card_state()
    {
        $video = $this->video(['encode_stage' => EncodeStatus::ENCODE, 'encode_percent' => 100, 'encode_stage_at' => now()]);

        $this->getJson(route('hls.videos.progress', $video->id))
            ->assertOk()
            ->assertJson(['stage' => 'encode', 'percent' => 95, 'is_ready' => false]);

        $this->getJson(route('hls.videos.progress', 'missing'))->assertNotFound();
    }

    /** @test */
    public function the_encoder_reports_each_stage_once_and_the_percent_every_few_seconds()
    {
        Event::fake([VideoEncodeProgressEvent::class]);
        $id = 'video-1';

        EncodeProgress::start($id, 'download');
        EncodeProgress::step($id, 'probe');
        EncodeProgress::step($id, 'thumbnail'); // still analyze
        EncodeProgress::step($id, 'encode');
        EncodeProgress::progress($id, 3);       // too soon
        Carbon::setTestNow(now()->addSeconds(5));
        EncodeProgress::progress($id, 7);
        EncodeProgress::progress($id, 8);       // too soon
        EncodeProgress::step($id, 'playlists');
        EncodeProgress::step($id, 'upload');    // still upload

        $reports = [];
        Event::assertDispatched(VideoEncodeProgressEvent::class, function ($e) use (&$reports) {
            $reports[] = [$e->stage, $e->encodePercent];

            return true;
        });

        $this->assertSame([
            ['download', null], ['analyze', null], ['encode', 0], ['encode', 7], ['upload', null],
        ], $reports);

        EncodeProgress::forget($id);
    }

    /** @test */
    public function a_processing_video_renders_the_progress_card()
    {
        $video = $this->video(['encode_stage' => EncodeStatus::DOWNLOAD, 'encode_stage_at' => now()]);
        $this->app->instance('currentTenant', (object) ['id' => 1, 'subdomain' => 'demo', 'media_folder' => 'demo']);

        $html = view('hls-videos::components.video-options', ['video' => $video])->render();

        $this->assertStringContainsString('data-encode-progress', $html);
        $this->assertStringContainsString('data-stage="download"', $html);
        $this->assertStringContainsString(route('hls.videos.progress', $video->id), $html);
        $this->assertStringNotContainsString('loader2', $html);
    }

    private function video(array $attributes = []): HlsVideo
    {
        $id = (string) Str::uuid();
        DB::table('hls_videos')->insert(array_merge([
            'id' => $id, 'status' => HlsVideo::PROCESSING, 'original_extension' => 'mp4', 'file_name' => 'vd.mp4',
            'original_file_name' => 'lesson.mp4', 'stream_data' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));

        return HlsVideo::find($id);
    }
}
