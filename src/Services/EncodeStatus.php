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
        self::QUEUED => [0, 5],
        self::DOWNLOAD => [5, 10],
        self::ANALYZE => [10, 12],
        self::ENCODE => [12, 95],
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

    /** What the progress card says for each stage. */
    public static function label(string $stage): string
    {
        return match ($stage) {
            self::QUEUED => __('جاري تجهيز سيرفر المعالجة'),
            self::DOWNLOAD => __('جاري تحميل الفيديو على سيرفر المعالجة'),
            self::ANALYZE => __('جاري تحليل الفيديو'),
            self::ENCODE => __('جاري تحويل الفيديو للجودات المختلفة'),
            self::UPLOAD => __('جاري نشر الفيديو على سيرفرات البث'),
            self::READY => __('الفيديو جاهز'),
            self::FAILED => __('حصلت مشكلة أثناء معالجة الفيديو'),
            default => '',
        };
    }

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
     * What the progress card shows for a video: stage, overall percent, and whether
     * it is ready (show the player) or failed.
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
            'label' => self::label($stage),
            'percent' => $percent,
            'is_ready' => $stage === self::READY,
            'is_failed' => $stage === self::FAILED,
        ];
    }
}
