<?php

namespace HlsVideos\Tests\Mp4;

use HlsVideos\Services\Mp4IndexRepair;
use HlsVideos\Tests\Archive\TempDirs;
use PHPUnit\Framework\TestCase;

/**
 * Uploads whose MP4 index points at the wrong bytes: the encode failed with
 * "Invalid NAL unit size" although every sample was in the file.
 */
class Mp4IndexRepairTest extends TestCase
{
    use TempDirs;

    /** @dataProvider moovPlacements */
    public function test_a_scrambled_index_is_rebuilt_from_the_data(array $movflags): void
    {
        $file = $this->makeVideo($movflags);
        $mdat = $this->sampleData($file);

        ScramblingIndex::scramble($file);
        $this->assertNotEmpty($this->decodeErrors($file), 'the scrambled file should not decode');

        $result = Mp4IndexRepair::repairIfBroken($file);

        $this->assertSame(Mp4IndexRepair::REPAIRED, $result['status']);
        $this->assertGreaterThan(0.2, $result['broken_ratio']);
        $this->assertSame([], $this->decodeErrors($file));
        $this->assertSame($mdat, $this->sampleData($file), 'the samples themselves are not touched');
        $this->assertSame(Mp4IndexRepair::HEALTHY, Mp4IndexRepair::repairIfBroken($file)['status']);
    }

    /** @dataProvider moovPlacements */
    public function test_a_healthy_file_is_left_alone(array $movflags): void
    {
        $file = $this->makeVideo($movflags);
        $hash = md5_file($file);

        $result = Mp4IndexRepair::repairIfBroken($file);

        $this->assertSame(Mp4IndexRepair::HEALTHY, $result['status']);
        $this->assertSame(0.0, (float) $result['broken_ratio']);
        $this->assertSame($hash, md5_file($file));
    }

    public static function moovPlacements(): array
    {
        return [
            'moov after mdat' => [[]],
            'moov before mdat (faststart)' => [['-movflags', '+faststart']],
        ];
    }

    public function test_a_file_it_does_not_understand_is_skipped_untouched(): void
    {
        $file = $this->tempDir().'/notes.mp4';
        file_put_contents($file, str_repeat("not a video\n", 1000));

        $result = Mp4IndexRepair::repairIfBroken($file);

        $this->assertSame(Mp4IndexRepair::SKIPPED, $result['status']);
        $this->assertSame(str_repeat("not a video\n", 1000), file_get_contents($file));
    }

    public function test_a_video_without_audio_is_skipped_untouched(): void
    {
        $file = $this->makeVideo([], audio: false);
        $hash = md5_file($file);

        $result = Mp4IndexRepair::repairIfBroken($file);

        $this->assertSame(Mp4IndexRepair::SKIPPED, $result['status']);
        $this->assertSame($hash, md5_file($file));
    }

    private function makeVideo(array $movflags, bool $audio = true): string
    {
        exec('command -v ffmpeg', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('ffmpeg is not installed');
        }

        $file = $this->tempDir().'/source.mp4';
        $args = array_merge(
            ['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=25:duration=6'],
            $audio ? ['-f', 'lavfi', '-i', 'sine=frequency=440:duration=6', '-c:a', 'aac'] : [],
            ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p'],
            $movflags,
            [$file],
        );

        exec(implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        return $file;
    }

    /** @return string[] ffmpeg's error lines while decoding the whole file */
    private function decodeErrors(string $file): array
    {
        exec('ffmpeg -v error -i '.escapeshellarg($file).' -f null - 2>&1', $out);

        return $out;
    }

    private function sampleData(string $file): string
    {
        return ScramblingIndex::mdatPayload($file);
    }
}

/**
 * Breaks an index the way the uploads did: the same samples, described as if
 * all the audio came first and the video after it.
 */
class ScramblingIndex extends Mp4IndexRepair
{
    public static function scramble(string $path): void
    {
        $repair = new self();
        $repair->open($path);
        $layout = $repair->readLayout();

        $pos = $layout['data_start'];
        $offsets = ['soun' => [], 'vide' => []];
        foreach (['soun', 'vide'] as $kind) {
            foreach ($layout['tracks'][$kind]['sizes'] as $size) {
                $offsets[$kind][] = $pos;
                $pos += $size;
            }
        }

        $repair->writeRepaired($path, $layout, $offsets);
        $repair->close();
    }

    public static function mdatPayload(string $path): string
    {
        $repair = new self();
        $repair->open($path);
        $layout = $repair->readLayout();
        $repair->close();

        return substr(file_get_contents($path), $layout['data_start'], $layout['data_end'] - $layout['data_start']);
    }
}
