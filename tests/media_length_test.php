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

use mod_presenterai\local\ai\ai_exception;
use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\gemini_stt_client;
use mod_presenterai\local\ai\http_client;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\media_length;
use mod_presenterai\local\scorer;
use mod_presenterai\local\transcription_source;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');
require_once(__DIR__ . '/media_probe_test.php');

/**
 * A recording longer than its activity allows is never paid for (0.10.1).
 *
 * The file is measured before any AI call, by ffmpeg (here a stand in that
 * writes the progress file) or, without it, by media_probe. On Gemini the
 * audio tokens it counted are the backstop. Long files are WAVs at 100 bytes a
 * second, so 80 seconds is 8 KB.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\media_length
 * @covers     \mod_presenterai\local\transcription_source
 * @covers     \mod_presenterai\local\scorer
 */
final class media_length_test extends \advanced_testcase {
    /** @var string A transcript long enough to score. */
    private const TRANSCRIPT = 'Good afternoon. Today I will explain how wind turbines turn moving air into electricity, '
        . 'why their blades are shaped the way they are, and what that means for the cost of power.';

    /** @var \stdClass The activity, 10 seconds long (the shortest allowed), so its limit is 70. */
    private \stdClass $instance;

    /** @var \context_module Its context. */
    private \context_module $context;

    /** @var \stdClass The learner. */
    private \stdClass $learner;

    /**
     * One activity with a 10 second limit and a learner.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        transcription_source::set_test_runner(null);
        http_client::set_test_handler(null);
        $course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $course->id,
            'grade' => 100,
            'mode' => 'audio',
            'maxseconds' => 10,
        ]);
        $this->context = \context_module::instance($this->instance->cmid);
        $this->learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
    }

    /**
     * Never leave a double behind.
     *
     * @return void
     */
    protected function tearDown(): void {
        transcription_source::set_test_runner(null);
        route_resolver::reset_test_doubles();
        http_client::set_test_handler(null);
        parent::tearDown();
    }

    /**
     * A finished audio attempt with these bytes on the File API.
     *
     * @param string $bytes The recording.
     * @param string $ext Its extension.
     * @param int $claimed The length the browser claimed.
     * @return \stdClass
     */
    private function attempt(string $bytes, string $ext, int $claimed = 30): \stdClass {
        $key = random_string(12) . '.' . $ext;
        $rec = $this->getDataGenerator()->get_plugin_generator('mod_presenterai')->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $this->learner->id,
            'mode' => 'audio',
            'storagekey' => $key,
            'sizebytes' => strlen($bytes),
            'durationseconds' => $claimed,
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'mod_presenterai',
            'filearea' => 'recording',
            'itemid' => $rec->id,
            'filepath' => '/',
            'filename' => $key,
        ], $bytes);
        return $rec;
    }

    /**
     * An ffmpeg stand in that reports a length through the progress file, or fails.
     *
     * @param int|null $micros The out_time to report, null to fail.
     * @param array $calls Each call's arguments, collected.
     * @param string $field out_time_us or out_time_ms.
     * @return callable
     */
    private static function ffmpeg(?int $micros, array &$calls, string $field = 'out_time_us'): callable {
        return function (array $args) use ($micros, &$calls, $field): int {
            $calls[] = $args;
            if ($micros === null) {
                return 1;
            }
            $progress = $args[array_search('-progress', $args, true) + 1];
            file_put_contents($progress, "frame=0\n{$field}=1000000\nprogress=continue\n{$field}={$micros}\nprogress=end\n");
            return 0;
        };
    }

    /**
     * The scorer's run, its mtrace line returned.
     *
     * @param int $id The recording.
     * @return string
     */
    private function score(int $id): string {
        ob_start();
        try {
            scorer::score($id, false);
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }

    /**
     * The row as stored.
     *
     * @param int $id The recording.
     * @return \stdClass
     */
    private function reload(int $id): \stdClass {
        global $DB;
        return $DB->get_record('presenterai_recording', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Call prepare() and return the too_long exception it throws.
     *
     * @param \stdClass $rec The recording.
     * @return ai_exception
     */
    private function too_long(\stdClass $rec): ai_exception {
        try {
            transcription_source::prepare($rec, 0, media_length::limit_seconds($this->instance));
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::TOO_LONG, $e->reason);
            $this->assertFalse($e->transient);
            return $e;
        }
        $this->fail('An over-long recording was prepared for sending.');
    }

    /**
     * Without ffmpeg the container is read, and an over-long file is refused.
     *
     * @return void
     */
    public function test_prepare_refuses_too_long_without_ffmpeg(): void {
        $this->assertSame('', transcription_source::ffmpeg_path());
        $this->assertSame(70, media_length::limit_seconds($this->instance));

        $e = $this->too_long($this->attempt(media_probe_test::wav(100, 8000), 'wav'));
        $this->assertSame(80, $e->seconds);
        $this->assertFalse(ai_exception::is_transient_reason(ai_exception::TOO_LONG));
    }

    /**
     * With ffmpeg its decoded length decides, and when it fails the container is read.
     *
     * @return void
     */
    public function test_prepare_refuses_too_long_with_ffmpeg(): void {
        $calls = [];
        transcription_source::set_test_runner(self::ffmpeg(75000000, $calls));
        $e = $this->too_long($this->attempt('not really audio', 'webm'));
        $this->assertSame(75, $e->seconds);
        $this->assertCount(1, $calls, 'Only the length was asked for; nothing was cut.');
        foreach (['-vn', '-f', 'null', '-progress'] as $arg) {
            $this->assertContains($arg, $calls[0]);
        }

        // When ffmpeg can't read it, the container says 80 seconds.
        $calls = [];
        transcription_source::set_test_runner(self::ffmpeg(null, $calls));
        $this->assertSame(80, $this->too_long($this->attempt(media_probe_test::wav(100, 8000), 'wav'))->seconds);
    }

    /**
     * A file within the limit, or one whose length can't be told, goes through with its measure.
     *
     * @return void
     */
    public function test_prepare_passes_in_limit_and_unknown(): void {
        $limit = media_length::limit_seconds($this->instance);

        $prepared = transcription_source::prepare($this->attempt(media_probe_test::wav(100, 3000), 'wav'), 0, $limit);
        $this->assertSame(30, $prepared['seconds']);
        $this->assertCount(1, $prepared['files']);

        $prepared = transcription_source::prepare($this->attempt('not really webm', 'webm'), 0, $limit);
        $this->assertNull($prepared['seconds']);
        $this->assertCount(1, $prepared['files']);

        // No limit, no refusal.
        $prepared = transcription_source::prepare($this->attempt(media_probe_test::wav(100, 8000), 'wav'), 0);
        $this->assertSame(80, $prepared['seconds']);
    }

    /**
     * measure() rounds up, and reads out_time_ms as microseconds too.
     *
     * @return void
     */
    public function test_measure_reads_the_progress_file(): void {
        $path = make_request_directory() . '/a.webm';
        file_put_contents($path, 'not really webm');
        $calls = [];
        transcription_source::set_test_runner(self::ffmpeg(3500000, $calls, 'out_time_ms'));
        $this->assertSame(4, media_length::measure($path));
        transcription_source::set_test_runner(self::ffmpeg(null, $calls));
        $this->assertNull(media_length::measure($path));
    }

    /**
     * The real ffmpeg, when this machine has one, agrees with the container.
     *
     * @return void
     */
    public function test_measure_with_real_ffmpeg(): void {
        $binary = '';
        foreach (['/opt/homebrew/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/usr/bin/ffmpeg'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                $binary = $candidate;
                break;
            }
        }
        if ($binary === '') {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
        set_config('ffmpegpath', $binary, 'mod_presenterai');

        $seconds = media_length::measure(__DIR__ . '/fixtures/media/tone-live.webm');
        $this->assertContains($seconds, [4, 5]);
        $path = make_request_directory() . '/a.webm';
        file_put_contents($path, 'not really webm');
        $this->assertNull(media_length::measure($path));
    }

    /**
     * correct() stores a measure more than 2 seconds off, or any measure when told to.
     *
     * @return void
     */
    public function test_correct(): void {
        $rec = $this->attempt('x', 'webm', 30);
        media_length::correct($rec, 32);
        media_length::correct($rec, null);
        $this->assertSame(30, (int) $this->reload((int) $rec->id)->durationseconds);
        media_length::correct($rec, 40);
        $this->assertSame(40, (int) $rec->durationseconds);
        $this->assertSame(40, (int) $this->reload((int) $rec->id)->durationseconds);
        media_length::correct($rec, 41, true);
        $this->assertSame(41, (int) $this->reload((int) $rec->id)->durationseconds);
    }

    /**
     * The scorer fails a measured over-long attempt as too_long, with no AI call, and stores the real length.
     *
     * @return void
     */
    public function test_scorer_fails_too_long_before_any_call(): void {
        $stt = scorer_test::fake_stt([self::TRANSCRIPT]);
        $client = scorer_test::fake_client([]);
        route_resolver::set_test_stt($stt);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->attempt(media_probe_test::wav(100, 8000), 'wav', 60);

        $out = $this->score((int) $rec->id);

        $this->assertStringContainsString('too_long', $out);
        $this->assertSame([], $stt->calls, 'The over-long recording was transcribed.');
        $this->assertSame([], $client->calls, 'The over-long recording was scored.');
        $after = $this->reload((int) $rec->id);
        $this->assertSame('failed', $after->status);
        $this->assertSame(80, (int) $after->durationseconds, 'The row kept the browser\'s length.');
        $this->assertTrue(media_length::failed_too_long($after, $this->instance));
    }

    /**
     * A Gemini transcription that counted too much audio is logged, then fails the attempt with no scoring call.
     *
     * @return void
     */
    public function test_scorer_token_backstop(): void {
        global $DB;

        $requests = 0;
        http_client::set_test_handler(function () use (&$requests) {
            $requests++;
            return ['status' => 200, 'body' => json_encode([
                'candidates' => [['content' => ['parts' => [['text' => self::TRANSCRIPT]]], 'finishReason' => 'STOP']],
                'usageMetadata' => [
                    'promptTokenCount' => 3300, 'candidatesTokenCount' => 60,
                    'promptTokensDetails' => [
                        ['modality' => 'TEXT', 'tokenCount' => 100],
                        ['modality' => 'AUDIO', 'tokenCount' => 3200],
                    ],
                ],
            ])];
        });
        route_resolver::set_test_stt(new gemini_stt_client(new gemini_audio_client('k', 'gemini-3.1-flash-lite')));
        $client = scorer_test::fake_client([]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        // The container can't be read, so the length is unknown until Gemini has heard it.
        $rec = $this->attempt('not really webm', 'webm', 30);

        $out = $this->score((int) $rec->id);

        $this->assertStringContainsString('too_long', $out);
        $this->assertSame(1, $requests, 'Exactly one transcription call.');
        $this->assertSame([], $client->calls, 'The attempt was scored after the backstop tripped.');
        $after = $this->reload((int) $rec->id);
        $this->assertSame('failed', $after->status);
        $this->assertSame('', (string) $after->transcript);
        // 3200 tokens at 32 a second is 100 seconds.
        $this->assertSame(100, (int) $after->durationseconds);
        $usage = $DB->get_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'transcribe']);
        $this->assertCount(1, $usage, 'The spend was not logged.');
        $this->assertSame(3300, (int) reset($usage)->prompttokens);
        $this->assertSame(100, (int) reset($usage)->audioseconds);
    }

    /**
     * Within the limit, Gemini's count corrects a length the file couldn't tell, and scoring goes on.
     *
     * @return void
     */
    public function test_scorer_token_count_corrects_the_length(): void {
        global $DB;

        $DB->set_field('presenterai', 'maxseconds', 300, ['id' => $this->instance->id]);
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => self::TRANSCRIPT]]], 'finishReason' => 'STOP']],
            'usageMetadata' => [
                'promptTokenCount' => 1700, 'candidatesTokenCount' => 60,
                'promptTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 1600]],
            ],
        ])]);
        route_resolver::set_test_stt(new gemini_stt_client(new gemini_audio_client('k', 'gemini-3.1-flash-lite')));
        $client = scorer_test::fake_client([scorer_test::answer($this->default_scores())]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->attempt('not really webm', 'webm', 30);

        $this->score((int) $rec->id);

        $after = $this->reload((int) $rec->id);
        $this->assertSame('scored', $after->status);
        $this->assertSame(50, (int) $after->durationseconds);
        $this->assertCount(1, $client->calls);
    }

    /**
     * Every default criterion at 4, assessed, for scorer_test::answer().
     *
     * @return array
     */
    private function default_scores(): array {
        $scores = [];
        foreach (\mod_presenterai\local\rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [4, true];
        }
        return $scores;
    }
}
