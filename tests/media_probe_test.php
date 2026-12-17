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

namespace mod_presenterai;

use mod_presenterai\local\media_probe;

/**
 * Reading a recording's length from its container.
 *
 * The fixtures in tests/fixtures/media are short tones (and two tiny videos)
 * made with ffmpeg; the expected lengths are what ffprobe reports for them.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\media_probe
 */
final class media_probe_test extends \basic_testcase {
    /** @var float How far from ffprobe's length a reading may be, in seconds. */
    private const TOLERANCE = 0.25;

    /**
     * A fixture's path.
     *
     * @param string $name The file name.
     * @return string
     */
    private static function fixture(string $name): string {
        return __DIR__ . '/fixtures/media/' . $name;
    }

    /**
     * Write bytes to a temporary file.
     *
     * @param string $bytes The content.
     * @param string $ext The extension.
     * @return string The path.
     */
    private static function temp(string $bytes, string $ext): string {
        $path = make_request_directory() . '/probe.' . $ext;
        file_put_contents($path, $bytes);
        return $path;
    }

    /**
     * A WAV file of 8 bit mono audio at a sample rate, so a long one stays small.
     *
     * @param int $rate Samples (and bytes) per second.
     * @param int $samples How many samples.
     * @return string The bytes.
     */
    public static function wav(int $rate, int $samples): string {
        $fmt = pack('vvVVvv', 1, 1, $rate, $rate, 1, 8);
        $data = str_repeat("\x80", $samples);
        $padding = $samples % 2 ? "\x00" : '';
        $body = 'WAVE' . 'fmt ' . pack('V', 16) . $fmt . 'data' . pack('V', $samples) . $data . $padding;
        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /**
     * The fixtures and their lengths as ffprobe reads them.
     *
     * @return array
     */
    public static function fixtures(): array {
        return [
            'webm opus' => ['tone.webm', 4.008],
            // The ffprobe tool gives no duration for this one: its Segment has an unknown size and Info has none.
            'webm live' => ['tone-live.webm', 4.0],
            'webm video' => ['video.webm', 3.008],
            'm4a' => ['tone.m4a', 4.0],
            'fragmented mp4' => ['tone-frag.mp4', 4.064],
            'fragmented video mp4' => ['video-frag.mp4', 3.2],
            'ogg opus' => ['tone.ogg', 4.0065],
        ];
    }

    /**
     * Each container is read to within TOLERANCE of ffprobe.
     *
     * @dataProvider fixtures
     * @param string $name The fixture.
     * @param float $expected ffprobe's length.
     * @return void
     */
    public function test_fixture_lengths(string $name, float $expected): void {
        $seconds = media_probe::duration_seconds(self::fixture($name));
        $this->assertNotNull($seconds, $name . ' could not be read.');
        $this->assertEqualsWithDelta($expected, $seconds, self::TOLERANCE);
    }

    /**
     * A file cut short by one byte gives null rather than a length too short.
     *
     * @dataProvider fixtures
     * @param string $name The fixture.
     * @param float $expected ffprobe's length, unused.
     * @return void
     */
    public function test_truncated_is_unknown(string $name, float $expected): void {
        $bytes = (string) file_get_contents(self::fixture($name));
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $this->assertNull(media_probe::duration_seconds(self::temp(substr($bytes, 0, -1), $ext)));
        $this->assertNull(media_probe::duration_seconds(self::temp(substr($bytes, 0, intdiv(strlen($bytes), 2)), $ext)));
    }

    /**
     * Clusters of unknown size, as MediaRecorder writes them, are walked into.
     *
     * @return void
     */
    public function test_webm_clusters_of_unknown_size(): void {
        $bytes = (string) file_get_contents(self::fixture('tone-live.webm'));
        $patched = 0;
        $offset = 0;
        while (($at = strpos($bytes, "\x1F\x43\xB6\x75", $offset)) !== false) {
            // A size of all ones in its own length means "unknown": 0xFF in one byte, 0x7FFF in two.
            $first = ord($bytes[$at + 4]);
            if ($first & 0x80) {
                $bytes[$at + 4] = "\xFF";
            } else {
                $this->assertSame(0x40, $first & 0xC0, 'A cluster size longer than two bytes.');
                $bytes[$at + 4] = "\x7F";
                $bytes[$at + 5] = "\xFF";
            }
            $patched++;
            $offset = $at + 5;
        }
        $this->assertGreaterThan(0, $patched);

        $seconds = media_probe::duration_seconds(self::temp($bytes, 'webm'));
        $this->assertEqualsWithDelta(4.0, (float) $seconds, self::TOLERANCE);
    }

    /**
     * Info's Duration wins when it is larger than the last block, and an absurd one gives null.
     *
     * @return void
     */
    public function test_webm_duration_element(): void {
        $bytes = (string) file_get_contents(self::fixture('tone.webm'));
        $at = strpos($bytes, "\x44\x89\x88");
        $this->assertNotFalse($at, 'The fixture has no 8 byte Duration.');

        // Durations are in TimecodeScale units, milliseconds here.
        $longer = substr_replace($bytes, pack('E', 9000.0), $at + 3, 8);
        $this->assertEqualsWithDelta(9.0, (float) media_probe::duration_seconds(self::temp($longer, 'webm')), 0.001);

        $absurd = substr_replace($bytes, pack('E', 1e12), $at + 3, 8);
        $this->assertNull(media_probe::duration_seconds(self::temp($absurd, 'webm')));
    }

    /**
     * WAV is the data size over the byte rate.
     *
     * @return void
     */
    public function test_wav(): void {
        $this->assertEqualsWithDelta(70.0, (float) media_probe::duration_seconds(self::temp(self::wav(100, 7000), 'wav')), 0.001);
        $this->assertEqualsWithDelta(1.5, (float) media_probe::duration_seconds(self::temp(self::wav(8000, 12000), 'wav')), 0.001);
        $cut = substr(self::wav(100, 7000), 0, 3000);
        $this->assertNull(media_probe::duration_seconds(self::temp($cut, 'wav')));
    }

    /**
     * Anything else, or nothing, is unknown, and nothing throws.
     *
     * @return void
     */
    public function test_garbage_is_unknown(): void {
        $this->assertNull(media_probe::duration_seconds(self::temp('not really webm', 'webm')));
        $this->assertNull(media_probe::duration_seconds(self::temp(random_bytes(4096), 'webm')));
        $this->assertNull(media_probe::duration_seconds(self::temp('', 'webm')));
        $this->assertNull(media_probe::duration_seconds('/nonexistent/presenterai/a.webm'));
        // A plausible header with nothing after it.
        $this->assertNull(media_probe::duration_seconds(self::temp("\x1A\x45\xDF\xA3\x80" . str_repeat("\x00", 20), 'webm')));
        $this->assertNull(media_probe::duration_seconds(self::temp(pack('N', 16) . 'ftypisom' . 'abcd', 'mp4')));
        $this->assertNull(media_probe::duration_seconds(self::temp('OggS' . str_repeat("\x00", 40), 'ogg')));
        // A box that claims more than the file holds.
        $overlong = pack('N', 16) . 'ftypisom' . pack('N', 0x7FFFFFFF) . 'moov';
        $this->assertNull(media_probe::duration_seconds(self::temp($overlong, 'mp4')));
    }
}
