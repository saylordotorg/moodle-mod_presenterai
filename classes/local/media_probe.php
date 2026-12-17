<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_presenterai\local;

/**
 * Reads a recording's length from its container, in plain PHP.
 *
 * The browser reports how long a recording is, and a browser can be told to
 * say anything. This reads the file instead, for a site with no ffmpeg
 * (media_length prefers ffmpeg, which decodes the whole file). It covers
 * what browsers' MediaRecorder writes and what learners upload:
 *
 * - WebM and Matroska. MediaRecorder writes the Segment and its Clusters
 *   with an unknown size and usually no Duration, so the file is walked flat,
 *   descending into Segment, Info, Cluster and BlockGroup, and the length is
 *   the latest block's time, or Info's Duration if that is larger.
 * - MP4 and M4A, plain (the movie header's duration) and fragmented as
 *   Safari writes them (each track's media timescale, the trex defaults, then
 *   every moof's tfhd, tfdt and trun sample durations; the latest track end).
 * - Ogg Opus and Ogg Vorbis: the granule position of the last page.
 * - WAV: the data chunk's size over the byte rate.
 *
 * It fails open. Anything it can't read with confidence (a truncated file, an
 * element of unknown size it can't step into, a value no recording could
 * have) gives null, and the caller treats null as "length unknown". It never
 * throws, reads through a 64 KB window and seeks past anything bigger, and
 * stops after MAX_STEPS elements, boxes, chunks or samples.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class media_probe {
    /** @var int Elements, boxes, chunks or samples read before giving up, enough for several hours of video. */
    public const MAX_STEPS = 3000000;

    /** @var int Longest length believed, in seconds. Anything longer is a corrupt or hostile header. */
    public const MAX_SECONDS = 86400;

    /** @var int Bytes read from the file at a time. */
    private const WINDOW = 65536;

    /** @var int The largest Ogg page, header and body, in bytes. */
    private const OGG_MAX_PAGE = 65307;

    /** @var int EBML Segment. */
    private const EBML_SEGMENT = 0x18538067;

    /** @var int EBML Info. */
    private const EBML_INFO = 0x1549A966;

    /** @var int EBML Cluster. */
    private const EBML_CLUSTER = 0x1F43B675;

    /** @var int EBML BlockGroup. */
    private const EBML_BLOCKGROUP = 0xA0;

    /** @var int EBML TimecodeScale. */
    private const EBML_TIMECODESCALE = 0x2AD7B1;

    /** @var int EBML Duration. */
    private const EBML_DURATION = 0x4489;

    /** @var int EBML Cluster Timecode. */
    private const EBML_TIMECODE = 0xE7;

    /** @var int EBML SimpleBlock. */
    private const EBML_SIMPLEBLOCK = 0xA3;

    /** @var int EBML Block. */
    private const EBML_BLOCK = 0xA1;

    /** @var resource The open file. */
    private $handle;

    /** @var int The file's size in bytes. */
    private int $size;

    /** @var int The read position. */
    private int $pos = 0;

    /** @var string The bytes read last. */
    private string $buf = '';

    /** @var int Where $buf starts in the file. */
    private int $bufstart = 0;

    /** @var int Steps taken so far. */
    private int $steps = 0;

    /**
     * Hold an open file.
     *
     * @param resource $handle The file, open for reading.
     * @param int $size Its size in bytes.
     */
    private function __construct($handle, int $size) {
        $this->handle = $handle;
        $this->size = $size;
    }

    /**
     * The length of a media file in seconds, or null when it can't be read with confidence.
     *
     * @param string $path The file.
     * @return float|null
     */
    public static function duration_seconds(string $path): ?float {
        $handle = null;
        try {
            if (!is_file($path) || !is_readable($path)) {
                return null;
            }
            $size = (int) filesize($path);
            if ($size < 12) {
                return null;
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                return null;
            }
            $probe = new self($handle, $size);
            $seconds = $probe->detect();
            if ($seconds === null || !is_finite($seconds) || $seconds <= 0 || $seconds > self::MAX_SECONDS) {
                return null;
            }
            return $seconds;
        } catch (\Throwable $e) {
            return null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    /**
     * Pick the reader from the first bytes.
     *
     * @return float|null
     */
    private function detect(): ?float {
        $head = $this->read_at(0, 12);
        if ($head === null) {
            return null;
        }
        if (substr($head, 0, 4) === "\x1A\x45\xDF\xA3") {
            return $this->ebml();
        }
        if (substr($head, 0, 4) === 'OggS') {
            return $this->ogg();
        }
        if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WAVE') {
            return $this->wav();
        }
        if (in_array(substr($head, 4, 4), ['ftyp', 'moov', 'moof', 'styp', 'free', 'skip', 'wide', 'mdat'], true)) {
            return $this->mp4();
        }
        return null;
    }

    /**
     * WebM and Matroska, walked flat.
     *
     * @return float|null
     */
    private function ebml(): ?float {
        $descend = [self::EBML_SEGMENT, self::EBML_INFO, self::EBML_CLUSTER, self::EBML_BLOCKGROUP];
        $scale = 1000000;
        $duration = 0.0;
        $cluster = null;
        $latest = null;
        $this->pos = 0;
        while ($this->pos < $this->size) {
            if (++$this->steps > self::MAX_STEPS) {
                return null;
            }
            $id = $this->ebml_id();
            $size = $id === null ? null : $this->ebml_size();
            if ($id === null || $size === null) {
                return null;
            }
            $start = $this->pos;
            if (in_array($id, $descend, true)) {
                // Step into it rather than over it, so an unknown size doesn't matter.
                if ($size >= 0 && $start + $size > $this->size) {
                    return null;
                }
                if ($id === self::EBML_CLUSTER) {
                    $cluster = null;
                }
                continue;
            }
            if ($size < 0 || $start + $size > $this->size) {
                // An element that can't be stepped over, or one cut short.
                return null;
            }
            if ($id === self::EBML_TIMECODESCALE) {
                $scale = $this->uint($size);
                if ($scale === null || $scale <= 0) {
                    return null;
                }
            } else if ($id === self::EBML_DURATION) {
                $value = $this->ebml_float($size);
                if ($value === null || $value < 0) {
                    return null;
                }
                $duration = $value;
            } else if ($id === self::EBML_TIMECODE) {
                $cluster = $this->uint($size);
                if ($cluster === null) {
                    return null;
                }
            } else if ($id === self::EBML_SIMPLEBLOCK || $id === self::EBML_BLOCK) {
                if ($cluster === null) {
                    return null;
                }
                $relative = $this->block_timecode($size);
                if ($relative === null) {
                    return null;
                }
                $latest = max($latest ?? PHP_INT_MIN, $cluster + $relative);
            }
            $this->pos = $start + $size;
        }
        $units = max((float) ($latest ?? 0), $duration);
        if ($latest === null && $duration <= 0) {
            return null;
        }
        return $units * $scale / 1e9;
    }

    /**
     * An EBML element id, marker bits kept, as Matroska's tables write it.
     *
     * @return int|null
     */
    private function ebml_id(): ?int {
        $first = $this->read(1);
        if ($first === null) {
            return null;
        }
        $byte = ord($first);
        $length = $this->vint_length($byte);
        if ($length === 0 || $length > 4) {
            return null;
        }
        $rest = $length > 1 ? $this->read($length - 1) : '';
        if ($rest === null) {
            return null;
        }
        $id = $byte;
        for ($i = 0; $i < $length - 1; $i++) {
            $id = ($id << 8) | ord($rest[$i]);
        }
        return $id;
    }

    /**
     * An EBML element size, -1 for unknown.
     *
     * @return int|null
     */
    private function ebml_size(): ?int {
        $first = $this->read(1);
        if ($first === null) {
            return null;
        }
        $byte = ord($first);
        $length = $this->vint_length($byte);
        if ($length === 0) {
            return null;
        }
        $rest = $length > 1 ? $this->read($length - 1) : '';
        if ($rest === null) {
            return null;
        }
        $mask = (1 << (8 - $length)) - 1;
        $value = $byte & $mask;
        $allones = $value === $mask;
        for ($i = 0; $i < $length - 1; $i++) {
            $value = ($value << 8) | ord($rest[$i]);
            $allones = $allones && ord($rest[$i]) === 0xFF;
        }
        return $allones ? -1 : $value;
    }

    /**
     * How many bytes a variable length integer takes, from its first byte, 0 when invalid.
     *
     * @param int $byte The first byte.
     * @return int
     */
    private function vint_length(int $byte): int {
        for ($length = 1; $length <= 8; $length++) {
            if ($byte & (0x80 >> ($length - 1))) {
                return $length;
            }
        }
        return 0;
    }

    /**
     * An EBML float, 4 or 8 bytes, big endian.
     *
     * @param int $size Its size.
     * @return float|null
     */
    private function ebml_float(int $size): ?float {
        if ($size === 0) {
            return 0.0;
        }
        if ($size !== 4 && $size !== 8) {
            return null;
        }
        $bytes = $this->read($size);
        if ($bytes === null) {
            return null;
        }
        $value = unpack($size === 4 ? 'G' : 'E', $bytes)[1];
        return is_finite($value) ? (float) $value : null;
    }

    /**
     * A block's timecode relative to its cluster: the track number is skipped, then a signed 16 bit value.
     *
     * @param int $size The block's size.
     * @return int|null
     */
    private function block_timecode(int $size): ?int {
        $first = $this->read(1);
        if ($first === null) {
            return null;
        }
        $length = $this->vint_length(ord($first));
        if ($length === 0 || $length + 2 > $size) {
            return null;
        }
        $this->pos += $length - 1;
        $bytes = $this->read(2);
        if ($bytes === null) {
            return null;
        }
        $value = unpack('n', $bytes)[1];
        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    /**
     * MP4 and M4A, plain or fragmented.
     *
     * @return float|null
     */
    private function mp4(): ?float {
        $descend = ['moov', 'trak', 'mdia', 'mvex', 'moof', 'traf'];
        $movie = 0.0;
        $tracks = [];
        $current = 0;
        $traf = null;
        $ends = [];
        $this->pos = 0;
        while ($this->pos < $this->size) {
            if (++$this->steps > self::MAX_STEPS) {
                return null;
            }
            $start = $this->pos;
            $header = $this->read(8);
            if ($header === null) {
                return null;
            }
            $size = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);
            if ($size === 1) {
                $large = $this->read(8);
                if ($large === null) {
                    return null;
                }
                $size = unpack('J', $large)[1];
            } else if ($size === 0) {
                $size = $this->size - $start;
            }
            $body = $this->pos;
            $end = $start + $size;
            if ($size < $body - $start || $end > $this->size) {
                return null;
            }
            if (in_array($type, $descend, true)) {
                if ($type === 'traf') {
                    $traf = null;
                }
                continue;
            }
            $length = $end - $body;
            if ($type === 'mvhd') {
                $values = $this->full_box_times($length);
                if ($values === null) {
                    return null;
                }
                [$timescale, $duration] = $values;
                if ($timescale > 0 && $duration > 0) {
                    $movie = $duration / $timescale;
                }
            } else if ($type === 'tkhd') {
                $current = $this->tkhd_track($length);
                if ($current === null) {
                    return null;
                }
            } else if ($type === 'mdhd') {
                $values = $this->full_box_times($length);
                if ($values === null || $values[0] <= 0) {
                    return null;
                }
                $tracks[$current]['timescale'] = $values[0];
                $tracks[$current]['duration'] = $values[1];
            } else if ($type === 'trex') {
                $bytes = $length >= 24 ? $this->read(24) : null;
                if ($bytes === null) {
                    return null;
                }
                $fields = unpack('Nflags/Ntrack/Nindex/Nduration', $bytes);
                $tracks[$fields['track']]['trexduration'] = $fields['duration'];
            } else if ($type === 'tfhd') {
                $traf = $this->tfhd($length, $tracks, $ends);
                if ($traf === null) {
                    return null;
                }
            } else if ($type === 'tfdt') {
                if ($traf === null) {
                    return null;
                }
                $bytes = $length >= 8 ? $this->read(4) : null;
                if ($bytes === null) {
                    return null;
                }
                $version = ord($bytes[0]);
                $time = $version === 1 ? $this->read(8) : $this->read(4);
                if ($time === null) {
                    return null;
                }
                $traf['time'] = unpack($version === 1 ? 'J' : 'N', $time)[1];
            } else if ($type === 'trun') {
                if ($traf === null) {
                    return null;
                }
                $added = $this->trun($length, (int) $traf['defaultduration']);
                if ($added === null) {
                    return null;
                }
                $traf['time'] += $added;
                $track = $traf['track'];
                $ends[$track] = max($ends[$track] ?? 0, $traf['time']);
            }
            $this->pos = $end;
        }

        $longest = $movie;
        foreach ($tracks as $id => $track) {
            $timescale = (int) ($track['timescale'] ?? 0);
            if ($timescale <= 0) {
                continue;
            }
            $longest = max($longest, (int) ($track['duration'] ?? 0) / $timescale, ($ends[$id] ?? 0) / $timescale);
        }
        return $longest > 0 ? $longest : null;
    }

    /**
     * A full box's timescale and duration, as mvhd and mdhd both lay them out.
     *
     * @param int $length The box body's length.
     * @return array|null [timescale, duration], duration 0 when the box says it's unknown.
     */
    private function full_box_times(int $length): ?array {
        $first = $length >= 4 ? $this->read(4) : null;
        if ($first === null) {
            return null;
        }
        if (ord($first[0]) === 1) {
            $bytes = $length >= 32 ? $this->read(28) : null;
            if ($bytes === null) {
                return null;
            }
            $timescale = unpack('N', substr($bytes, 16, 4))[1];
            $duration = unpack('J', substr($bytes, 20, 8))[1];
            $unknown = $duration === -1;
        } else {
            $bytes = $length >= 20 ? $this->read(16) : null;
            if ($bytes === null) {
                return null;
            }
            $timescale = unpack('N', substr($bytes, 8, 4))[1];
            $duration = unpack('N', substr($bytes, 12, 4))[1];
            $unknown = $duration === 0xFFFFFFFF;
        }
        return [$timescale, $unknown || $duration < 0 ? 0 : $duration];
    }

    /**
     * The track id in a track header.
     *
     * @param int $length The box body's length.
     * @return int|null
     */
    private function tkhd_track(int $length): ?int {
        $first = $length >= 4 ? $this->read(4) : null;
        if ($first === null) {
            return null;
        }
        $skip = ord($first[0]) === 1 ? 16 : 8;
        if ($length < 4 + $skip + 4) {
            return null;
        }
        $this->pos += $skip;
        $bytes = $this->read(4);
        return $bytes === null ? null : unpack('N', $bytes)[1];
    }

    /**
     * A track fragment header: which track, its default sample duration, and where its decode time stands.
     *
     * @param int $length The box body's length.
     * @param array $tracks Track id => what moov said about it.
     * @param array $ends Track id => the latest decode time seen so far.
     * @return array|null ['track', 'defaultduration', 'time']
     */
    private function tfhd(int $length, array $tracks, array $ends): ?array {
        $bytes = $length >= 8 ? $this->read(8) : null;
        if ($bytes === null) {
            return null;
        }
        $flags = unpack('N', $bytes)[1] & 0xFFFFFF;
        $track = unpack('N', substr($bytes, 4, 4))[1];
        $offset = 8;
        $offset += ($flags & 0x1) ? 8 : 0;
        $offset += ($flags & 0x2) ? 4 : 0;
        $duration = (int) ($tracks[$track]['trexduration'] ?? 0);
        if ($flags & 0x8) {
            if ($length < $offset + 4) {
                return null;
            }
            $this->pos += $offset - 8;
            $value = $this->read(4);
            if ($value === null) {
                return null;
            }
            $duration = unpack('N', $value)[1];
        }
        // Without a tfdt, a fragment starts where the track's last one ended.
        return ['track' => $track, 'defaultduration' => $duration, 'time' => $ends[$track] ?? 0];
    }

    /**
     * The total duration of a track run's samples.
     *
     * @param int $length The box body's length.
     * @param int $default The duration of a sample that doesn't state its own.
     * @return int|null
     */
    private function trun(int $length, int $default): ?int {
        $bytes = $length >= 8 ? $this->read(8) : null;
        if ($bytes === null) {
            return null;
        }
        $flags = unpack('N', $bytes)[1] & 0xFFFFFF;
        $count = unpack('N', substr($bytes, 4, 4))[1];
        $offset = 8 + (($flags & 0x1) ? 4 : 0) + (($flags & 0x4) ? 4 : 0);
        $stride = 0;
        foreach ([0x100, 0x200, 0x400, 0x800] as $bit) {
            $stride += ($flags & $bit) ? 4 : 0;
        }
        if ($offset + $count * $stride > $length) {
            return null;
        }
        if (!($flags & 0x100)) {
            $this->steps += 1;
            return $count * $default;
        }
        $this->pos += $offset - 8;
        $total = 0;
        for ($i = 0; $i < $count; $i++) {
            if (++$this->steps > self::MAX_STEPS) {
                return null;
            }
            $entry = $this->read($stride);
            if ($entry === null) {
                return null;
            }
            $total += unpack('N', substr($entry, 0, 4))[1];
        }
        return $total;
    }

    /**
     * Ogg Opus and Ogg Vorbis: the last page's granule position.
     *
     * @return float|null
     */
    private function ogg(): ?float {
        $first = $this->ogg_page_at(0);
        if ($first === null) {
            return null;
        }
        $packet = $this->read_at($first['body'], min(30, $first['bodylength']));
        if ($packet === null) {
            return null;
        }
        if (substr($packet, 0, 8) === 'OpusHead' && strlen($packet) >= 12) {
            // Opus granules always count 48 kHz samples, after the pre-skip.
            $rate = 48000;
            $preskip = unpack('v', substr($packet, 10, 2))[1];
        } else if (substr($packet, 0, 7) === "\x01vorbis" && strlen($packet) >= 16) {
            $rate = unpack('V', substr($packet, 12, 4))[1];
            $preskip = 0;
        } else {
            return null;
        }
        if ($rate <= 0) {
            return null;
        }

        // The last page must end exactly at the end of the file; otherwise the
        // file was cut short. 'OggS' can occur inside audio, so every match in
        // the tail is tried, last first.
        $tailstart = max(0, $this->size - self::OGG_MAX_PAGE);
        $tail = $this->read_at($tailstart, $this->size - $tailstart);
        if ($tail === null) {
            return null;
        }
        $at = strlen($tail);
        while (($at = strrpos(substr($tail, 0, $at), 'OggS')) !== false) {
            if (++$this->steps > self::MAX_STEPS) {
                return null;
            }
            $page = $this->ogg_page_at($tailstart + $at);
            if ($page !== null && $page['body'] + $page['bodylength'] === $this->size && $page['serial'] === $first['serial']) {
                if ($page['granule'] < 0) {
                    return null;
                }
                return max(0, $page['granule'] - $preskip) / $rate;
            }
        }
        return null;
    }

    /**
     * An Ogg page header at an offset.
     *
     * @param int $offset Where the page starts.
     * @return array|null ['granule', 'serial', 'body', 'bodylength']
     */
    private function ogg_page_at(int $offset): ?array {
        $header = $this->read_at($offset, 27);
        if ($header === null || substr($header, 0, 4) !== 'OggS' || ord($header[4]) !== 0) {
            return null;
        }
        $segments = ord($header[26]);
        $table = $segments > 0 ? $this->read_at($offset + 27, $segments) : '';
        if ($table === null) {
            return null;
        }
        $length = 0;
        for ($i = 0; $i < $segments; $i++) {
            $length += ord($table[$i]);
        }
        return [
            'granule' => unpack('q', substr($header, 6, 8))[1],
            'serial' => unpack('V', substr($header, 14, 4))[1],
            'body' => $offset + 27 + $segments,
            'bodylength' => $length,
        ];
    }

    /**
     * WAV: the data chunk's size over the byte rate.
     *
     * @return float|null
     */
    private function wav(): ?float {
        $byterate = 0;
        $this->pos = 12;
        while ($this->pos + 8 <= $this->size) {
            if (++$this->steps > self::MAX_STEPS) {
                return null;
            }
            $header = $this->read(8);
            if ($header === null) {
                return null;
            }
            $id = substr($header, 0, 4);
            $size = unpack('V', substr($header, 4, 4))[1];
            $start = $this->pos;
            if ($id === 'fmt ') {
                $fmt = $size >= 16 ? $this->read(16) : null;
                if ($fmt === null) {
                    return null;
                }
                $byterate = unpack('V', substr($fmt, 8, 4))[1];
            } else if ($id === 'data') {
                if ($byterate <= 0 || $start + $size > $this->size) {
                    return null;
                }
                return $size / $byterate;
            }
            // Chunks are padded to an even length.
            $this->pos = $start + $size + ($size % 2);
        }
        return null;
    }

    /**
     * An unsigned big endian integer of up to 8 bytes.
     *
     * @param int $size Its size.
     * @return int|null
     */
    private function uint(int $size): ?int {
        if ($size === 0) {
            return 0;
        }
        if ($size > 8) {
            return null;
        }
        $bytes = $this->read($size);
        if ($bytes === null) {
            return null;
        }
        $value = 0;
        for ($i = 0; $i < $size; $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
        }
        return $value < 0 ? null : $value;
    }

    /**
     * Read bytes at the position and move past them, or null when the file ends first.
     *
     * @param int $length How many, at most WINDOW.
     * @return string|null
     */
    private function read(int $length): ?string {
        $bytes = $this->read_at($this->pos, $length);
        if ($bytes !== null) {
            $this->pos += $length;
        }
        return $bytes;
    }

    /**
     * Read bytes at an offset through the window, or null when the file ends first.
     *
     * @param int $offset Where.
     * @param int $length How many, at most OGG_MAX_PAGE.
     * @return string|null
     */
    private function read_at(int $offset, int $length): ?string {
        if ($length < 0 || $length > max(self::WINDOW, self::OGG_MAX_PAGE) || $offset < 0 || $offset + $length > $this->size) {
            return null;
        }
        if ($length === 0) {
            return '';
        }
        $bufend = $this->bufstart + strlen($this->buf);
        if ($offset < $this->bufstart || $offset + $length > $bufend) {
            if (fseek($this->handle, $offset) !== 0) {
                return null;
            }
            $buf = fread($this->handle, max($length, self::WINDOW));
            if ($buf === false) {
                return null;
            }
            $this->buf = $buf;
            $this->bufstart = $offset;
            if (strlen($buf) < $length) {
                return null;
            }
        }
        return substr($this->buf, $offset - $this->bufstart, $length);
    }
}
