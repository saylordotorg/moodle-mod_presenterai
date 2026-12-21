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
use mod_presenterai\local\prompt_text;
use mod_presenterai\local\rubric_manager;
use mod_presenterai\local\score_manager;
use mod_presenterai\local\scorer;
use mod_presenterai\output\attempt_row;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/scorer_test.php');
require_once(__DIR__ . '/video_vision_test.php');

/**
 * Criteria judged from the recording's audio (0.9.0, D36), end to end through the scorer.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\audio_criteria
 * @covers     \mod_presenterai\local\scorer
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
     * @return \stdClass
     */
    private function recording(string $mode = 'audio'): \stdClass {
        $key = random_string(16) . '.webm';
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
        ], 'not really webm');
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

        $this->score((int) $rec->id);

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

        $delivery = $this->delivery((int) $rec->id);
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
     * A video attempt with usable frames: the Delivery pass gets the vision note, fenced, so visible reading counts.
     *
     * @return void
     */
    public function test_delivery_gets_the_vision_note(): void {
        $course = get_course($this->instance->course);
        $instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $course->id, 'grade' => 100, 'ptype' => 'persuasive', 'preset' => 'persuasive', 'videovision' => 1,
        ]);
        $ctx = \context_module::instance($instance->cmid);
        $note = 'In 10 of the 12 frames the speaker holds a sheet of paper and looks down at it.';
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, video_vision_test::fake_client([json_encode([
            'note' => $note, 'unusable_frames' => 0, 'confidence' => 'high',
        ])]));
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k', 'gemini-3.1-flash-lite'));
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'Delivery', 'score' => 2, 'feedback' => 'You read from your notes.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10],
        ])]);

        $keys = ['recording' => random_string(16) . '.webm', 'audio' => random_string(16) . '.ogg',
            'frames' => random_string(16) . '.jpg'];
        $rec = $this->gen->create_recording([
            'presenteraiid' => $instance->id, 'userid' => $this->learner->id, 'mode' => 'video',
            'storagekey' => $keys['recording'], 'audiokey' => $keys['audio'], 'frameskey' => $keys['frames'],
            'durationseconds' => 200, 'transcript' => self::TRANSCRIPT,
        ]);
        $bodies = ['recording' => 'not really webm', 'audio' => 'not really ogg', 'frames' => video_vision_test::bright_sheet()];
        foreach ($keys as $area => $name) {
            get_file_storage()->create_file_from_string(['contextid' => $ctx->id, 'component' => 'mod_presenterai',
                'filearea' => $area, 'itemid' => $rec->id, 'filepath' => '/', 'filename' => $name], $bodies[$area]);
        }

        $this->score((int) $rec->id);

        $requests = http_client::last_requests();
        $this->assertNotEmpty($requests, 'The audio pass was not called.');
        $body = json_decode(end($requests)['body'], true);
        $user = $body['contents'][0]['parts'][1]['text'];
        $this->assertStringContainsString("<visual_evidence>\n" . $note, $user);
        $this->assertStringContainsString(prompt_text::get('prompt:audio_visualnote'),
            $body['systemInstruction']['parts'][0]['text']);
    }

    /**
     * An audio-only attempt has no frames, so the Delivery pass gets no evidence block.
     *
     * @return void
     */
    public function test_audio_only_attempt_has_no_visual_block(): void {
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->transcript_answer()]));
        route_resolver::set_test_audio(new gemini_audio_client('k', 'gemini-3.1-flash-lite'));
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'Delivery', 'score' => 4, 'feedback' => 'Clear.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10],
        ])]);
        $rec = $this->recording();
        $this->score((int) $rec->id);
        $requests = http_client::last_requests();
        $body = json_decode(end($requests)['body'], true);
        $this->assertStringNotContainsString('visual_evidence', $body['contents'][0]['parts'][1]['text']);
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
