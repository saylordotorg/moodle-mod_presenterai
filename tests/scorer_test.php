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
use mod_presenterai\local\ai\client_interface;
use mod_presenterai\local\ai\gemini_client;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\ai\stt_interface;
use mod_presenterai\local\calibration;
use mod_presenterai\local\rubric_manager;
use mod_presenterai\local\score_manager;
use mod_presenterai\local\scorer;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/video_vision_test.php');

/**
 * The scorer: transcription, the scoring call, the allowlist, and what it writes.
 *
 * No test here reaches a network. The scoring model and the transcriber are
 * doubles handed to route_resolver, which is the only place the scorer gets
 * either from.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\scorer
 */
final class scorer_test extends \advanced_testcase {
    /** @var string A transcript long enough to score. */
    private const TRANSCRIPT = 'Good afternoon. Today I will explain how wind turbines turn moving air into electricity, '
        . 'why their blades are shaped the way they are, and what that means for the cost of power.';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \stdClass The learner. */
    private \stdClass $learner;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /**
     * One graded video activity, body language off, and one learner.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        $this->course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $this->course->id,
            'grade' => 100,
        ]);
        $this->ctx = \context_module::instance($this->instance->cmid);
        $this->learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
    }

    /**
     * Never leave a double behind for the next test class.
     *
     * @return void
     */
    protected function tearDown(): void {
        route_resolver::reset_test_doubles();
        parent::tearDown();
    }

    /**
     * A scoring model double that answers from a queue and records each call.
     *
     * @param array $answers Strings to return, or Throwables to throw, in order.
     * @param bool $schema Whether it claims structured output.
     * @return client_interface
     */
    public static function fake_client(array $answers, bool $schema = true): client_interface {
        return new class ($answers, $schema) implements client_interface {
            /** @var array Each call's [system, user, opts]. */
            public array $calls = [];

            /**
             * Hold the answers.
             *
             * @param array $answers Strings or Throwables.
             * @param bool $schema Whether structured output is claimed.
             */
            public function __construct(
                /** @var array Strings or Throwables. */
                private array $answers,
                /** @var bool Whether structured output is claimed. */
                private bool $schema
            ) {
            }

            /**
             * Answer the next queued item.
             *
             * @param string $system The system prompt.
             * @param string $user The user message.
             * @param array $opts The options.
             * @return string
             */
            public function generate_text(string $system, string $user, array $opts = []): string {
                $this->calls[] = [$system, $user, $opts];
                $next = array_shift($this->answers);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return (string) $next;
            }

            /**
             * Whether images are accepted.
             *
             * @return bool
             */
            public function supports_images(): bool {
                return true;
            }

            /**
             * Whether structured output is supported.
             *
             * @return bool
             */
            public function supports_json_schema(): bool {
                return $this->schema;
            }

            /**
             * The route.
             *
             * @return string
             */
            public function route(): string {
                return 'openai';
            }

            /**
             * The model.
             *
             * @return string
             */
            public function model(): string {
                return 'fake-model';
            }

            /**
             * The last call's token usage.
             *
             * @return array
             */
            public function last_usage(): array {
                return ['prompttokens' => 1200, 'completiontokens' => 300, 'model' => 'fake-model', 'provider' => 'openai'];
            }
        };
    }

    /**
     * A Gemini scoring client double: the real class, with its network call replaced by a queue.
     *
     * Being a gemini_client, it goes through the same temperature allow list
     * as the real client.
     *
     * @param array $answers Strings to return, or Throwables to throw, in order.
     * @param string $model The model id.
     * @return gemini_client
     */
    public static function fake_gemini(array $answers, string $model = 'gemini-3.1-flash-lite'): gemini_client {
        return new class ($answers, $model) extends gemini_client {
            /** @var array Each call's [system, user, opts]. */
            public array $calls = [];

            /** @var array Strings or Throwables. */
            private array $answers;

            /**
             * Hold the answers.
             *
             * @param array $answers Strings or Throwables.
             * @param string $model The model id.
             */
            public function __construct(array $answers, string $model) {
                parent::__construct('test-key', $model);
                $this->answers = $answers;
            }

            /**
             * Answer the next queued item.
             *
             * @param string $system The system prompt.
             * @param string $user The user message.
             * @param array $opts The options.
             * @return string
             */
            public function generate_text(string $system, string $user, array $opts = []): string {
                $this->calls[] = [$system, $user, $opts];
                $next = array_shift($this->answers);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return (string) $next;
            }

            /**
             * The last call's token usage.
             *
             * @return array
             */
            public function last_usage(): array {
                return ['prompttokens' => 1200, 'completiontokens' => 300, 'model' => $this->model, 'provider' => 'gemini'];
            }
        };
    }

    /**
     * A transcriber double that answers from a queue and counts its calls.
     *
     * @param array $answers Transcript strings, or Throwables to throw, in order.
     * @return stt_interface
     */
    public static function fake_stt(array $answers): stt_interface {
        return new class ($answers) implements stt_interface {
            /** @var array Each call's [path, mime]. */
            public array $calls = [];

            /**
             * Hold the answers.
             *
             * @param array $answers Strings or Throwables.
             */
            public function __construct(
                /** @var array Strings or Throwables. */
                private array $answers
            ) {
            }

            /**
             * Answer the next queued item.
             *
             * @param string $filepath The media file.
             * @param string $mime Its type.
             * @return array
             */
            public function transcribe(string $filepath, string $mime): array {
                $this->calls[] = [$filepath, $mime];
                $next = array_shift($this->answers);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return ['text' => (string) $next, 'model' => 'whisper-1'];
            }

            /**
             * The model.
             *
             * @return string
             */
            public function model(): string {
                return 'whisper-1';
            }

            /**
             * The route.
             *
             * @return string
             */
            public function route(): string {
                return 'openai';
            }
        };
    }

    /**
     * A model answer scoring the named criteria.
     *
     * @param array $criteria name => [score, assessed] (assessed null leaves the key out).
     * @return string JSON.
     */
    public static function answer(array $criteria): string {
        $list = [];
        foreach ($criteria as $name => [$score, $assessed]) {
            $entry = ['name' => $name, 'score' => $score, 'feedback' => 'Feedback on ' . $name . '.'];
            if ($assessed !== null) {
                $entry['assessed'] = $assessed;
            }
            $list[] = $entry;
        }
        return json_encode(['criteria' => $list, 'overall' => 'A clear talk.', 'tips' => ['Slow down.', 'Look up.', '']]);
    }

    /**
     * Every default criterion at 4 out of 5, assessed.
     *
     * @return string JSON.
     */
    private static function default_answer(): string {
        $scores = [];
        foreach (rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [4, true];
        }
        return self::answer($scores);
    }

    /**
     * A finished attempt with its media stored on the File API.
     *
     * @param array $fields Overrides.
     * @return \stdClass The recording row.
     */
    private function recording_with_media(array $fields = []): \stdClass {
        $key = random_string(16) . '.webm';
        $rec = $this->gen->create_recording($fields + [
            'presenteraiid' => $this->instance->id,
            'userid' => $this->learner->id,
            'storagekey' => $key,
            'durationseconds' => 95,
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
     * Run the scorer, swallowing its mtrace line.
     *
     * @param int $recordingid The recording.
     * @param bool $mayretry Whether transient failures throw.
     * @param bool $rescore Whether this is a rescore.
     * @param int $deferrals Rate limit deferrals so far.
     * @return string What it printed.
     */
    private function score(int $recordingid, bool $mayretry = true, bool $rescore = false, int $deferrals = 0): string {
        ob_start();
        try {
            scorer::score($recordingid, $mayretry, $rescore, $deferrals);
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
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

    /**
     * Quotes the model escaped twice reach the learner without their backslashes.
     *
     * Seen live on dev: an overall comment read \"Slide 1,\" on the learner's page.
     *
     * @return void
     */
    public function test_model_text_undoes_escaped_quotes(): void {
        $this->assertSame(
            'Your slides say "Slide 1," and nothing else.',
            scorer::model_text('  Your slides say \\"Slide 1,\\" and nothing else. ')
        );
        $this->assertSame("Don't rush.", scorer::model_text("Don\\'t rush."));
        $this->assertSame('A path like C:\\notes stays.', scorer::model_text('A path like C:\\notes stays.'));
        $this->assertSame('42', scorer::model_text(42));
    }

    /**
     * A clean run transcribes, scores, saves the transcript and an AI row, and pushes the grade.
     *
     * @return void
     */
    public function test_success(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $stt = self::fake_stt([self::TRANSCRIPT]);
        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_stt($stt);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media();

        $this->score((int) $rec->id);

        $after = $this->reload((int) $rec->id);
        $this->assertSame('scored', $after->status);
        $this->assertSame(self::TRANSCRIPT, $after->transcript);
        $this->assertCount(1, $stt->calls);
        $this->assertSame('video/webm', $stt->calls[0][1]);

        $rows = $DB->get_records('presenterai_score', ['recordingid' => $rec->id]);
        $this->assertCount(1, $rows);
        $score = reset($rows);
        $this->assertSame('ai', $score->origin);
        $this->assertSame(0, (int) $score->graderid);
        $this->assertSame((int) $score->id, (int) $after->scoreid);
        $this->assertSame(20, (int) $score->rawsum);
        $this->assertSame(25, (int) $score->rawmax);
        $this->assertEqualsWithDelta(80.0, (float) $score->overallpct, 0.001);
        $this->assertSame('A clear talk.', $score->feedback);
        $this->assertSame(['Slow down.', 'Look up.'], json_decode($score->tips, true));
        $this->assertNull($score->visualsummary);

        $grades = grade_get_grades($this->course->id, 'mod', 'presenterai', $this->instance->id, $this->learner->id);
        $this->assertEqualsWithDelta(80.0, (float) $grades->items[0]->grades[$this->learner->id]->grade, 0.001);

        // The request: system and user split, contextid and userid always, the schema when supported.
        [$system, $user, $opts] = $client->calls[0];
        $this->assertStringEndsWith('Produce the feedback JSON now.', $user);
        $this->assertStringContainsString('RUBRIC:', $system);
        $this->assertStringContainsString("<transcript>\n" . self::TRANSCRIPT . "\n</transcript>", $user);
        $this->assertStringNotContainsString(self::TRANSCRIPT, $system);
        $this->assertSame((int) $this->ctx->id, $opts['contextid']);
        $this->assertSame((int) $this->learner->id, $opts['userid']);
        $this->assertSame('presentation_feedback', $opts['schema']['name']);
    }

    /**
     * Give the activity the practice rubric, which has written levels, and return its criteria.
     *
     * @return array[] The resolved criteria.
     */
    private function use_practice_rubric(): array {
        global $DB;
        $rubric = $this->gen->create_rubric([
            'contextid' => $this->ctx->id,
            'criteria' => json_encode(rubric_manager::preset_criteria(rubric_manager::PRESET_PRACTICE, false)),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $this->instance->rubricid = $rubric->id;
        return rubric_manager::resolve($this->instance, $this->ctx)['criteria'];
    }

    /**
     * An active calibration changes the saved score, and keeps the AI's own.
     *
     * @return void
     */
    public function test_active_calibration_adjusts_the_saved_score(): void {
        global $DB;
        $criteria = $this->use_practice_rubric();
        $first = $criteria[0];
        $scores = [];
        foreach ($criteria as $criterion) {
            $scores[$criterion['name']] = [4, true];
        }
        $scores[$first['name']] = [5, true];
        $client = self::fake_client([self::answer($scores)]);
        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = calibration::save(
            $this->instance,
            $this->ctx,
            [rubric_manager::normalise_name($first['name']) => [5 => 4]],
            [],
            2
        );
        $rec = $this->recording_with_media();

        $this->score((int) $rec->id);

        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        $stored = json_decode($score->scores, true);
        $this->assertSame($first['name'], $stored[0]['name']);
        $this->assertSame(4, $stored[0]['score']);
        $this->assertSame(5, $stored[0]['ai_score']);
        $this->assertTrue($stored[0]['calibrated']);
        $this->assertSame($id, $stored[0]['calibrationid']);
        $this->assertSame(rubric_manager::level_label($first, 4), $stored[0]['level']);
        $this->assertNotSame('', $stored[0]['level']);
        $this->assertArrayNotHasKey('calibrated', $stored[1]);
        $this->assertArrayNotHasKey('ai_score', $stored[1]);
        $this->assertSame(4 * count($criteria), (int) $score->rawsum);
        $this->assertSame(5 * count($criteria), (int) $score->rawmax);
        $decoded = score_manager::decode_criteria($score);
        $this->assertSame(5, $decoded[0]['ai_score']);
        $this->assertTrue($decoded[0]['calibrated']);
    }

    /**
     * A calibrated video attempt with usable visual evidence: the calibration keys survive the visual
     * pipeline and reapply_rubric(), a visual criterion is left alone, a rescore adjusts once, and the
     * gradebook gets the adjusted percentage.
     *
     * @return void
     */
    public function test_calibrated_video_attempt_with_visual_evidence(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        set_config('visualsummaryjudge', 0, 'mod_presenterai');
        $DB->update_record('presenterai', (object) ['id' => $this->instance->id, 'mode' => 'video', 'videovision' => 1]);
        $rubric = $this->gen->create_rubric([
            'contextid' => $this->ctx->id,
            'type' => 'video',
            'criteria' => json_encode(rubric_manager::preset_criteria(rubric_manager::PRESET_PRACTICE, true)),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $this->instance = $DB->get_record('presenterai', ['id' => $this->instance->id], '*', MUST_EXIST);
        $criteria = rubric_manager::resolve($this->instance, $this->ctx)['criteria'];
        $target = null;
        $visual = null;
        $scores = [];
        foreach ($criteria as $criterion) {
            $scores[$criterion['name']] = [5, true];
            if (!empty($criterion['visual'])) {
                $visual ??= $criterion['name'];
            } else if (empty($criterion['audio'])) {
                $target ??= $criterion['name'];
            }
        }
        $this->assertNotNull($target);
        $this->assertNotNull($visual);
        $answer = json_decode(self::answer($scores), true);
        $answer['visual_summary'] = 'Your eyes were on the lens, which made the talk feel direct.';
        $answer = json_encode($answer);

        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([$answer, $answer]));
        // Saved under the scoring model above. 5 goes to 4 and 4 to 3: applying it twice would give 3.
        $calid = calibration::save(
            $this->instance,
            $this->ctx,
            [rubric_manager::normalise_name($target) => [1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 4]],
            [],
            2
        );
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['applies']);
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, video_vision_test::fake_client([
            json_encode(['note' => 'The speaker looks at the lens.', 'unusable_frames' => 0, 'confidence' => 'high']),
            json_encode(['note' => 'The speaker looks at the lens.', 'unusable_frames' => 0, 'confidence' => 'high']),
        ]));
        $sheet = random_string(16) . '.jpg';
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'frameskey' => $sheet]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id, 'component' => 'mod_presenterai', 'filearea' => 'frames',
            'itemid' => $rec->id, 'filepath' => '/', 'filename' => $sheet,
        ], video_vision_test::bright_sheet());

        foreach ([false, true] as $rescore) {
            $this->score((int) $rec->id, true, $rescore);

            $score = score_manager::current_score((int) $rec->id);
            $this->assertNotNull($score, $rescore ? 'rescore' : 'first score');
            $this->assertSame('summary', $score->visualstatus);
            $byname = array_column(json_decode($score->scores, true), null, 'name');
            $this->assertSame(4, $byname[$target]['score'], $rescore ? 'The rescore adjusted twice.' : 'Not adjusted.');
            $this->assertSame(5, $byname[$target]['ai_score']);
            $this->assertTrue($byname[$target]['calibrated']);
            $this->assertSame($calid, $byname[$target]['calibrationid']);
            $this->assertArrayHasKey($visual, $byname);
            $this->assertSame(5, $byname[$visual]['score']);
            $this->assertArrayNotHasKey('calibrated', $byname[$visual]);

            $grades = grade_get_grades($this->course->id, 'mod', 'presenterai', $this->instance->id, $this->learner->id);
            $grade = (float) $grades->items[0]->grades[$this->learner->id]->grade;
            $this->assertEqualsWithDelta(100 * (int) $score->rawsum / (int) $score->rawmax, $grade, 0.01);
            $this->assertLessThan(100.0, $grade, 'The gradebook got the AI\'s own score.');
        }
        $this->assertSame(2, $DB->count_records('presenterai_score', ['recordingid' => $rec->id, 'origin' => 'ai']));
    }

    /**
     * 0.11.0: on an activity that counts the visual criteria, a calibrated visual criterion keeps 'ai_score',
     * 'calibrated' and 'calibrationid' through the visual pipeline and reapply_rubric(), as a spoken one does.
     *
     * @return void
     */
    public function test_calibrated_visual_criterion_survives_finalise_and_reapply(): void {
        global $DB;

        set_config('visualsummaryjudge', 0, 'mod_presenterai');
        $DB->update_record('presenterai', (object) [
            'id' => $this->instance->id, 'mode' => 'video', 'videovision' => 1, 'visualscored' => 1,
        ]);
        $rubric = $this->gen->create_rubric([
            'contextid' => $this->ctx->id,
            'type' => 'video',
            'criteria' => json_encode(rubric_manager::preset_criteria(rubric_manager::PRESET_PRACTICE, true)),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $this->instance = $DB->get_record('presenterai', ['id' => $this->instance->id], '*', MUST_EXIST);
        $scores = [];
        $visual = null;
        foreach (rubric_manager::resolve($this->instance, $this->ctx)['criteria'] as $criterion) {
            $scores[$criterion['name']] = [5, true];
            if (!empty($criterion['visual'])) {
                $visual ??= $criterion['name'];
            }
        }
        $this->assertNotNull($visual);
        $answer = json_decode(self::answer($scores), true);
        $answer['visual_summary'] = 'Your eyes were on the lens, which made the talk feel direct.';

        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([json_encode($answer)]));
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, video_vision_test::fake_client([
            json_encode(['note' => 'The speaker looks at the lens.', 'unusable_frames' => 0, 'confidence' => 'high']),
        ]));
        $calid = calibration::save(
            $this->instance,
            $this->ctx,
            [rubric_manager::normalise_name($visual) => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
            [],
            2
        );
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertTrue($state['applies']);
        $this->assertFalse($state['visualstopped']);
        $sheet = random_string(16) . '.jpg';
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'frameskey' => $sheet]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id, 'component' => 'mod_presenterai', 'filearea' => 'frames',
            'itemid' => $rec->id, 'filepath' => '/', 'filename' => $sheet,
        ], video_vision_test::bright_sheet());

        $this->score((int) $rec->id, true, false);

        $score = score_manager::current_score((int) $rec->id);
        $this->assertNotNull($score);
        $this->assertSame('summary', $score->visualstatus);
        $byname = array_column(json_decode($score->scores, true), null, 'name');
        $this->assertTrue($byname[$visual]['visual']);
        $this->assertSame(4, $byname[$visual]['score']);
        $this->assertSame(5, $byname[$visual]['ai_score']);
        $this->assertTrue($byname[$visual]['calibrated']);
        $this->assertSame($calid, $byname[$visual]['calibrationid']);
    }

    /**
     * Without a calibration the stored criteria carry none of the new keys.
     *
     * @return void
     */
    public function test_no_calibration_leaves_scores_json_without_the_new_keys(): void {
        global $DB;
        $criteria = $this->use_practice_rubric();
        $scores = [];
        foreach ($criteria as $criterion) {
            $scores[$criterion['name']] = [5, true];
        }
        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::answer($scores)]));
        $rec = $this->recording_with_media();

        $this->score((int) $rec->id);

        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        foreach (json_decode($score->scores, true) as $entry) {
            $this->assertSame(5, $entry['score']);
            $this->assertArrayNotHasKey('calibrated', $entry);
            $this->assertArrayNotHasKey('ai_score', $entry);
            $this->assertArrayNotHasKey('calibrationid', $entry);
        }
    }

    /**
     * A second attempt's prompt carries the first attempt's released score and tips, fenced (0.8.0, D33).
     *
     * @return void
     */
    public function test_second_attempt_gets_the_previous_attempt(): void {
        $client = self::fake_client([self::default_answer(), self::default_answer()]);
        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT, self::TRANSCRIPT]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);

        $first = $this->recording_with_media(['attemptnumber' => 1, 'timecreated' => time() - 60]);
        $this->score((int) $first->id);
        [$system, $user] = $client->calls[0];
        $this->assertStringNotContainsString('<previous_attempt>', $user, 'A first attempt has no previous one.');
        $this->assertStringNotContainsString('PREVIOUS ATTEMPT', $system);

        $second = $this->recording_with_media(['attemptnumber' => 2]);
        $this->score((int) $second->id);
        [$system, $user] = $client->calls[1];
        $this->assertStringStartsWith(
            "<previous_attempt>\nOverall score: 80%\nTips given:\n- Slow down.\n- Look up.\n</previous_attempt>\n\n<transcript>",
            $user
        );
        $this->assertStringContainsString('PREVIOUS ATTEMPT', $system);
        $this->assertStringNotContainsString('Slow down.', $system, 'Model-written tips are in the system prompt.');
    }

    /**
     * A client without structured output gets no schema, and the prompt still asks for JSON.
     *
     * @return void
     */
    public function test_no_schema_when_unsupported(): void {
        $client = self::fake_client([self::default_answer()], false);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $this->assertArrayNotHasKey('schema', $client->calls[0][2]);
        $this->assertStringContainsString('Respond with JSON only', $client->calls[0][0]);
    }

    /**
     * Spend is recorded for transcription and for scoring, against the learner.
     *
     * @return void
     */
    public function test_usage_rows(): void {
        global $DB;

        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::default_answer()]));
        $rec = $this->recording_with_media();

        $this->score((int) $rec->id);

        $transcribe = $DB->get_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'transcribe']);
        $this->assertCount(1, $transcribe);
        $row = reset($transcribe);
        $this->assertSame(95, (int) $row->audioseconds);
        $this->assertSame((int) $this->learner->id, (int) $row->userid);
        $this->assertSame((int) $this->instance->id, (int) $row->presenteraiid);

        $score = $DB->get_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'score']);
        $this->assertCount(1, $score);
        $this->assertSame((int) $this->learner->id, (int) reset($score)->userid);
    }

    /**
     * Only assessed criteria are in the sums; an unassessed one leaves both.
     *
     * @return void
     */
    public function test_assessed_only_arithmetic(): void {
        global $DB;

        $scores = [];
        foreach (rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [5, true];
        }
        $scores['Time Management'] = [0, false];
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::answer($scores)]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        $this->assertSame(20, (int) $score->rawsum);
        $this->assertSame(20, (int) $score->rawmax, 'The unassessed criterion inflated the maximum.');
        $this->assertEqualsWithDelta(100.0, (float) $score->overallpct, 0.001);
        $stored = score_manager::decode_criteria($score);
        $this->assertFalse($stored[4]['assessed']);
    }

    /**
     * A reply that drops most spoken criteria from the denominator fails for a teacher, not a 100 percent.
     *
     * A learner who tells the model, in their talk or on a slide, to mark
     * every criterion but Content as not assessed would otherwise get full
     * marks on Content alone.
     *
     * @return void
     */
    public function test_too_few_spoken_assessed_fails(): void {
        global $DB;

        $scores = [];
        foreach (rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [0, false];
        }
        $first = rubric_manager::default_criteria()[0]['name'];
        $scores[$first] = [5, true];
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::answer($scores)]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $out = $this->score((int) $rec->id);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertStringContainsString('too_few_assessed', $out);
        $this->assertFalse($DB->record_exists('presenterai_score', ['recordingid' => $rec->id]));

        // At most half, rounded down, may leave.
        $five = array_fill(0, 5, ['assessed' => true, 'visual' => false]);
        $this->assertTrue(scorer::enough_spoken_assessed($five));
        $five[0]['assessed'] = $five[1]['assessed'] = false;
        $this->assertTrue(scorer::enough_spoken_assessed($five));
        $five[2]['assessed'] = false;
        $this->assertFalse(scorer::enough_spoken_assessed($five));
        // Visual criteria are outside the count (D23 has its own rules for them).
        $five[] = ['assessed' => false, 'visual' => true];
        $five[2]['assessed'] = true;
        $this->assertTrue(scorer::enough_spoken_assessed($five));
    }

    /**
     * A reply that leaves spoken criteria out altogether fails for a teacher, not a 100 percent.
     *
     * The same attack as marking them not assessed, by omission: a learner who
     * tells the model to "only return the Content criterion" must not get full
     * marks on Content alone, so a spoken criterion the reply leaves out counts
     * as not assessed for the guard.
     *
     * @return void
     */
    public function test_omitted_spoken_criteria_fail_for_a_teacher(): void {
        global $DB;

        $first = rubric_manager::default_criteria()[0]['name'];
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::answer([$first => [5, true]])]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $out = $this->score((int) $rec->id);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertStringContainsString('too_few_assessed', $out);
        $this->assertFalse($DB->record_exists('presenterai_score', ['recordingid' => $rec->id]));
    }

    /**
     * One omitted spoken criterion is kept on the score as not assessed, so the teacher sees the gap.
     *
     * @return void
     */
    public function test_one_omitted_spoken_criterion_is_stored_as_not_assessed(): void {
        global $DB;

        $criteria = rubric_manager::default_criteria();
        $scores = [];
        foreach ($criteria as $criterion) {
            $scores[$criterion['name']] = [4, true];
        }
        $omitted = $criteria[2]['name'];
        unset($scores[$omitted]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::answer($scores)]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        $stored = score_manager::decode_criteria($score);
        $this->assertCount(count($criteria), $stored, 'The omitted criterion vanished from the score.');
        $byname = array_column($stored, null, 'name');
        $this->assertArrayHasKey($omitted, $byname);
        $this->assertFalse($byname[$omitted]['assessed']);
        $this->assertSame(0, (int) $byname[$omitted]['score']);
    }

    /**
     * fill_missing() adds each prompted spoken criterion the reply left out, and no visual one.
     *
     * @return void
     */
    public function test_fill_missing_adds_spoken_only(): void {
        $prompted = [
            'pace' => ['name' => 'Pace', 'max_score' => 4, 'visual' => false, 'counts' => true],
            'content' => ['name' => 'Content', 'max_score' => 5, 'visual' => false, 'counts' => true],
            'structure' => ['name' => 'Structure', 'max_score' => 5, 'visual' => false, 'counts' => true],
            'body language & gestures' => [
                'name' => 'Body Language & Gestures', 'max_score' => 5, 'visual' => true, 'counts' => false,
            ],
        ];
        $returned = scorer::allowlist([['name' => 'Content', 'score' => 5, 'assessed' => true]], $prompted);

        $out = scorer::fill_missing($returned, $prompted);

        $this->assertSame([
            ['name' => 'Content', 'score' => 5, 'max_score' => 5, 'feedback' => '', 'assessed' => true,
                'visual' => false, 'counts' => true],
            ['name' => 'Pace', 'score' => 0, 'max_score' => 4, 'feedback' => '', 'assessed' => false,
                'visual' => false, 'counts' => true],
            ['name' => 'Structure', 'score' => 0, 'max_score' => 5, 'feedback' => '', 'assessed' => false,
                'visual' => false, 'counts' => true],
        ], $out);
        $this->assertFalse(scorer::enough_spoken_assessed($out), 'One of three spoken criteria, by omission, passed the guard.');
    }

    /**
     * An invented criterion and a visual one returned without visual evidence never reach the score.
     *
     * @return void
     */
    public function test_allowlist_drops_invented_and_unevidenced_visual(): void {
        global $DB;

        // A course video rubric with one visual criterion; this activity has body language off.
        $this->gen->create_rubric([
            'contextid' => \context_course::instance($this->course->id)->id,
            'type' => 'video',
            'title' => 'Course video rubric',
            'criteria' => json_encode([
                ['name' => 'Content', 'description' => 'What you said.', 'max_score' => 5, 'visual' => false],
                ['name' => 'Delivery', 'description' => 'How you said it.', 'max_score' => 5, 'visual' => false],
                ['name' => 'Body Language & Gestures', 'description' => 'Hands.', 'max_score' => 5, 'visual' => true],
            ]),
        ]);
        $client = self::fake_client([self::answer([
            'content' => [3, true],
            'Delivery' => [4, true],
            'Hair Styling' => [5, true],
            'Body Language & Gestures' => [5, true],
        ])]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        $names = array_column(score_manager::decode_criteria($score), 'name');
        $this->assertSame(['Content', 'Delivery'], $names, 'Only criteria written into the prompt may be scored.');
        $this->assertSame(7, (int) $score->rawsum);
        $this->assertSame(10, (int) $score->rawmax);
        $system = $client->calls[0][0];
        $this->assertStringNotContainsString('Body Language', $system, 'A visual criterion was prompted without evidence.');
    }

    /**
     * The allowlist itself: matching, maxima, flags, and the two assessed defaults.
     *
     * @return void
     */
    public function test_allowlist_rules(): void {
        $prompted = [
            'pace' => ['name' => 'Pace', 'max_score' => 4, 'visual' => false, 'counts' => true],
            'body language & gestures' => [
                'name' => 'Body Language & Gestures', 'max_score' => 5, 'visual' => true, 'counts' => false,
            ],
        ];
        $out = scorer::allowlist([
            ['name' => '  PACE ', 'score' => 9, 'feedback' => ' Steady. ', 'max_score' => 100, 'counts' => true],
            ['name' => 'Pace', 'score' => 1, 'feedback' => 'Second copy.'],
            ['name' => 'Body   Language & Gestures', 'score' => 4, 'feedback' => 'Open hands.', 'counts' => true],
            ['name' => 'Hair Styling', 'score' => 5, 'assessed' => true],
            'junk',
        ], $prompted);

        $this->assertSame([
            ['name' => 'Pace', 'score' => 4, 'max_score' => 4, 'feedback' => 'Steady.', 'assessed' => true,
                'visual' => false, 'counts' => true],
            ['name' => 'Body Language & Gestures', 'score' => 4, 'max_score' => 5, 'feedback' => 'Open hands.',
                'assessed' => false, 'visual' => true, 'counts' => false],
        ], $out, 'Absent assessed is true for a spoken criterion and false for a visual one (D23).');

        $falsy = scorer::allowlist([
            ['name' => 'Pace', 'score' => 2, 'assessed' => 'false'],
            ['name' => 'Body Language & Gestures', 'score' => 2, 'assessed' => 0],
        ], $prompted);
        $this->assertFalse($falsy[0]['assessed']);
        $this->assertFalse($falsy[1]['assessed']);

        $truthy = scorer::allowlist([['name' => 'Body Language & Gestures', 'score' => 2, 'assessed' => true]], $prompted);
        $this->assertTrue($truthy[0]['assessed']);
        $this->assertFalse($truthy[0]['counts'], 'counts comes from the rubric, never from the model.');
    }

    /**
     * An answer that isn't JSON fails the row at once, and both calls are still paid for.
     *
     * @return void
     */
    public function test_parse_failure(): void {
        global $DB;

        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client(['I would rather not.']));
        $rec = $this->recording_with_media();

        $out = $this->score((int) $rec->id, true);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertSame(self::TRANSCRIPT, $this->reload((int) $rec->id)->transcript, 'The transcript was thrown away.');
        $this->assertSame(0, $DB->count_records('presenterai_score', ['recordingid' => $rec->id]));
        $this->assertSame(1, $DB->count_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'transcribe']));
        $this->assertSame(1, $DB->count_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'score']));
        $this->assertStringContainsString('recording ' . $rec->id, $out);
        $this->assertStringNotContainsString($rec->storagekey, $out, 'A storage key reached the task log.');
        $this->assertStringNotContainsString('wind turbines', $out, 'The transcript reached the task log.');
    }

    /**
     * Valid JSON with no rubric criterion in it is a failure too.
     *
     * @return void
     */
    public function test_answer_naming_no_criterion_fails(): void {
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([
            self::answer(['Hair Styling' => [5, true]]),
        ]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
    }

    /**
     * A transient model failure is thrown for the task to retry, with the spend recorded and the row left scoring.
     *
     * @return void
     */
    public function test_transient_client_failure_is_rethrown(): void {
        global $DB;

        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([
            new ai_exception('http_5xx', true),
        ]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        try {
            $this->score((int) $rec->id, true);
            $this->fail('A transient failure was swallowed while retries remained.');
        } catch (ai_exception $e) {
            $this->assertSame('http_5xx', $e->reason);
        }
        $this->assertSame('scoring', $this->reload((int) $rec->id)->status);
        $this->assertSame(1, $DB->count_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'score']));
    }

    /**
     * Without retries left, the same failure fails the row.
     *
     * @return void
     */
    public function test_transient_failure_without_retry_fails(): void {
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([
            new ai_exception('timeout', true),
        ]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id, false);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
    }

    /**
     * A refusal is never retried.
     *
     * @return void
     */
    public function test_non_transient_failure_fails_at_once(): void {
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([
            new ai_exception('refusal', false),
        ]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id, true);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
    }

    /**
     * The plugin's own transcription limit is a transient failure.
     *
     * @return void
     */
    public function test_transcription_rate_limit_is_transient(): void {
        $stt = self::fake_stt([self::TRANSCRIPT]);
        route_resolver::set_test_stt($stt);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::default_answer()]));
        $rec = $this->recording_with_media();
        for ($i = 0; $i < rate_limiter::TRANSCRIBE_MAX; $i++) {
            $userid = (int) $this->learner->id;
            rate_limiter::hit('transcribe', $userid, rate_limiter::TRANSCRIBE_MAX, rate_limiter::TRANSCRIBE_WINDOW);
        }

        try {
            $this->score((int) $rec->id, true);
            $this->fail('A rate limited transcription was not retried.');
        } catch (ai_exception $e) {
            $this->assertTrue($e->transient);
        }
        $this->assertCount(0, $stt->calls);
        $this->assertSame('scoring', $this->reload((int) $rec->id)->status);
    }

    /**
     * Rate limited with the backoff spent: queued again for when the window ends, never failed, and never counted.
     *
     * @return void
     */
    public function test_rate_limited_without_retry_is_deferred_not_failed(): void {
        global $DB;

        route_resolver::set_test_stt(self::fake_stt([]));
        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $userid = (int) $this->learner->id;
        $start = time();
        rate_limiter::set_test_now($start);
        try {
            for ($i = 0; $i < rate_limiter::SCORE_MAX; $i++) {
                rate_limiter::hit('score', $userid, rate_limiter::SCORE_MAX, rate_limiter::SCORE_WINDOW);
            }
            // A run about 31 minutes in, with no retries left.
            rate_limiter::set_test_now($start + 1860);
            $DB->delete_records('task_adhoc', ['classname' => '\\mod_presenterai\\task\\score_recording']);
            $this->score((int) $rec->id, false);

            $this->assertSame('scoring', $this->reload((int) $rec->id)->status, 'A rate limited attempt was failed.');
            $this->assertCount(0, $client->calls);
            $tasks = \core\task\manager::get_adhoc_tasks('\\mod_presenterai\\task\\score_recording');
            $this->assertCount(1, $tasks);
            $task = reset($tasks);
            $this->assertSame(1, (int) $task->get_custom_data()->deferrals);
            $this->assertGreaterThanOrEqual(time() + 60, (int) $task->get_next_run_time());

            // The refused call wasn't counted: once the window ends the learner has the full allowance.
            $this->assertSame(
                rate_limiter::SCORE_WINDOW - 1860,
                rate_limiter::seconds_until_reset('score', $userid, rate_limiter::SCORE_WINDOW)
            );
            rate_limiter::set_test_now($start + rate_limiter::SCORE_WINDOW);
            $this->score((int) $rec->id, false, false, 1);
            $this->assertSame('scored', $this->reload((int) $rec->id)->status);

            // Out of deferrals, a rate limit fails the row as before.
            $other = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => 2]);
            for ($i = 0; $i < rate_limiter::SCORE_MAX; $i++) {
                rate_limiter::hit('score', $userid, rate_limiter::SCORE_MAX, rate_limiter::SCORE_WINDOW);
            }
            $this->score((int) $other->id, false, false, scorer::MAX_DEFERRALS);
            $this->assertSame('failed', $this->reload((int) $other->id)->status);
        } finally {
            rate_limiter::set_test_now(null);
        }
    }

    /**
     * A transcript under 40 characters isn't scored.
     *
     * @return void
     */
    public function test_short_transcript_fails(): void {
        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_stt(self::fake_stt(['Hello.']));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media();

        $this->score((int) $rec->id);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertCount(0, $client->calls, 'A transcript too short to score was sent to the model.');
    }

    /**
     * A stored transcript is reused, so nothing is transcribed twice.
     *
     * @return void
     */
    public function test_stored_transcript_is_reused(): void {
        $stt = self::fake_stt([]);
        route_resolver::set_test_stt($stt);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::default_answer()]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $this->assertCount(0, $stt->calls);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
    }

    /**
     * With the media gone and no transcript there is nothing to score from.
     *
     * @return void
     */
    public function test_no_media_and_no_transcript_fails(): void {
        $stt = self::fake_stt([self::TRANSCRIPT]);
        route_resolver::set_test_stt($stt);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([self::default_answer()]));
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $this->learner->id,
            'storagekey' => null,
            'mediagonereason' => 'retention',
        ]);

        $this->score((int) $rec->id);

        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertCount(0, $stt->calls);
    }

    /**
     * With no AI ready the row is left uploaded; a learner without useai is left alone.
     *
     * @return void
     */
    public function test_not_ready_and_no_useai_leave_the_row(): void {
        global $DB;

        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $this->score((int) $rec->id);
        $this->assertSame('uploaded', $this->reload((int) $rec->id)->status);

        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/presenterai:useai', CAP_PROHIBIT, $studentrole, $this->ctx->id, true);

        $this->score((int) $rec->id);

        $this->assertSame('uploaded', $this->reload((int) $rec->id)->status);
        $this->assertCount(0, $client->calls);
    }

    /**
     * Without a rescore, only uploaded and scoring rows are acted on.
     *
     * @return void
     */
    public function test_status_guard(): void {
        $client = self::fake_client([self::default_answer(), self::default_answer()]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);

        foreach (['scored', 'failed', 'uploading', 'abandoned'] as $status) {
            $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'status' => $status]);
            $this->score((int) $rec->id);
            $this->assertSame($status, $this->reload((int) $rec->id)->status);
        }
        $this->assertCount(0, $client->calls);

        // A retry of a run that threw is still 'scoring', and goes ahead.
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'status' => 'scoring']);
        $this->score((int) $rec->id);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
    }

    /**
     * A rescore never touches an attempt a teacher has scored, and never asks the model.
     *
     * @return void
     */
    public function test_rescore_refuses_a_teacher_scored_attempt(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $teacherrow = score_manager::save_teacher_score($rec, $this->instance, $this->ctx, (int) $teacher->id, 0, [
            ['name' => 'Delivery & Fluency', 'max_score' => 5, 'score' => 2, 'assessed' => true, 'feedback' => ''],
        ], 'Teacher feedback.');
        $before = $this->reload((int) $rec->id);

        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $this->score((int) $rec->id, true, true);

        $this->assertCount(0, $client->calls);
        $this->assertSame(0, $DB->count_records('presenterai_score', ['recordingid' => $rec->id, 'origin' => 'ai']));
        $after = $this->reload((int) $rec->id);
        $this->assertSame($before->status, $after->status);
        $this->assertSame((int) $teacherrow->id, (int) $after->scoreid);
        $current = score_manager::current_score((int) $rec->id);
        $this->assertSame((int) $teacherrow->id, (int) $current->id);
        $this->assertSame(2, (int) $current->rawsum);
        $this->assertSame(5, (int) $current->rawmax);
    }

    /**
     * A rescore replaces the current AI score; a failed one puts the attempt back to scored.
     *
     * @return void
     */
    public function test_rescore_of_an_ai_scored_attempt(): void {
        global $DB;

        $scores = [];
        foreach (rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [2, true];
        }
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::fake_client([
            self::default_answer(),
            self::answer($scores),
            'not json',
        ]));
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);
        $first = score_manager::current_score((int) $rec->id);
        $this->assertSame(20, (int) $first->rawsum);

        $this->score((int) $rec->id, true, true);
        $second = score_manager::current_score((int) $rec->id);
        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertSame(10, (int) $second->rawsum);
        $this->assertSame((int) $second->id, (int) $this->reload((int) $rec->id)->scoreid);
        $this->assertSame(2, $DB->count_records('presenterai_score', ['recordingid' => $rec->id, 'origin' => 'ai']));

        $this->score((int) $rec->id, true, true);
        $status = $this->reload((int) $rec->id)->status;
        $this->assertSame('scored', $status, 'A failed rescore took a scored attempt out of the count.');
        $this->assertSame((int) $second->id, (int) score_manager::current_score((int) $rec->id)->id);
    }

    /**
     * The speaking level and presentation type steer the prompt.
     *
     * @return void
     */
    public function test_level_and_type_reach_the_prompt(): void {
        global $DB;

        $DB->update_record('presenterai', (object) [
            'id' => $this->instance->id,
            'speakinglevel' => 'esl_beginner',
            'ptype' => 'persuasive',
        ]);
        $topic = $this->gen->create_topic(['presenteraiid' => $this->instance->id, 'title' => 'Renewable energy']);
        $scores = [];
        foreach (rubric_manager::preset_criteria('esl_beginner', false) as $criterion) {
            $scores[$criterion['name']] = [3, true];
        }
        $client = self::fake_client([self::answer($scores)]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'topicid' => $topic->id]);

        $this->score((int) $rec->id);

        $system = $client->calls[0][0];
        $this->assertStringContainsString('beginner-level English-as-a-second-language', $system);
        $this->assertStringContainsString('PERSUASIVE', $system);
        $this->assertStringContainsString('"Renewable energy"', $system);
        $this->assertStringContainsString('- Pronunciation & Intelligibility:', $system);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
    }

    /**
     * A rubric with written levels puts them in the prompt, and each assessed score row names the level it reached,
     * taken from the rubric rather than from the model.
     *
     * @return void
     */
    public function test_levels_reach_the_prompt_and_the_score_row(): void {
        global $DB;

        $criteria = rubric_manager::preset_criteria('informative', false);
        $rubric = $this->gen->create_rubric([
            'contextid' => $this->ctx->id,
            'type' => 'video',
            'title' => 'Informative',
            'criteria' => json_encode($criteria),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $scores = [];
        foreach ($criteria as $i => $criterion) {
            $scores[$criterion['name']] = $i === 5 ? [0, false] : [$i === 0 ? 4 : 2, true];
        }
        $client = self::fake_client([self::answer($scores)]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);

        $this->score((int) $rec->id);

        $system = $client->calls[0][0];
        $this->assertStringContainsString("- Introduction: ", $system);
        $this->assertStringContainsString("\n  5 Excellent: ", $system);
        $this->assertStringContainsString('name the level reached', $system);

        $stored = score_manager::decode_criteria(score_manager::current_score((int) $rec->id));
        $this->assertSame('Proficient', $stored[0]['level']);
        $this->assertSame('Beginning', $stored[1]['level']);
        $this->assertArrayNotHasKey('level', $stored[5], 'A criterion not assessed has no level.');
        $this->assertSame(5, $stored[0]['max_score']);
    }

    /**
     * A criterion flagged for sources is scored in code from the assigned sources, and the model is not asked for it (0.9.1).
     *
     * @return void
     */
    public function test_sources_criterion_is_scored_in_code(): void {
        global $DB;

        $criteria = rubric_manager::preset_criteria('persuasive', false);
        $supportname = '';
        foreach ($criteria as $i => $criterion) {
            if (stripos($criterion['name'], 'support') !== false) {
                $criteria[$i]['sources'] = true;
                $supportname = $criterion['name'];
            }
        }
        $this->assertNotSame('', $supportname);
        $rubric = $this->gen->create_rubric([
            'contextid' => $this->ctx->id,
            'type' => 'video',
            'title' => 'Persuasive with sources',
            'criteria' => json_encode($criteria),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $DB->set_field('presenterai', 'sources', implode("\n", [
            'Centers for Disease Control and Prevention. (2024). Sleep data. https://www.cdc.gov/sleep/data.html',
            'National Institutes of Health. (2022). Good sleep habits. https://www.nih.gov/sleep',
            'MedlinePlus. (2024). Healthy sleep. https://medlineplus.gov/healthysleep.html',
        ]), ['id' => $this->instance->id]);
        $DB->set_field('presenterai', 'minsources', 2, ['id' => $this->instance->id]);

        $scores = [];
        foreach ($criteria as $criterion) {
            if ($criterion['name'] !== $supportname) {
                $scores[$criterion['name']] = [3, true];
            }
        }
        // The model's answer, written as if it had been asked for Support too, must not be able to change that score.
        $scores[$supportname] = [5, true];
        $client = self::fake_client([self::answer($scores)]);
        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $transcript = self::TRANSCRIPT . ' In 2024, the Centers for Disease Control and Prevention reported that many adults sleep '
            . 'too little. The National Institutes of Health agrees. Studies show that sleep matters.';
        $rec = $this->recording_with_media(['transcript' => $transcript]);

        $this->score((int) $rec->id);

        $system = $client->calls[0][0];
        $this->assertStringNotContainsString('- ' . $supportname . ':', $system, 'The model is not asked for it.');
        $this->assertStringContainsString('- Introduction:', $system);
        $stored = score_manager::decode_criteria(score_manager::current_score((int) $rec->id));
        $names = array_column($stored, 'name');
        $this->assertSame(array_map(fn($c) => $c['name'], $criteria), $names, 'In rubric order.');
        $support = $stored[array_search($supportname, $names, true)];
        // Two of the three sources named (the CDC with its year, the NIH without), two required: one short of a year.
        $this->assertSame(4, $support['score']);
        $this->assertTrue($support['assessed']);
        $this->assertStringContainsString('Centers for Disease Control and Prevention', $support['feedback']);
        $this->assertStringContainsString('National Institutes of Health', $support['feedback']);
        $this->assertSame('Proficient', $support['level']);
    }

    /**
     * On the core route a video attempt with body language and slide design
     * on is scored from the transcript alone: no vision, slide vision or
     * judge call, nothing withheld, and no body language section at all,
     * since no frames are taken on core (D26). Vendor keys set on the site
     * make no difference.
     *
     * @return void
     */
    public function test_core_route_scores_without_vision_or_judge(): void {
        global $DB;

        set_config('airoute', 'core', 'mod_presenterai');
        set_config('claudeapikey', 'c', 'mod_presenterai');
        set_config('openaiapikey', 'o', 'mod_presenterai');
        $prompts = [];
        \mod_presenterai\local\ai\core_ai_client::set_test_processor(
            function (int $contextid, int $userid, string $prompt) use (&$prompts): array {
                $prompts[] = $prompt;
                return ['success' => true, 'text' => self::default_answer(), 'errorcode' => 0];
            }
        );
        route_resolver::set_test_stt(self::fake_stt([self::TRANSCRIPT]));

        $instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $this->course->id,
            'grade' => 100,
            'videovision' => 1,
            'slidesenabled' => 1,
            'slidevision' => 1,
        ]);
        $this->instance = $instance;
        $this->ctx = \context_module::instance($instance->cmid);
        $rec = $this->recording_with_media(['presenteraiid' => $instance->id, 'frameskey' => 'sheet.jpg']);

        try {
            $this->score((int) $rec->id);
        } finally {
            \mod_presenterai\local\ai\core_ai_client::set_test_processor(null);
        }

        $after = $this->reload((int) $rec->id);
        $this->assertSame('scored', $after->status);
        $this->assertCount(1, $prompts, 'Only the scoring call went to core.');
        $score = $DB->get_record('presenterai_score', ['recordingid' => $rec->id], '*', MUST_EXIST);
        $this->assertEmpty($score->visualstatus, 'A core attempt says something about body language.');
        $this->assertNull($score->visualsummary);
        $this->assertStringNotContainsString(get_string('feedback_withheld', 'mod_presenterai'), (string) $score->feedback);
        $this->assertGreaterThan(0, (int) $score->rawmax);
        foreach (['video_vision', 'slide_vision', 'judge'] as $action) {
            $this->assertFalse(
                $DB->record_exists('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => $action]),
                $action . ' ran on the core route.'
            );
        }
        $this->assertFalse($DB->record_exists('presenterai_gatelog', ['recordingid' => $rec->id]));
    }

    /**
     * The scoring temperature setting: unsaved means 0, blank or "default" means none, a bad value means none (D39).
     *
     * @return void
     */
    public function test_configured_temperature(): void {
        unset_config('scoringtemperature', 'mod_presenterai');
        $this->assertSame(0.0, scorer::configured_temperature());
        $cases = ['0' => 0.0, '0.2' => 0.2, '1' => 1.0, '1.5' => 1.5, '2' => 2.0, ' 0 ' => 0.0, '' => null,
            'default' => null, 'Default' => null, '3' => null, '-1' => null, 'abc' => null, '0.123' => null];
        foreach ($cases as $value => $expected) {
            set_config('scoringtemperature', (string) $value, 'mod_presenterai');
            $this->assertSame($expected, scorer::configured_temperature(), 'Value "' . $value . '"');
        }

        // The settings page refuses what the scorer would ignore.
        $setting = new \admin_setting_configtext(
            'mod_presenterai/scoringtemperature',
            'x',
            'x',
            scorer::DEFAULT_TEMPERATURE,
            scorer::TEMPERATURE_PATTERN
        );
        foreach (['', '0', '0.25', '2', 'default', 'DEFAULT'] as $ok) {
            $this->assertTrue($setting->validate($ok), 'Refused "' . $ok . '"');
        }
        foreach (['2.5', '-1', 'zero', '0,5', '1e1'] as $bad) {
            $this->assertNotTrue($setting->validate($bad), 'Accepted "' . $bad . '"');
        }
    }

    /**
     * A Gemini model that takes temperature is asked for the configured one; blank leaves it out (D39).
     *
     * @return void
     */
    public function test_temperature_sent_to_gemini_only_when_set(): void {
        route_resolver::set_test_stt(self::fake_stt([]));

        // Never saved: 0.
        unset_config('scoringtemperature', 'mod_presenterai');
        $client = self::fake_gemini([self::default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $this->score((int) $rec->id);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $this->assertCount(1, $client->calls);
        $this->assertSame(0.0, $client->calls[0][2]['temperature']);

        // Blank and "default": no temperature at all.
        foreach (['', 'default'] as $n => $value) {
            set_config('scoringtemperature', $value, 'mod_presenterai');
            $client = self::fake_gemini([self::default_answer()]);
            route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
            $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => $n + 2]);
            $this->score((int) $rec->id);
            $this->assertSame('scored', $this->reload((int) $rec->id)->status);
            $this->assertArrayNotHasKey('temperature', $client->calls[0][2], 'Value "' . $value . '"');
        }
    }

    /**
     * Other routes, and Gemini models that ignore temperature, are never asked for one (D39).
     *
     * @return void
     */
    public function test_no_temperature_off_gemini(): void {
        set_config('scoringtemperature', '0', 'mod_presenterai');
        $openai = self::fake_client([self::default_answer()]);
        $this->assertNull(scorer::temperature_for($openai));
        $this->assertNull(scorer::temperature_for(self::fake_gemini([], 'gemini-3.6-flash')));
        $this->assertSame(0.0, scorer::temperature_for(self::fake_gemini([])));

        route_resolver::set_test_stt(self::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $openai);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $this->score((int) $rec->id);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $this->assertArrayNotHasKey('temperature', $openai->calls[0][2]);
    }

    /**
     * A reply cut off at temperature 0 is tried once more at temperature 0 (D40).
     *
     * Both calls are usage rows; the pair is one hit on the rate limiter.
     *
     * @return void
     */
    public function test_truncation_retries_once_at_same_temperature(): void {
        global $DB;

        unset_config('scoringtemperature', 'mod_presenterai');
        route_resolver::set_test_stt(self::fake_stt([]));
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::TRUNCATED, 'Gemini stopped at its output token limit'),
            self::default_answer(),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $userid = (int) $this->learner->id;

        $out = $this->score((int) $rec->id);

        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $this->assertCount(2, $client->calls);
        $this->assertSame(0.0, $client->calls[0][2]['temperature']);
        $this->assertSame(0.0, $client->calls[1][2]['temperature']);
        // The request is the same call again.
        $this->assertSame($client->calls[0][2], $client->calls[1][2]);
        $this->assertSame($client->calls[0][0], $client->calls[1][0]);
        $this->assertSame($client->calls[0][1], $client->calls[1][1]);

        $this->assertSame(2, $DB->count_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'score']));
        $this->assertStringContainsString('truncated', $out);
        $this->assertStringContainsString('same temperature', $out);
        $this->assertStringNotContainsString('wind turbines', $out, 'The transcript reached the task log.');
        $this->assertStringNotContainsString('test-key', $out, 'The key reached the task log.');

        // One hit: the rest of the allowance is still there.
        for ($i = 1; $i < rate_limiter::SCORE_MAX; $i++) {
            $this->assertFalse(rate_limiter::hit('score', $userid, rate_limiter::SCORE_MAX, rate_limiter::SCORE_WINDOW));
        }
        $this->assertTrue(rate_limiter::hit('score', $userid, rate_limiter::SCORE_MAX, rate_limiter::SCORE_WINDOW));
    }

    /**
     * An unreadable reply also gets the retry at the same temperature; a 4xx that names temperature drops it (D40).
     *
     * @return void
     */
    public function test_unreadable_reply_and_temperature_refusal_retry(): void {
        unset_config('scoringtemperature', 'mod_presenterai');
        route_resolver::set_test_stt(self::fake_stt([]));
        $failures = [
            'cut off JSON' => '{"criteria": [{"name": "Introduction", "score": 4, "feedb',
            'empty reply' => ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'No content in the response'),
            '4xx on temperature' => ai_exception::for_reason(
                ai_exception::HTTP_4XX,
                'INVALID_ARGUMENT: temperature is not supported for this model'
            ),
        ];
        $n = 1;
        foreach ($failures as $label => $failure) {
            $client = self::fake_gemini([$failure, self::default_answer()]);
            route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
            $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => $n++]);
            $this->score((int) $rec->id);
            $this->assertSame('scored', $this->reload((int) $rec->id)->status, $label);
            $this->assertCount(2, $client->calls, $label);
            if ($label === '4xx on temperature') {
                $this->assertArrayNotHasKey('temperature', $client->calls[1][2], $label);
            } else {
                $this->assertSame(0.0, $client->calls[1][2]['temperature'], $label);
            }
        }
    }

    /**
     * A failed call logs the provider's own error text, with any key removed, not only the reason code.
     *
     * @return void
     */
    public function test_failure_logs_provider_error_text(): void {
        route_resolver::set_test_stt(self::fake_stt([]));
        $key = 'AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKE12345';
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::BILLING,
                'HTTP 402: RESOURCE_EXHAUSTED: Your prepayment credits are depleted. key=' . $key . str_repeat(' x', 400)),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $out = $this->score((int) $rec->id);
        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertStringContainsString('was not scored (billing)', $out);
        $this->assertStringContainsString('HTTP 402: RESOURCE_EXHAUSTED: Your prepayment credits are depleted.', $out);
        $this->assertStringNotContainsString($key, $out);
        $this->assertStringContainsString('[key]', $out);
        $line = array_values(array_filter(explode("\n", $out), fn($l) => str_contains($l, 'was not scored')))[0];
        $this->assertLessThan(600, strlen($line));
    }

    /**
     * A reply that did not parse may carry the model's text, which can quote the learner, so it is not logged.
     *
     * @return void
     */
    public function test_failure_does_not_log_model_output(): void {
        route_resolver::set_test_stt(self::fake_stt([]));
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'Unrecognised response: the learner said PRIVATEWORDS'),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $out = $this->score((int) $rec->id);
        $this->assertStringContainsString('was not scored (bad_response).', $out);
        $this->assertStringNotContainsString('PRIVATEWORDS', $out);
    }

    /**
     * When the retry fails too there is one last call at the model default (D40).
     *
     * If that fails, its failure is handled as any scoring failure is.
     *
     * @return void
     */
    public function test_second_failure_is_handled_as_before(): void {
        global $DB;

        unset_config('scoringtemperature', 'mod_presenterai');
        route_resolver::set_test_stt(self::fake_stt([]));

        // Cut off at temperature 0 twice (a model that loops): the third call is at the model default and scores.
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::TRUNCATED),
            ai_exception::for_reason(ai_exception::TRUNCATED),
            self::default_answer(),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => 3]);
        $out = $this->score((int) $rec->id);
        $this->assertSame('scored', $this->reload((int) $rec->id)->status);
        $this->assertCount(3, $client->calls);
        $this->assertSame(0.0, $client->calls[1][2]['temperature']);
        $this->assertArrayNotHasKey('temperature', $client->calls[2][2]);
        $this->assertStringContainsString('model default', $out);

        // Cut off three times: the row fails with the truncated reason, and there is no fourth call.
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::TRUNCATED),
            ai_exception::for_reason(ai_exception::TRUNCATED),
            ai_exception::for_reason(ai_exception::TRUNCATED),
            self::default_answer(),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT]);
        $out = $this->score((int) $rec->id);
        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
        $this->assertCount(3, $client->calls);
        $this->assertStringContainsString('was not scored (truncated)', $out);
        $this->assertSame(3, $DB->count_records('presenterai_aiusage', ['recordingid' => $rec->id, 'action' => 'score']));

        // A transient failure on the retry is thrown for the task to retry, as it would be on a first call.
        $client = self::fake_gemini([
            ai_exception::for_reason(ai_exception::TRUNCATED),
            ai_exception::for_reason(ai_exception::HTTP_5XX),
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => 2]);
        try {
            $this->score((int) $rec->id, true);
            $this->fail('A transient failure on the retry was swallowed while task retries remained.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::HTTP_5XX, $e->reason);
        }
        $this->assertCount(2, $client->calls);
        $this->assertSame('scoring', $this->reload((int) $rec->id)->status);
    }

    /**
     * Failures that aren't about the reply's sampling get no retry, and nothing retries without a temperature (D39).
     *
     * @return void
     */
    public function test_no_retry_for_other_errors_or_without_temperature(): void {
        unset_config('scoringtemperature', 'mod_presenterai');
        route_resolver::set_test_stt(self::fake_stt([]));
        $n = 1;
        $failures = [
            ai_exception::for_reason(ai_exception::REFUSAL),
            ai_exception::for_reason(ai_exception::HTTP_4XX, 'PERMISSION_DENIED: API key not valid'),
            ai_exception::for_reason(ai_exception::NOT_CONFIGURED),
            ai_exception::for_reason(ai_exception::TOO_LARGE),
            ai_exception::for_reason(ai_exception::HTTP_429),
            ai_exception::for_reason(ai_exception::TIMEOUT),
            ai_exception::for_reason(ai_exception::RATE_LIMITED),
        ];
        foreach ($failures as $failure) {
            $this->assertFalse(scorer::retry_at_default_temperature($failure), $failure->reason);
            $client = self::fake_gemini([$failure, self::default_answer()]);
            route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
            $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => $n++]);
            try {
                $this->score((int) $rec->id, false);
            } catch (ai_exception $e) {
                $this->assertSame($failure->reason, $e->reason);
            }
            $this->assertCount(1, $client->calls, $failure->reason);
            $this->assertNotSame('scored', $this->reload((int) $rec->id)->status, $failure->reason);
        }

        // With the setting blank no temperature was sent, so a cut off reply isn't retried.
        set_config('scoringtemperature', '', 'mod_presenterai');
        $client = self::fake_gemini([ai_exception::for_reason(ai_exception::TRUNCATED), self::default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->recording_with_media(['transcript' => self::TRANSCRIPT, 'attemptnumber' => $n]);
        $this->score((int) $rec->id);
        $this->assertCount(1, $client->calls);
        $this->assertSame('failed', $this->reload((int) $rec->id)->status);
    }

    /**
     * The extracted model path allowlists what the model returned and logs one usage row for the given user.
     *
     * @return void
     */
    public function test_model_criteria_returns_allowlisted_criteria_and_logs_usage(): void {
        global $DB;
        $client = self::fake_client([self::default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $prompted = [];
        foreach (rubric_manager::resolve($this->instance, $this->ctx)['criteria'] as $criterion) {
            $prompted[rubric_manager::normalise_name((string) $criterion['name'])] = $criterion;
        }

        $out = scorer::model_criteria([
            'instance' => $this->instance,
            'ctx' => $this->ctx,
            'prompted' => $prompted,
            'transcript' => self::TRANSCRIPT,
            'prompt' => [
                'topictitle' => '',
                'durationseconds' => 60,
                'slides' => '',
                'visualblock' => '',
                'wantsummary' => false,
                'previous' => null,
            ],
            'userid' => (int) $this->learner->id,
            'recordingid' => 0,
            'bucket' => 'score',
            'bucketmax' => rate_limiter::SCORE_MAX,
            'bucketwindow' => rate_limiter::SCORE_WINDOW,
        ]);

        $this->assertCount(count($prompted), $out['criteria']);
        $this->assertSame('A clear talk.', $out['decoded']['overall']);
        $this->assertCount(1, $client->calls);
        $usage = $DB->get_records('presenterai_aiusage');
        $this->assertCount(1, $usage);
        $row = reset($usage);
        $this->assertSame((int) $this->learner->id, (int) $row->userid);
        $this->assertSame(0, (int) $row->recordingid);
    }
}
