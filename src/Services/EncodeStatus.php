<?php

namespace HlsVideos\Services;

use HlsVideos\Models\HlsVideo;

/**
 * The progress bar the dashboard shows while a video is processing.
 *
 * Only the encode stage moves by real progress (ffmpeg's percent). Every other
 * stage is a status change, and its share of the bar fills by time: it eases
 * towards the stage's end without reaching it, so the bar only crosses into
 * the next stage when the encoder really gets there.
 */
class EncodeStatus
{
    const QUEUED = 'queued';
    const DOWNLOAD = 'download';
    const ANALYZE = 'analyze';
    const ENCODE = 'encode';
    const UPLOAD = 'upload';
    const FAILED = 'failed';
    const READY = 'ready';

    /** Share of the bar per stage, in order: [from %, to %]. */
    const RANGES = [
        self::QUEUED => [0, 10],
        self::DOWNLOAD => [10, 14],
        self::ANALYZE => [14, 16],
        self::ENCODE => [16, 95],
        self::UPLOAD => [95, 100],
    ];

    /** EncodeProgress step => the stage it belongs to. */
    const STEPS = [
        'download' => self::DOWNLOAD,
        'probe' => self::ANALYZE,
        'normalize' => self::ANALYZE,
        'thumbnail' => self::ANALYZE,
        'encode' => self::ENCODE,
        'playlists' => self::UPLOAD,
        'upload' => self::UPLOAD,
        'finish' => self::UPLOAD,
    ];

    public static function stageForStep(string $step): ?string
    {
        return self::STEPS[$step] ?? null;
    }

    /**
     * True when $next may replace $current: stages only move forward, so a late
     * report can't rewind the bar. A failed video stays failed until a new
     * encode starts it over from queued.
     */
    public static function isForward(?string $current, string $next): bool
    {
        if ($current === null || $current === self::FAILED || $next === self::FAILED) {
            return true;
        }

        $order = array_keys(self::RANGES);

        return array_search($next, $order, true) >= array_search($current, $order, true);
    }

    /**
     * Overall percent (0-100) for a stage. $elapsed is the seconds since the stage
     * started; it drives every stage but encode, which uses ffmpeg's $encodePercent.
     */
    public static function percent(?string $stage, ?int $encodePercent, int $elapsed): int
    {
        $stage = isset(self::RANGES[$stage]) ? $stage : self::QUEUED;
        [$from, $to] = self::RANGES[$stage];

        if ($stage === self::ENCODE) {
            $fraction = min(100, max(0, (int) $encodePercent)) / 100;
        } else {
            $expected = max(1, (int) config("hls-videos.encode_progress.expected_seconds.{$stage}", 30));
            $fraction = 0.95 * (1 - exp(-2 * max(0, $elapsed) / $expected));
        }

        return (int) floor($from + ($to - $from) * $fraction);
    }

    /**
     * What the progress card shows for a video: overall percent, and whether it is
     * ready (show the player) or failed. The stage is for the page's logic only;
     * the card doesn't name it.
     */
    public static function forVideo(HlsVideo $video): array
    {
        if ($video->status === HlsVideo::READY) {
            return self::state(self::READY, 100);
        }

        if ($video->encode_stage === self::FAILED) {
            return self::state(self::FAILED, null);
        }

        $stage = isset(self::RANGES[$video->encode_stage]) ? $video->encode_stage : self::QUEUED;
        $since = $video->encode_stage_at ?? $video->updated_at;
        $elapsed = $since ? max(0, now()->getTimestamp() - $since->getTimestamp()) : 0;

        return self::state($stage, self::percent($stage, $video->encode_percent, $elapsed));
    }

    protected static function state(string $stage, ?int $percent): array
    {
        return [
            'stage' => $stage,
            'percent' => $percent,
            'is_ready' => $stage === self::READY,
            'is_failed' => $stage === self::FAILED,
        ];
    }
}
