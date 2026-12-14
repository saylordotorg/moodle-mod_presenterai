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

use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\http_client;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\audio_criteria;
use mod_presenterai\local\rubric_manager;
use mod_presenterai\local\score_manager;
use mod_presenterai\local\scorer;
use mod_presenterai\output\attempt_row;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/scorer_test.php');
require_once(__DIR__ . '/speech_metrics_test.php');

/**
 * Criteria judged from the recording's audio (0.9.0, D36), end to end through the scorer.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\audio_criteria
 * @covers     \mod_presenterai\local\scorer
 * @covers     \mod_presenterai\local\speech_metrics
 */
final class audio_criteria_test extends \advanced_testcase {
    /** @var string A transcript long enough to score. */
    private const TRANSCRIPT = 'Picture this. It is three in the morning and the deadline is in six hours. '
        . 'Today I will convince you to protect seven to nine hours of sleep.';

    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \stdClass The learner. */
    private \stdClass $learner;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /** @var array The persuasive preset's criteria. */
    private array $criteria;

    /**
     * A persuasive activity on its preset, audio scoring on, a learner.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        $course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $course->id,
            'grade' => 100,
            'ptype' => 'persuasive',
            'preset' => 'persuasive',
            'scoringguidance' => 'A 5 on Introduction opens with a question and a clear proposition.',
        ]);
        $this->ctx = \context_module::instance($this->instance->cmid);
        $this->learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        $this->criteria = rubric_manager::preset_criteria('persuasive', false);
        set_config('audioscoring', 1, 'mod_presenterai');
    }

    /**
     * Never leave a double behind.
     *
     * @return void
     */
    protected function tearDown(): void {
        route_resolver::reset_test_doubles();
        http_client::set_test_handler(null);
        parent::tearDown();
    }

    /**
     * The transcript scoring answer: every criterion at 3.
     *
     * @return string
     */
    private function transcript_answer(): string {
        $scores = [];
        foreach ($this->criteria as $criterion) {
            $scores[$criterion['name']] = [3, true];
        }
        return scorer_test::answer($scores);
    }

    /**
     * An audio only attempt with a transcript, its media on the File API.
     *
     * @param string $mode The recording's mode.
     * @param string $content The media file's content.
     * @param string $ext The media file's extension.
     * @return \stdClass
     */
    private function recording(string $mode = 'audio', string $content = 'not really webm', string $ext = 'webm'): \stdClass {
        $key = random_string(16) . '.' . $ext;
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $this->learner->id,
            'storagekey' => $key,
            'mode' => $mode,
            'durationseconds' => 200,
            'transcript' => self::TRANSCRIPT,
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id,
            'component' => 'mod_presenterai',
            'filearea' => 'recording',
            'itemid' => $rec->id,
            'filepath' => '/',
            'filename' => $key,
        ], $content);
        return $rec;
    }

    /**
     * Run the scorer quietly.
     *
     * @param int $id The recording.
     * @return string What it printed.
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
     * The stored criterion named Delivery.
     *
     * @param int $recid The recording.
     * @return array
     */
    private function delivery(int $recid): array {
        foreach (score_manager::decode_criteria(score_manager::current_score($recid)) as $criterion) {
            if ($criterion['name'] === 'Delivery') {
                return $criterion;
            }
        }
        $this->fail('No Delivery criterion stored.');
    }

    /**
     * The audio answer replaces Delivery's transcript score, marked as audio and provisional, and its spend is logged.
     *
     * @return void
     */
    public function test_delivery_scored_from_audio(): void {
        global $DB;

        $client = scorer_test::fake_client([$this->transcript_answer()]);
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        route_resolver::set_test_audio(new gemini_audio_client('k', 'gemini-3.1-flash-lite'));
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'delivery', 'score' => 5, 'feedback' => 'Your pace varied well in your opening.', 'assessed' => true],
                ['name' => 'Introduction', 'score' => 1, 'feedback' => 'Not mine to score.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 6000, 'candidatesTokenCount' => 120,
                'promptTokensDetails' => [
                    ['modality' => 'AUDIO', 'tokenCount' => 5000],
                    ['modality' => 'TEXT', 'tokenCount' => 1000],
                ]],
        ])]);
        $rec = $this->recording();

        $out = $this->score((int) $rec->id);

        // No ffmpeg on this site: the call is made as before 0.9.1, with no measured facts, and the log says so (D41).
        $this->assertStringContainsString('without measured pace, pauses and fillers (no ffmpeg)', $out);
        // The main prompt carries the guidance; the audio prompt the Delivery levels, the fairness rule and the transcript.
        $this->assertStringContainsString('INSTRUCTOR SCORING GUIDANCE', $client->calls[0][0]);
        $this->assertStringContainsString('opens with a question', $client->calls[0][0]);
        $body = json_decode(http_client::last_requests()[0]['body'], true);
        $system = $body['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('LISTENING', $system);
        $this->assertStringContainsString('- Delivery: ', $system);
        $this->assertStringNotContainsString('- Introduction: ', $system);
        $this->assertStringContainsString('An accent is not a clarity problem', $system);
        $this->assertStringContainsString(self::TRANSCRIPT, $body['contents'][0]['parts'][1]['text']);
        $this->assertSame('audio/webm', $body['contents'][0]['parts'][0]['inline_data']['mime_type']);
        $this->assertStringNotContainsString('MEASURED FACTS', $system);

        $delivery = $this->delivery((int) $rec->id);
        $this->assertArrayNotHasKey('metrics', $delivery);
        $this->assertSame(5, $delivery['score']);
        $this->assertSame('Your pace varied well in your opening.', $delivery['feedback']);
        $this->assertSame('audio', $delivery['basis']);
        $this->assertTrue($delivery['provisional']);
        $this->assertSame('Excellent', $delivery['level']);
        $this->assertSame(get_string('feedback_basis_audio_provisional', 'mod_presenterai'), attempt_row::basis_text($delivery));

        // Only Delivery was taken from the audio answer.
        $stored = score_manager::decode_criteria(score_manager::current_score((int) $rec->id));
        $this->assertSame(3, $stored[0]['score']);
        $this->assertArrayNotHasKey('basis', $stored[0]);
        $score = score_manager::current_score((int) $rec->id);
        $this->assertSame(3 * 6 + 5, (int) $score->rawsum);

        $usage = $DB->get_record('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'audio_score'], '*', MUST_EXIST);
        $this->assertSame(200, (int) $usage->audioseconds);
        $this->assertSame(1000 * 25 + 5000 * 50 + 120 * 150, (int) $usage->estmicrocents);
    }

    /**
     * The audio call that answers $score for Delivery.
     *
     * @param int $score The score.
     * @return void
     */
    private function audio_answers(int $score): void {
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'Delivery', 'score' => $score, 'feedback' => 'You paused often in your opening.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 600, 'candidatesTokenCount' => 50],
        ])]);
    }

    /**
     * With ffmpeg, the recording is measured: the numbers go to the model and are stored and shown with Delivery (D41).
     *
     * @return void
     */
    public function test_measured_facts_reach_the_prompt_and_the_score_row(): void {
        $ffmpeg = speech_metrics_test::ffmpeg();
        if ($ffmpeg === '') {
            $this->markTestSkipped('No ffmpeg to test with; set PRESENTERAI_TEST_FFMPEG.');
        }
        set_config('ffmpegpath', $ffmpeg, 'mod_presenterai');
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k'));
        $this->audio_answers(2);
        // 1 s of silence, sound 1-6.5, a 3 s pause, sound 9.5-15, a 1 s pause, sound 16-20.5, 1 s of silence:
        // 19.5 s of speaking. The transcript has 28 words and no filler.
        $wav = speech_metrics_test::synthetic_wav($ffmpeg, [[1, 6.5], [9.5, 15], [16, 20.5]], 21.5);
        $rec = $this->recording('audio', file_get_contents($wav), 'wav');

        $out = $this->score((int) $rec->id);

        $this->assertStringNotContainsString('without measured', $out);
        $body = json_decode(http_client::last_requests()[0]['body'], true);
        $system = $body['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('MEASURED FACTS (counted by software from this recording', $system);
        $this->assertStringContainsString(
            '- Pauses of 0.7 seconds or longer inside the speech: 2 (1 of them 2 seconds or longer)',
            $system
        );
        $this->assertStringContainsString('- Fillers in the transcript: 0, 0 per minute.', $system);

        $delivery = $this->delivery((int) $rec->id);
        $this->assertSame(2, $delivery['score']);
        $this->assertSame('audio', $delivery['basis']);
        $this->assertSame(2, $delivery['metrics']['pauses']);
        $this->assertSame(28, $delivery['metrics']['words']);
        $this->assertEqualsWithDelta(19.5, $delivery['metrics']['speakingseconds'], 0.15);
        $this->assertStringContainsString(
            'Measured from the recording: 86 words per minute, 2 pauses of 0.7 seconds or longer, 0 fillers.',
            attempt_row::basis_text($delivery)
        );
        // Only the audio criterion carries them.
        $stored = score_manager::decode_criteria(score_manager::current_score((int) $rec->id));
        $this->assertArrayNotHasKey('metrics', $stored[0]);
    }

    /**
     * With the measurement turned off, ffmpeg or not, the audio call is exactly as in 0.9.0.
     *
     * @return void
     */
    public function test_measuring_off_changes_nothing(): void {
        $ffmpeg = speech_metrics_test::ffmpeg();
        if ($ffmpeg === '') {
            $this->markTestSkipped('No ffmpeg to test with; set PRESENTERAI_TEST_FFMPEG.');
        }
        set_config('ffmpegpath', $ffmpeg, 'mod_presenterai');
        set_config('audiometrics', 0, 'mod_presenterai');
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k'));
        $this->audio_answers(4);
        $wav = speech_metrics_test::synthetic_wav($ffmpeg, [[0.5, 6], [9, 20]], 20.5);
        $rec = $this->recording('audio', file_get_contents($wav), 'wav');

        $out = $this->score((int) $rec->id);

        $this->assertStringNotContainsString('without measured', $out);
        $body = json_decode(http_client::last_requests()[0]['body'], true);
        $this->assertStringNotContainsString('MEASURED FACTS', $body['systemInstruction']['parts'][0]['text']);
        $delivery = $this->delivery((int) $rec->id);
        $this->assertSame(4, $delivery['score']);
        $this->assertArrayNotHasKey('metrics', $delivery);
        $this->assertSame(get_string('feedback_basis_audio_provisional', 'mod_presenterai'), attempt_row::basis_text($delivery));
    }

    /**
     * A failed audio call keeps the transcript's score, says so, and still scores the attempt.
     *
     * @return void
     */
    public function test_failure_falls_back_to_the_transcript(): void {
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k'));
        http_client::set_test_handler(fn() => ['status' => 503, 'body' => '{"error":{"status":"UNAVAILABLE","message":"busy"}}']);
        $rec = $this->recording();

        $out = $this->score((int) $rec->id);

        $this->assertStringContainsString('fell back to the transcript', $out);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $delivery = $this->delivery((int) $rec->id);
        $this->assertSame(3, $delivery['score']);
        $this->assertSame('transcript', $delivery['basis']);
        $expected = get_string('feedback_basis_transcript_provisional', 'mod_presenterai');
        $this->assertSame($expected, attempt_row::basis_text($delivery));
    }

    /**
     * A video with no separate audio track is never sent whole: Delivery stays on the transcript, with no call.
     *
     * @return void
     */
    public function test_video_without_audio_track_is_not_sent(): void {
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k'));
        http_client::set_test_handler(fn() => ['status' => 500, 'body' => '']);
        $rec = $this->recording('video');

        $this->score((int) $rec->id);

        $this->assertCount(0, http_client::last_requests());
        $this->assertSame('transcript', $this->delivery((int) $rec->id)['basis']);
    }

    /**
     * With audio scoring off, nothing changes: no call and no basis, exactly as before 0.9.0.
     *
     * @return void
     */
    public function test_off_changes_nothing(): void {
        set_config('audioscoring', 0, 'mod_presenterai');
        set_config('audioprovisional', 0, 'mod_presenterai');
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        http_client::set_test_handler(fn() => ['status' => 500, 'body' => '']);
        $rec = $this->recording();

        $this->score((int) $rec->id);

        $this->assertCount(0, http_client::last_requests());
        $delivery = $this->delivery((int) $rec->id);
        $this->assertArrayNotHasKey('basis', $delivery);
        $this->assertSame('', attempt_row::basis_text($delivery));
    }

    /**
     * parse() keeps only marked names with a numeric score; merge() clamps and zeroes an unassessed one.
     *
     * @return void
     */
    public function test_parse_and_merge(): void {
        $marked = ['delivery' => ['name' => 'Delivery', 'max_score' => 5, 'audio' => true]];
        $this->assertNull(audio_criteria::parse('not json', $marked));
        $this->assertNull(audio_criteria::parse('{"criteria":[{"name":"Language","score":4}]}', $marked));
        $raw = '{"criteria":[{"name":" DELIVERY ","score":9,"feedback":"Clear.","assessed":"true"}]}';
        $parsed = audio_criteria::parse($raw, $marked);
        $this->assertSame(['delivery' => ['score' => 9, 'feedback' => 'Clear.', 'assessed' => true]], $parsed);

        $criteria = [
            ['name' => 'Delivery', 'score' => 2, 'max_score' => 5, 'feedback' => 'Old.', 'assessed' => true],
            ['name' => 'Language', 'score' => 4, 'max_score' => 5, 'feedback' => 'Fine.', 'assessed' => true],
        ];
        $merged = audio_criteria::merge($criteria, $marked, $parsed, false);
        $this->assertSame(5, $merged[0]['score']);
        $this->assertSame('audio', $merged[0]['basis']);
        $this->assertFalse($merged[0]['provisional']);
        $this->assertArrayNotHasKey('basis', $merged[1]);

        $unassessed = ['delivery' => ['score' => 3, 'feedback' => '', 'assessed' => false]];
        $silent = audio_criteria::merge($criteria, $marked, $unassessed, true);
        $this->assertSame(0, $silent[0]['score']);
        $this->assertFalse($silent[0]['assessed']);
        $this->assertSame('Old.', $silent[0]['feedback']);
    }

    /**
     * The row as stored.
     *
     * @param int $id The recording id.
     * @return \stdClass
     */
    private function reload(int $id): \stdClass {
        global $DB;
        return $DB->get_record('presenterai_recording', ['id' => $id], '*', MUST_EXIST);
    }
}
