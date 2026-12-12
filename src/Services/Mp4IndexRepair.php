<?php

namespace HlsVideos\Services;

/**
 * Repairs an MP4/MOV whose sample index points at the wrong bytes.
 *
 * Some recorders and exporters write a moov whose chunk tables describe a
 * different audio/video interleaving than the mdat really has. Every sample is
 * in the file and intact, but the index sends the decoder to the wrong bytes:
 * most frames fail with "Invalid NAL unit size", half the audio is noise, and
 * ffmpeg gives up mid-encode with "Encoding failed". Keyframes often land
 * right by chance, so the thumbnail looks fine.
 *
 * The repair walks the sample data in order. At each position, either the
 * bytes parse as the next video sample (length-prefixed NAL units adding up to
 * exactly its stsz size), or they belong to the next audio sample. When the
 * walk lands exactly on the end of the sample data with every sample used, the
 * index is rewritten with one sample per chunk at the offsets found, and the
 * moov is moved to the end of the file. Anything unexpected leaves the file
 * untouched.
 */
class Mp4IndexRepair
{
    /** The index reads fine: the file was not changed. */
    public const HEALTHY = 'healthy';

    /** The index was broken and the file was rewritten with a fixed one. */
    public const REPAIRED = 'repaired';

    /** Not a file this repair handles (not MP4/MOV, fragmented, other tracks...): not changed. */
    public const SKIPPED = 'skipped';

    /** The index is broken but the walk could not rebuild it: not changed. */
    public const FAILED = 'failed';

    /** Video samples checked to decide whether the index is broken. */
    protected const CHECK_SAMPLES = 3000;

    /** Share of checked video samples that must be unreadable before a repair is tried. */
    protected const BROKEN_RATIO = 0.2;

    /** A 2-hour video has a moov of about 10 MB; anything far above is not loaded. */
    protected const MAX_MOOV_BYTES = 256 * 1024 * 1024;

    protected const CONTAINERS = ['moov', 'trak', 'mdia', 'minf', 'stbl'];

    protected const VIDEO_CODECS = ['avc1', 'avc3', 'hvc1', 'hev1'];

    /** @var resource|null */
    protected $fh;

    /**
     * @return array{status: string, reason?: string, broken_ratio?: float, moved_samples?: int}
     */
    public static function repairIfBroken(string $path): array
    {
        return (new static())->run($path);
    }

    protected function run(string $path): array
    {
        try {
            $this->open($path);
            $layout = $this->readLayout();
        } catch (\UnexpectedValueException $e) {
            $this->close();

            return ['status' => self::SKIPPED, 'reason' => $e->getMessage()];
        }

        try {
            $ratio = $this->brokenRatio($layout['tracks']['vide']);

            if ($ratio < self::BROKEN_RATIO) {
                return ['status' => self::HEALTHY, 'broken_ratio' => $ratio];
            }

            $offsets = $this->walk($layout);

            if (is_string($offsets)) {
                return ['status' => self::FAILED, 'reason' => $offsets, 'broken_ratio' => $ratio];
            }

            $moved = 0;
            foreach ($offsets as $kind => $found) {
                foreach ($found as $i => $offset) {
                    $moved += (int) ($offset !== $layout['tracks'][$kind]['offsets'][$i]);
                }
            }

            $this->writeRepaired($path, $layout, $offsets);

            return ['status' => self::REPAIRED, 'broken_ratio' => $ratio, 'moved_samples' => $moved];
        } finally {
            $this->close();
        }
    }

    protected function open(string $path): void
    {
        $this->fh = @fopen($path, 'rb');

        if (! $this->fh) {
            throw new \UnexpectedValueException('unreadable file');
        }
    }

    protected function close(): void
    {
        if ($this->fh) {
            fclose($this->fh);
        }

        $this->fh = null;
    }

    /**
     * The top-level boxes, the moov, and per track: sample sizes, the sample
     * offsets the index claims, the sample description index, and for video
     * the NAL length-prefix size.
     */
    protected function readLayout(): array
    {
        $fileSize = fstat($this->fh)['size'];
        $head = stream_get_contents($this->fh, 8, 0);

        if (strlen($head) < 8 || ! preg_match('/^[a-zA-Z0-9 ]{4}$/', substr($head, 4, 4))) {
            throw new \UnexpectedValueException('not an MP4/MOV file');
        }

        $top = $this->fileBoxes($fileSize);
        $byType = [];
        foreach ($top as $box) {
            $byType[$box[0]][] = $box;
        }

        if (isset($byType['moof'])) {
            throw new \UnexpectedValueException('fragmented MP4');
        }

        if (count($byType['moov'] ?? []) !== 1 || count($byType['mdat'] ?? []) !== 1) {
            throw new \UnexpectedValueException('needs exactly one moov and one mdat');
        }

        [, $moovStart, , $moovSize] = $byType['moov'][0];
        if ($moovSize > self::MAX_MOOV_BYTES) {
            throw new \UnexpectedValueException('moov too large');
        }

        $moov = stream_get_contents($this->fh, $moovSize, $moovStart);
        if (strlen($moov) !== $moovSize) {
            throw new \UnexpectedValueException('truncated moov');
        }

        $tracks = [];
        foreach ($this->boxes($moov, $this->payloadStart($moov, 0), $moovSize) as $box) {
            if ($box[0] !== 'trak') {
                continue;
            }

            $kind = $this->handler($moov, $box);
            if (isset($tracks[$kind]) || ! in_array($kind, ['vide', 'soun'], true)) {
                throw new \UnexpectedValueException("unsupported track layout ({$kind} track)");
            }

            $tracks[$kind] = $this->readTrack($moov, $box, $kind);
        }

        if (count($tracks) !== 2) {
            throw new \UnexpectedValueException('needs one video and one audio track');
        }

        [, $mdatStart, $mdatHeader, $mdatSize] = $byType['mdat'][0];
        $dataStart = min(min($tracks['vide']['offsets']), min($tracks['soun']['offsets']));
        $dataEnd = $dataStart + array_sum($tracks['vide']['sizes']) + array_sum($tracks['soun']['sizes']);

        if ($dataStart < $mdatStart + $mdatHeader || $dataEnd > $mdatStart + $mdatSize) {
            throw new \UnexpectedValueException('samples outside the mdat');
        }

        return [
            'top' => $top,
            'moov' => $moov,
            'mdat_start' => $mdatStart,
            'data_start' => $dataStart,
            'data_end' => $dataEnd,
            'tracks' => $tracks,
        ];
    }

    protected function readTrack(string $moov, array $trak, string $kind): array
    {
        $stbl = $this->path($moov, $trak, ['mdia', 'minf', 'stbl']);
        $stsd = $this->child($moov, $stbl, 'stsd');
        $stsz = $this->child($moov, $stbl, 'stsz');
        $stsc = $this->child($moov, $stbl, 'stsc');
        $chunkBox = $this->child($moov, $stbl, 'stco') ?? $this->child($moov, $stbl, 'co64');

        if (! $stsd || ! $stsz || ! $stsc || ! $chunkBox) {
            throw new \UnexpectedValueException("{$kind} track has no plain sample tables");
        }

        // stsz: version/flags, sample_size, sample_count, then one size per sample.
        $p = $stsz[1] + $stsz[2];
        $fixedSize = $this->u32($moov, $p + 4);
        $count = $this->u32($moov, $p + 8);

        if ($count === 0) {
            throw new \UnexpectedValueException("{$kind} track has no samples");
        }

        $sizes = $fixedSize
            ? array_fill(0, $count, $fixedSize)
            : array_values(unpack('N*', substr($moov, $p + 12, 4 * $count)));

        // stsc: version/flags, entry_count, then (first_chunk, samples_per_chunk, description_index).
        $p = $stsc[1] + $stsc[2];
        $entries = array_chunk(array_values(unpack('N*', substr($moov, $p + 8, 12 * $this->u32($moov, $p + 4)))), 3);
        $descriptions = array_unique(array_column($entries, 2));

        if (! $entries || count($descriptions) !== 1) {
            throw new \UnexpectedValueException("{$kind} track mixes sample descriptions");
        }

        // stco/co64: version/flags, entry_count, then one offset per chunk.
        $p = $chunkBox[1] + $chunkBox[2];
        $chunkCount = $this->u32($moov, $p + 4);
        $chunks = $chunkBox[0] === 'co64'
            ? array_values(unpack('J*', substr($moov, $p + 8, 8 * $chunkCount)))
            : array_values(unpack('N*', substr($moov, $p + 8, 4 * $chunkCount)));

        $offsets = [];
        $sample = 0;
        $entry = 0;
        foreach ($chunks as $c => $offset) {
            while (isset($entries[$entry + 1]) && $entries[$entry + 1][0] <= $c + 1) {
                $entry++;
            }

            for ($k = 0; $k < $entries[$entry][1] && $sample < $count; $k++) {
                $offsets[] = $offset;
                $offset += $sizes[$sample++];
            }
        }

        if ($sample !== $count) {
            throw new \UnexpectedValueException("{$kind} index does not cover every sample");
        }

        $track = ['sizes' => $sizes, 'offsets' => $offsets, 'description' => (int) $descriptions[0]];

        if ($kind === 'vide') {
            $track['nal_length_size'] = $this->nalLengthSize(substr($moov, $stsd[1], $stsd[3]));
        }

        return $track;
    }

    /** Bytes in front of every NAL unit, from the avcC/hvcC decoder config. */
    protected function nalLengthSize(string $stsd): int
    {
        // stsd: header(8), version/flags(4), entry_count(4), then the entry: size(4), codec(4).
        $codec = substr($stsd, 20, 4);

        if (! in_array($codec, self::VIDEO_CODECS, true)) {
            throw new \UnexpectedValueException("video codec {$codec} not handled");
        }

        [$tag, $byte] = str_starts_with($codec, 'avc') ? ['avcC', 4] : ['hvcC', 21];
        $at = strpos($stsd, $tag);

        if ($at === false || ! isset($stsd[$at + 4 + $byte])) {
            throw new \UnexpectedValueException("{$tag} missing");
        }

        $size = (ord($stsd[$at + 4 + $byte]) & 0x03) + 1;

        if ($size === 3) {
            throw new \UnexpectedValueException('3-byte NAL lengths not handled');
        }

        return $size;
    }

    /** Share of the first video samples whose bytes are not a NAL sequence of their size. */
    protected function brokenRatio(array $video): float
    {
        $checked = min(self::CHECK_SAMPLES, count($video['sizes']));
        $broken = 0;

        for ($i = 0; $i < $checked; $i++) {
            $broken += (int) ! $this->isVideoSample($video['offsets'][$i], $video['sizes'][$i], $video['nal_length_size']);
        }

        return round($broken / $checked, 3);
    }

    /**
     * Whether the bytes at $pos are length-prefixed NAL units that add up to
     * exactly $size, each with the forbidden_zero_bit clear.
     */
    protected function isVideoSample(int $pos, int $size, int $lengthSize): bool
    {
        $end = $pos + $size;

        while ($pos < $end) {
            if ($pos + $lengthSize + 1 > $end) {
                return false;
            }

            $head = stream_get_contents($this->fh, $lengthSize + 1, $pos);
            if (strlen($head) !== $lengthSize + 1) {
                return false;
            }

            $nalSize = 0;
            for ($k = 0; $k < $lengthSize; $k++) {
                $nalSize = ($nalSize << 8) | ord($head[$k]);
            }

            if ($nalSize === 0 || (ord($head[$lengthSize]) & 0x80)) {
                return false;
            }

            $pos += $lengthSize + $nalSize;
        }

        return $pos === $end;
    }

    /**
     * Where every sample really is, or why it could not be worked out. Relies
     * on each track's samples being stored in order; only their interleaving is
     * taken from the bytes.
     *
     * @return array{vide: int[], soun: int[]}|string
     */
    protected function walk(array $layout): array|string
    {
        $video = $layout['tracks']['vide'];
        $audio = $layout['tracks']['soun'];
        $videoCount = count($video['sizes']);
        $audioCount = count($audio['sizes']);
        $found = ['vide' => [], 'soun' => []];
        $vi = $ai = 0;
        $pos = $layout['data_start'];

        while ($pos < $layout['data_end']) {
            if ($vi < $videoCount && $this->isVideoSample($pos, $video['sizes'][$vi], $video['nal_length_size'])) {
                $found['vide'][] = $pos;
                $pos += $video['sizes'][$vi++];
            } elseif ($ai < $audioCount) {
                $found['soun'][] = $pos;
                $pos += $audio['sizes'][$ai++];
            } else {
                return "walk stuck at byte {$pos} (video sample {$vi} of {$videoCount})";
            }
        }

        if ($pos !== $layout['data_end'] || $vi !== $videoCount || $ai !== $audioCount) {
            return "walk ended at byte {$pos} with video {$vi}/{$videoCount}, audio {$ai}/{$audioCount}";
        }

        return $found;
    }

    /**
     * Rewrites the file with every top-level box but the moov in place, then a
     * moov whose tables list one sample per chunk at $offsets.
     */
    protected function writeRepaired(string $path, array $layout, array $offsets): void
    {
        $newPos = 0;
        $delta = 0;
        foreach ($layout['top'] as [$type, $start, , $size]) {
            if ($type === 'mdat') {
                $delta = $newPos - $start;
            }
            if ($type !== 'moov') {
                $newPos += $size;
            }
        }

        foreach ($offsets as $kind => $found) {
            $offsets[$kind] = array_map(fn ($offset) => $offset + $delta, $found);
        }

        $moov = $layout['moov'];
        $newMoov = $this->box('moov', $this->rebuild($moov, $this->payloadStart($moov, 0), strlen($moov), null, $layout, $offsets));

        $tmp = $path.'.index-repair.tmp';
        $out = fopen($tmp, 'wb');

        try {
            foreach ($layout['top'] as [$type, $start, , $size]) {
                if ($type === 'moov') {
                    continue;
                }

                // stream_copy_to_stream() takes offset 0 as "don't seek": seek explicitly.
                if (fseek($this->fh, $start) !== 0 || stream_copy_to_stream($this->fh, $out, $size) !== $size) {
                    throw new \RuntimeException("Short copy of the {$type} box");
                }
            }

            if (fwrite($out, $newMoov) !== strlen($newMoov)) {
                throw new \RuntimeException('Short write of the new moov');
            }

            fclose($out);
            $out = null;
            $this->close();

            if (! rename($tmp, $path)) {
                throw new \RuntimeException('Could not replace the source with the repaired file');
            }
        } catch (\Throwable $e) {
            if ($out) {
                fclose($out);
            }
            @unlink($tmp);

            throw $e;
        }
    }

    protected function rebuild(string $moov, int $start, int $end, ?string $kind, array $layout, array $offsets): string
    {
        $out = '';

        foreach ($this->boxes($moov, $start, $end) as $box) {
            [$type, $boxStart, $header, $size] = $box;

            if (in_array($type, self::CONTAINERS, true)) {
                $childKind = $type === 'trak' ? $this->handler($moov, $box) : $kind;
                $children = $this->rebuild($moov, $boxStart + $header, $boxStart + $size, $childKind, $layout, $offsets);
                $out .= $this->box($type, $children);
            } elseif ($kind && $type === 'stsc') {
                $out .= $this->box('stsc', pack('N5', 0, 1, 1, 1, $layout['tracks'][$kind]['description']));
            } elseif ($kind && ($type === 'stco' || $type === 'co64')) {
                $out .= $this->box('co64', pack('NN', 0, count($offsets[$kind]))
                    .implode('', array_map(fn ($offset) => pack('J', $offset), $offsets[$kind])));
            } else {
                $out .= substr($moov, $boxStart, $size);
            }
        }

        return $out;
    }

    /** @return array<array{0: string, 1: int, 2: int, 3: int}> type, start, header size, size */
    protected function fileBoxes(int $fileSize): array
    {
        $boxes = [];
        $pos = 0;

        while ($pos + 8 <= $fileSize) {
            $head = stream_get_contents($this->fh, 16, $pos);
            $boxes[] = $box = $this->parseHeader($head, 0, $pos, $fileSize - $pos);
            $pos += $box[3];
        }

        return $boxes;
    }

    /** @return array<array{0: string, 1: int, 2: int, 3: int}> type, start, header size, size */
    protected function boxes(string $bytes, int $start, int $end): array
    {
        $boxes = [];

        while ($start + 8 <= $end) {
            $boxes[] = $box = $this->parseHeader($bytes, $start, $start, $end - $start);
            $start += $box[3];
        }

        return $boxes;
    }

    protected function parseHeader(string $bytes, int $at, int $start, int $room): array
    {
        $size = $this->u32($bytes, $at);
        $type = substr($bytes, $at + 4, 4);
        $header = 8;

        if ($size === 1) {
            if (strlen($bytes) < $at + 16) {
                throw new \UnexpectedValueException("truncated '{$type}' box");
            }
            $size = unpack('J', $bytes, $at + 8)[1];
            $header = 16;
        } elseif ($size === 0) {
            $size = $room;
        }

        if ($size < $header || $size > $room) {
            throw new \UnexpectedValueException("malformed '{$type}' box");
        }

        return [$type, $start, $header, $size];
    }

    protected function payloadStart(string $bytes, int $boxStart): int
    {
        return $boxStart + ($this->u32($bytes, $boxStart) === 1 ? 16 : 8);
    }

    protected function child(string $bytes, array $box, string $type): ?array
    {
        foreach ($this->boxes($bytes, $box[1] + $box[2], $box[1] + $box[3]) as $child) {
            if ($child[0] === $type) {
                return $child;
            }
        }

        return null;
    }

    protected function path(string $bytes, array $box, array $types): array
    {
        foreach ($types as $type) {
            $box = $this->child($bytes, $box, $type)
                ?? throw new \UnexpectedValueException("track has no {$type}");
        }

        return $box;
    }

    /** Handler type of a trak: vide, soun, tmcd, ... */
    protected function handler(string $moov, array $trak): string
    {
        $hdlr = $this->path($moov, $trak, ['mdia', 'hdlr']);

        // hdlr: version/flags(4), pre_defined(4), handler_type(4).
        return substr($moov, $hdlr[1] + $hdlr[2] + 8, 4);
    }

    protected function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)).$type.$payload;
    }

    protected function u32(string $bytes, int $at): int
    {
        return unpack('N', $bytes, $at)[1];
    }
}
