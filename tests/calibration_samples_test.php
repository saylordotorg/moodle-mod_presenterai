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
use mod_presenterai\local\ai\http_client;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\calibration;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\local\rubric_manager;
use mod_presenterai\task\score_calibration_sample;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');
require_once(__DIR__ . '/video_vision_test.php');

/**
 * Calibration samples: adding them, marking them, and scoring them by the production path.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\calibration_samples
 * @covers     \mod_presenterai\task\score_calibration_sample
 */
final class calibration_samples_test extends \advanced_testcase {
    /** @var string A transcript long enough to score. */
    private const TRANSCRIPT = 'Good afternoon. Today I will explain how wind turbines turn moving air into electricity, '
        . 'why their blades are shaped the way they are, and what that means for the cost of power.';

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \stdClass The instructor. */
    private \stdClass $teacher;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /**
     * One activity, an instructor, and scoring and transcription doubles.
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
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$this->default_answer()]));
    }

    /**
     * Never leave a double or a test clock behind for the next test class.
     *
     * @return void
     */
    protected function tearDown(): void {
        route_resolver::reset_test_doubles();
        rate_limiter::set_test_now(null);
        http_client::set_test_handler(null);
        parent::tearDown();
    }

    /**
     * Every default criterion at this level, as the scoring model would answer.
     *
     * @param int $level The level.
     * @return string JSON.
     */
    private function default_answer(int $level = 5): string {
        $scores = [];
        foreach (rubric_manager::default_criteria() as $criterion) {
            $scores[$criterion['name']] = [$level, true];
        }
        return scorer_test::answer($scores);
    }

    /**
     * Point the activity at a new rubric with these criteria.
     *
     * @param array[] $criteria Rubric criteria as the editor stores them.
     * @return void
     */
    private function use_rubric(array $criteria): void {
        global $DB;
        $rubric = $this->gen->create_rubric(['contextid' => $this->ctx->id, 'criteria' => json_encode($criteria)]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $this->instance->rubricid = $rubric->id;
    }

    /**
     * A generated sample, ready to score.
     *
     * @param int $createdby The instructor.
     * @return int The sample id.
     */
    private function generated_sample(int $createdby = 0): int {
        global $DB;
        $id = calibration_samples::add_generated_placeholders(
            (int) $this->instance->id,
            1,
            $createdby ?: (int) $this->teacher->id
        )[0];
        $DB->update_record('presenterai_calsample', (object) [
            'id' => $id,
            'transcript' => self::TRANSCRIPT,
            'durationseconds' => 90,
            'aistatus' => calibration_samples::STATUS_PENDING,
        ]);
        return $id;
    }

    /**
     * An attempt with a transcript.
     *
     * @param array $fields Overrides.
     * @return \stdClass The recording row.
     */
    private function attempt(array $fields = []): \stdClass {
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        return $this->gen->create_recording($fields + [
            'presenteraiid' => $this->instance->id,
            'userid' => $learner->id,
            'transcript' => self::TRANSCRIPT,
            'durationseconds' => 75,
        ]);
    }

    /**
     * A generated sample is scored, gets AI scores and a model, no score row, and logs usage for the instructor.
     *
     * @return void
     */
    public function test_scoring_a_generated_sample_stores_ai_scores_and_no_score_row(): void {
        global $DB;
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $sample = $DB->get_record('presenterai_calsample', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('scored', $sample->aistatus);
        $this->assertSame('fake-model', $sample->aimodel);
        $this->assertNotSame('', $sample->airoute);
        $this->assertCount(count(rubric_manager::default_criteria()), json_decode($sample->aiscores, true));
        $this->assertSame(0, $DB->count_records('presenterai_score'));
        $usage = $DB->get_records('presenterai_aiusage');
        $this->assertCount(1, $usage);
        $this->assertSame((int) $this->teacher->id, (int) reset($usage)->userid);
    }

    /**
     * The active calibration doesn't touch a sample's AI scores.
     *
     * @return void
     */
    public function test_scoring_does_not_apply_the_active_calibration(): void {
        global $DB;
        $first = rubric_manager::normalise_name((string) rubric_manager::default_criteria()[0]['name']);
        calibration::save($this->instance, $this->ctx, [$first => [5 => 4]], [], (int) $this->teacher->id);
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $stored = json_decode($DB->get_field('presenterai_calsample', 'aiscores', ['id' => $id]), true);
        $entry = null;
        foreach ($stored as $candidate) {
            if (rubric_manager::normalise_name((string) $candidate['name']) === $first) {
                $entry = $candidate;
            }
        }
        $this->assertNotNull($entry);
        $this->assertSame(5, (int) $entry['score']);
        $this->assertArrayNotHasKey('calibrated', $entry);
    }

    /**
     * Visual and code scored criteria are neither asked for nor stored.
     *
     * @return void
     */
    public function test_visual_and_code_scored_criteria_are_not_in_the_sample_scores(): void {
        global $DB;
        $levels = rubric_manager::preset_criteria(rubric_manager::PRESET_PRACTICE, false)[0]['levels'];
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Citing', 'description' => 'd', 'max_score' => 5, 'sources' => true, 'levels' => $levels],
            ['name' => 'Gestures', 'description' => 'd', 'max_score' => 5, 'visual' => true],
        ]);
        $DB->set_field('presenterai', 'sources', 'A source, 2020', ['id' => $this->instance->id]);
        $this->instance->sources = 'A source, 2020';
        $client = scorer_test::fake_client([scorer_test::answer([
            'Introduction' => [4, true],
            'Citing' => [5, true],
            'Gestures' => [5, true],
        ])]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $stored = json_decode($DB->get_field('presenterai_calsample', 'aiscores', ['id' => $id]), true);
        $names = array_map(static fn($entry) => $entry['name'], $stored);
        $this->assertSame(['Introduction'], $names);
        $this->assertStringNotContainsString('Gestures', $client->calls[0][1]);
        $this->assertStringNotContainsString('Citing', $client->calls[0][1]);
    }

    /**
     * Another activity's recording, a recording without a transcript, and a repeat are refused.
     *
     * @return void
     */
    public function test_add_attempt_rejects_another_activitys_recording_and_duplicates(): void {
        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id, 'grade' => 100]);
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $foreign = $this->gen->create_recording([
            'presenteraiid' => $other->id,
            'userid' => $learner->id,
            'transcript' => self::TRANSCRIPT,
        ]);
        try {
            calibration_samples::add_attempt($this->instance, (int) $foreign->id, (int) $this->teacher->id);
            $this->fail('Another activity\'s recording was accepted.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertInstanceOf(\invalid_parameter_exception::class, $e);
        }

        $silent = $this->attempt(['transcript' => '']);
        try {
            calibration_samples::add_attempt($this->instance, (int) $silent->id, (int) $this->teacher->id);
            $this->fail('A recording without a transcript was accepted.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertInstanceOf(\invalid_parameter_exception::class, $e);
        }

        $rec = $this->attempt();
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $sample = calibration_samples::list((int) $this->instance->id)[$id];
        $this->assertSame('pending', $sample->aistatus);
        $this->assertSame(75, (int) $sample->durationseconds);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(score_calibration_sample::class));

        $this->expectException(\invalid_parameter_exception::class);
        calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
    }

    /**
     * An attempt sample whose transcript is emptied is listed as unusable, and scoring it fails it.
     *
     * @return void
     */
    public function test_attempt_sample_is_unusable_after_its_transcript_is_emptied(): void {
        global $DB;
        $rec = $this->attempt();
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $this->assertTrue(calibration_samples::list((int) $this->instance->id)[$id]->usable);

        $DB->set_field('presenterai_recording', 'transcript', '', ['id' => $rec->id]);

        $this->assertFalse(calibration_samples::list((int) $this->instance->id)[$id]->usable);
        $this->assertSame('', calibration_samples::transcript($DB->get_record('presenterai_calsample', ['id' => $id])));
        calibration_samples::score($id);
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
    }

    /**
     * A second save replaces the first, and unknown names and out of range levels are dropped.
     *
     * @return void
     */
    public function test_save_mark_upserts_and_drops_unknown_names_and_bad_levels(): void {
        global $DB;
        $names = array_map(
            static fn($c) => rubric_manager::normalise_name((string) $c['name']),
            rubric_manager::default_criteria()
        );
        $id = $this->generated_sample();

        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, [
            $names[0] => 4,
            $names[1] => 6,
            $names[2] => 0,
            'nonesuch' => 3,
        ], 'First look.');
        $marks = calibration_samples::marks([$id]);
        $this->assertCount(1, $marks[$id]);
        $this->assertSame([$names[0] => 4], $marks[$id][0]->levels);
        $this->assertSame('First look.', $marks[$id][0]->ratercomment);

        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, [$names[1] => 2], '');
        $marks = calibration_samples::marks([$id]);
        $this->assertCount(1, $marks[$id]);
        $this->assertSame([$names[1] => 2], $marks[$id][0]->levels);
        $this->assertNull($marks[$id][0]->ratercomment);
        $this->assertSame(1, $DB->count_records('presenterai_calmark', ['sampleid' => $id]));

        calibration_samples::delete((int) $this->instance->id, $id);
        $this->assertSame(0, $DB->count_records('presenterai_calmark'));
        $this->assertSame(0, $DB->count_records('presenterai_calsample'));
    }

    /**
     * A user who may not use AI on the activity can't have a sample scored, and no model is called.
     *
     * @return void
     */
    public function test_instructor_without_useai_fails_the_sample(): void {
        global $DB;
        $outsider = $this->getDataGenerator()->create_user();
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample((int) $outsider->id);

        calibration_samples::score($id);

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertCount(0, $client->calls);
    }

    /**
     * Scoring runs as the user whose action queued it: their right to use the AI, their rate limit and
     * their usage row, even when the sample's creator may no longer use the AI.
     *
     * @return void
     */
    public function test_scoring_runs_as_the_acting_user(): void {
        global $DB;
        $outsider = $this->getDataGenerator()->create_user();
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample((int) $outsider->id);
        calibration_samples::queue_scoring($id, (int) $this->teacher->id);

        $tasks = \core\task\manager::get_adhoc_tasks(score_calibration_sample::class);
        $this->assertSame((int) $this->teacher->id, (int) reset($tasks)->get_custom_data()->userid);
        ob_start();
        $this->runAdhocTasks(score_calibration_sample::class);
        ob_end_clean();

        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $usage = $DB->get_records('presenterai_aiusage');
        $this->assertCount(1, $usage);
        $this->assertSame((int) $this->teacher->id, (int) reset($usage)->userid);
        $this->assertSame((int) $this->teacher->id, (int) $client->calls[0][2]['userid']);
    }

    /**
     * The acting user's rate limit is the one that counts.
     *
     * @return void
     */
    public function test_scoring_counts_against_the_acting_users_limit(): void {
        global $DB;
        rate_limiter::set_test_now(1900000000);
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        for ($i = 0; $i < rate_limiter::CALSCORE_MAX; $i++) {
            rate_limiter::hit('calscore', (int) $other->id, rate_limiter::CALSCORE_MAX, rate_limiter::CALSCORE_WINDOW);
        }
        $id = $this->generated_sample();

        ob_start();
        calibration_samples::score($id, true, 0, (int) $other->id);
        ob_end_clean();
        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));

        calibration_samples::score($id);
        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
    }

    /**
     * When neither the acting user nor the creator may use the AI, the sample fails with no call; when only
     * the acting user can't, the creator is used.
     *
     * @return void
     */
    public function test_scoring_falls_back_to_the_creator_and_fails_when_neither_may(): void {
        global $DB;
        $outsider = $this->getDataGenerator()->create_user();
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample();

        calibration_samples::score($id, true, 0, (int) $outsider->id);
        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame((int) $this->teacher->id, (int) $DB->get_field('presenterai_aiusage', 'userid', []));

        $DB->delete_records('presenterai_aiusage');
        $blocked = $this->generated_sample((int) $outsider->id);
        calibration_samples::score($blocked, true, 0, (int) $outsider->id);
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $blocked]));
        $this->assertCount(1, $client->calls);
    }

    /**
     * A written sample on an activity with topics is scored with the topic it was written on.
     *
     * @return void
     */
    public function test_generated_sample_is_scored_with_the_topic_it_was_written_on(): void {
        $this->gen->create_topic(['presenteraiid' => $this->instance->id, 'title' => 'Tidal power at scale']);
        $this->gen->create_topic(['presenteraiid' => $this->instance->id, 'title' => 'Rooftop solar']);
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $prompt = $client->calls[0][0] . $client->calls[0][1];
        $this->assertStringContainsString('Tidal power at scale', $prompt);
        $this->assertStringNotContainsString('Rooftop solar', $prompt);
        $written = \mod_presenterai\local\calibration_generator::prompt($this->instance, $this->ctx, 'weak')['user'];
        $this->assertStringContainsString('Tidal power at scale', $written);
    }

    /**
     * Over the limit, the sample stays pending and is queued again for later.
     *
     * @return void
     */
    public function test_rate_limited_sample_is_queued_again_and_stays_pending(): void {
        global $DB;
        $now = 1900000000;
        rate_limiter::set_test_now($now);
        for ($i = 0; $i < rate_limiter::CALSCORE_MAX; $i++) {
            rate_limiter::hit('calscore', (int) $this->teacher->id, rate_limiter::CALSCORE_MAX, rate_limiter::CALSCORE_WINDOW);
        }
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample();

        ob_start();
        calibration_samples::score($id);
        ob_end_clean();

        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertCount(0, $client->calls);
        $tasks = \core\task\manager::get_adhoc_tasks(score_calibration_sample::class);
        $this->assertCount(1, $tasks);
        $this->assertGreaterThanOrEqual(time() + 59, reset($tasks)->get_next_run_time());
    }

    /**
     * Run as a real adhoc task, a rate limited sample leaves a new task row behind, and the repeats are capped.
     *
     * @return void
     */
    public function test_rate_limited_sample_is_requeued_when_run_as_a_task(): void {
        global $DB;
        rate_limiter::set_test_now(1900000000);
        for ($i = 0; $i < rate_limiter::CALSCORE_MAX; $i++) {
            rate_limiter::hit('calscore', (int) $this->teacher->id, rate_limiter::CALSCORE_MAX, rate_limiter::CALSCORE_WINDOW);
        }
        $outsider = $this->getDataGenerator()->create_user();
        $id = $this->generated_sample((int) $outsider->id);
        calibration_samples::queue_scoring($id, (int) $this->teacher->id);

        ob_start();
        $this->runAdhocTasks(score_calibration_sample::class);
        ob_end_clean();

        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $tasks = \core\task\manager::get_adhoc_tasks(score_calibration_sample::class);
        $this->assertCount(1, $tasks);
        $this->assertSame(1, (int) reset($tasks)->get_custom_data()->deferrals);
        // The acting user survives the requeue, so the next run is checked and limited as them.
        $this->assertSame((int) $this->teacher->id, (int) reset($tasks)->get_custom_data()->userid);

        // At the cap the sample is failed instead of queued again.
        ob_start();
        calibration_samples::score($id, true, \mod_presenterai\local\scorer::MAX_DEFERRALS, (int) $this->teacher->id);
        ob_end_clean();
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
    }

    /**
     * Once retries are spent a transient failure fails the sample instead of throwing.
     *
     * @return void
     */
    public function test_transient_failure_fails_the_sample_when_retries_are_spent(): void {
        global $DB;
        $transient = ai_exception::for_reason(ai_exception::TIMEOUT);
        $this->assertTrue($transient->transient);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([$transient, $transient]));
        $id = $this->generated_sample();

        try {
            calibration_samples::score($id, true);
            $this->fail('A transient failure was not rethrown.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::TIMEOUT, $e->reason);
        }
        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));

        ob_start();
        calibration_samples::score($id, false);
        ob_end_clean();
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
    }

    /**
     * An attempt sample is scored like an attempt: its topic title is in the prompt, and the usage row
     * carries the recording and the instructor.
     *
     * @return void
     */
    public function test_attempt_sample_is_scored_with_its_topic_and_logged_for_the_instructor(): void {
        global $DB;
        $topic = $this->gen->create_topic(['presenteraiid' => $this->instance->id, 'title' => 'Harnessing the wind']);
        $client = scorer_test::fake_client([$this->default_answer()]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $rec = $this->attempt(['topicid' => $topic->id]);
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);

        calibration_samples::score($id);

        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertNull($DB->get_field('presenterai_calsample', 'audiomodel', ['id' => $id]), 'No audio scored it.');
        $this->assertStringContainsString('Harnessing the wind', $client->calls[0][0] . $client->calls[0][1]);
        $this->assertSame(0, $DB->count_records('presenterai_score'));
        $usage = $DB->get_records('presenterai_aiusage');
        $this->assertCount(1, $usage);
        $row = reset($usage);
        $this->assertSame((int) $this->teacher->id, (int) $row->userid);
        $this->assertSame((int) $rec->id, (int) $row->recordingid);
    }

    /**
     * With audio scoring on, an attempt sample's audio criterion is scored from the audio, and that
     * spend is logged for the instructor, not the learner.
     *
     * @return void
     */
    public function test_attempt_sample_audio_scoring_is_logged_for_the_instructor(): void {
        global $DB;
        set_config('audioscoring', 1, 'mod_presenterai');
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5, 'audio' => true],
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([
            scorer_test::answer(['Introduction' => [3, true], 'Delivery' => [3, true]]),
        ]));
        route_resolver::set_test_audio(new gemini_audio_client('k', 'gemini-3.1-flash-lite'));
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'delivery', 'score' => 5, 'feedback' => 'Well paced.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 600, 'candidatesTokenCount' => 20],
        ])]);
        $key = random_string(16) . '.webm';
        $rec = $this->attempt(['storagekey' => $key, 'mode' => 'audio']);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id,
            'component' => 'mod_presenterai',
            'filearea' => 'recording',
            'itemid' => $rec->id,
            'filepath' => '/',
            'filename' => $key,
        ], 'not really webm');
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);

        calibration_samples::score($id);

        $sample = $DB->get_record('presenterai_calsample', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('scored', $sample->aistatus);
        $byname = [];
        foreach (json_decode($sample->aiscores, true) as $entry) {
            $byname[$entry['name']] = $entry;
        }
        $this->assertSame('audio', $byname['Delivery']['basis']);
        $this->assertSame(5, (int) $byname['Delivery']['score']);
        // The audio model that scored it is recorded with the sample.
        $this->assertSame(
            calibration::audio_model_key(calibration::current_audio_model()),
            $sample->audiomodel
        );
        $this->assertNotSame('', (string) $sample->audiomodel);
        $audio = $DB->get_record('presenterai_aiusage', ['action' => 'audio_score'], '*', MUST_EXIST);
        $this->assertSame((int) $this->teacher->id, (int) $audio->userid);
        $this->assertSame((int) $rec->id, (int) $audio->recordingid);
    }

    /**
     * Marks can't be saved on, and samples can't be deleted from, another activity.
     *
     * @return void
     */
    public function test_another_activitys_sample_is_refused(): void {
        global $DB;
        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id, 'grade' => 100]);
        $id = $this->generated_sample();
        $name = rubric_manager::normalise_name((string) rubric_manager::default_criteria()[0]['name']);

        try {
            calibration_samples::save_mark((int) $other->id, $id, (int) $this->teacher->id, [$name => 3], '');
            $this->fail('A mark was saved on another activity\'s sample.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(0, $DB->count_records('presenterai_calmark'));
        }
        try {
            calibration_samples::delete((int) $other->id, $id);
            $this->fail('Another activity\'s sample was deleted.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(1, $DB->count_records('presenterai_calsample'));
        }
    }

    /**
     * On the Moodle core AI route calibration is unavailable, so the sample fails before any model call.
     *
     * @return void
     */
    public function test_sample_fails_on_the_core_route(): void {
        global $DB;
        $client = new class () implements \mod_presenterai\local\ai\client_interface {
            /** @var int Calls made. */
            public int $calls = 0;

            /**
             * Count the call.
             *
             * @param string $system The system prompt.
             * @param string $user The user message.
             * @param array $opts The options.
             * @return string
             */
            public function generate_text(string $system, string $user, array $opts = []): string {
                $this->calls++;
                return '';
            }

            /**
             * Images.
             *
             * @return bool
             */
            public function supports_images(): bool {
                return true;
            }

            /**
             * Structured output.
             *
             * @return bool
             */
            public function supports_json_schema(): bool {
                return true;
            }

            /**
             * The core route.
             *
             * @return string
             */
            public function route(): string {
                return 'core';
            }

            /**
             * A model name.
             *
             * @return string
             */
            public function model(): string {
                return 'core-model';
            }

            /**
             * Usage.
             *
             * @return array
             */
            public function last_usage(): array {
                return [];
            }
        };
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame(0, $client->calls);
    }

    /**
     * Scoring stores the rubric hash it was scored under.
     *
     * @return void
     */
    public function test_scoring_records_the_rubric_hash(): void {
        global $DB;
        $id = $this->generated_sample();

        calibration_samples::score($id);

        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $this->assertSame(
            calibration::rubric_hash($eligible, $this->instance),
            $DB->get_field('presenterai_calsample', 'rubrichash', ['id' => $id])
        );
    }

    /**
     * Mark a sample scored, under the current rubric and model unless told otherwise.
     *
     * @param int $id The sample.
     * @param array $fields Overrides.
     * @return void
     */
    private function set_scored(int $id, array $fields = []): void {
        global $DB;
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $DB->update_record('presenterai_calsample', (object) ($fields + [
            'id' => $id,
            'aistatus' => 'scored',
            'aiscores' => '[]',
            'airoute' => 'openai',
            'aimodel' => 'fake-model',
            'rubrichash' => calibration::rubric_hash($eligible, $this->instance),
        ]));
    }

    /**
     * Rescoring queues the stale and failed samples it can score, as the acting user, and nothing else.
     *
     * @return void
     */
    public function test_rescore_all_requeues_stale_and_failed_samples_only(): void {
        global $DB;
        $current = $this->generated_sample();
        $this->set_scored($current);
        $oldmodel = $this->generated_sample();
        $this->set_scored($oldmodel, ['aimodel' => 'old-model']);
        $oldrubric = $this->generated_sample();
        $this->set_scored($oldrubric, ['rubrichash' => sha1('another rubric')]);
        $nohash = $this->generated_sample();
        $this->set_scored($nohash, ['rubrichash' => null]);
        $failed = $this->generated_sample();
        $DB->set_field('presenterai_calsample', 'aistatus', 'failed', ['id' => $failed]);
        $unwritten = calibration_samples::add_generated_placeholders((int) $this->instance->id, 1, (int) $this->teacher->id)[0];
        $DB->set_field('presenterai_calsample', 'aistatus', 'failed', ['id' => $unwritten]);
        $writing = calibration_samples::add_generated_placeholders((int) $this->instance->id, 1, (int) $this->teacher->id)[0];
        $pending = $this->generated_sample();
        $rec = $this->attempt();
        $gone = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $this->set_scored($gone, ['aimodel' => 'old-model']);
        $DB->set_field('presenterai_recording', 'transcript', '', ['id' => $rec->id]);
        $DB->delete_records('task_adhoc');

        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->assertSame(4, calibration_samples::rescore_all((int) $this->instance->id, (int) $other->id));

        $queued = [];
        foreach (\core\task\manager::get_adhoc_tasks(score_calibration_sample::class) as $task) {
            $data = $task->get_custom_data();
            $queued[] = (int) $data->sampleid;
            $this->assertSame((int) $other->id, (int) $data->userid);
        }
        sort($queued);
        // A pending sample is left alone: it is waiting for its own task.
        $this->assertSame([$oldmodel, $oldrubric, $nohash, $failed], $queued);
        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $pending]));
        foreach ([$oldmodel, $oldrubric, $nohash, $failed] as $id) {
            $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        }
        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $current]));
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $unwritten]));
        $this->assertSame('generating', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $writing]));
        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $gone]));
    }

    /** @var string The note the vision double returns. */
    private const VISION_NOTE = 'VISION-NOTE. The hands move with the points in four of six frames and the eyes meet the lens.';

    /**
     * A rubric with a spoken and a visual criterion on an activity that counts it and takes frames, with
     * a vision double installed.
     *
     * @param array|null|false $reply The vision reply, null for usable evidence, or false for no vision client.
     * @return \mod_presenterai\local\ai\client_interface|null The vision double.
     */
    private function use_video(array|null|false $reply = null): ?\mod_presenterai\local\ai\client_interface {
        global $DB;
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Gestures', 'description' => 'Uses the hands.', 'max_score' => 5, 'visual' => true],
        ]);
        foreach (['videovision' => 1, 'visualscored' => 1, 'mode' => 'video'] as $field => $value) {
            $DB->set_field('presenterai', $field, $value, ['id' => $this->instance->id]);
            $this->instance->$field = $value;
        }
        if ($reply === false) {
            route_resolver::set_test_client(route_resolver::PURPOSE_VISION, null);
            return null;
        }
        $client = video_vision_test::fake_client([json_encode($reply ?? [
            'note' => self::VISION_NOTE, 'unusable_frames' => 0, 'confidence' => 'high',
        ])]);
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, $client);
        return $client;
    }

    /**
     * An attempt with a frame sheet stored behind it.
     *
     * @param array $fields Overrides.
     * @return \stdClass The recording row.
     */
    private function video_attempt(array $fields = []): \stdClass {
        $key = random_string(16) . '.jpg';
        $rec = $this->attempt($fields + ['storagekey' => random_string(16) . '.webm', 'frameskey' => $key]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id, 'component' => 'mod_presenterai', 'filearea' => 'frames',
            'itemid' => $rec->id, 'filepath' => '/', 'filename' => $key,
        ], video_vision_test::bright_sheet());
        return $rec;
    }

    /**
     * A scoring double answering both criteria.
     *
     * @return \mod_presenterai\local\ai\client_interface
     */
    private function two_criteria_client(): \mod_presenterai\local\ai\client_interface {
        $client = scorer_test::fake_client([scorer_test::answer(['Introduction' => [4, true], 'Gestures' => [3, true]])]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        return $client;
    }

    /**
     * The names in a sample's stored AI scores.
     *
     * @param int $id The sample.
     * @return string[]
     */
    private function scored_names(int $id): array {
        global $DB;
        $stored = json_decode((string) $DB->get_field('presenterai_calsample', 'aiscores', ['id' => $id]), true);
        return array_map(static fn($entry) => $entry['name'], $stored);
    }

    /**
     * A video sample gets its visual criterion scored from the still frames, as an attempt is, and records
     * the visual key; the learner's recording, rate limit and usage are untouched.
     *
     * @return void
     */
    public function test_video_sample_scores_the_visual_criterion_without_touching_the_learner(): void {
        global $DB;
        $vision = $this->use_video();
        $client = $this->two_criteria_client();
        $rec = $this->video_attempt();
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);

        calibration_samples::score($id);

        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame(['Introduction', 'Gestures'], $this->scored_names($id));
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $key = calibration::visual_key($eligible, $this->instance);
        $this->assertNotSame('', $key);
        $this->assertSame($key, $DB->get_field('presenterai_calsample', 'visualkey', ['id' => $id]));
        $this->assertSame(
            calibration::rubric_hash($eligible, $this->instance),
            $DB->get_field('presenterai_calsample', 'rubrichash', ['id' => $id])
        );
        $this->assertCount(1, $vision->calls);
        $this->assertStringContainsString('VISION-NOTE', $client->calls[0][0] . $client->calls[0][1]);
        $this->assertStringContainsString('Gestures', $client->calls[0][0] . $client->calls[0][1]);

        $row = $DB->get_record('presenterai_recording', ['id' => $rec->id]);
        $this->assertNull($row->visualevidence);
        $this->assertSame(0, (int) $row->visualevidenceat);
        $this->assertSame(0, $DB->count_records('presenterai_score'));
        $usage = $DB->get_records('presenterai_aiusage', null, 'id');
        $this->assertEqualsCanonicalizing(['video_vision', 'score'], array_column($usage, 'action'));
        foreach ($usage as $row) {
            $this->assertSame((int) $this->teacher->id, (int) $row->userid, $row->action);
        }
    }

    /**
     * A video sample with usable frames gives the Delivery pass the vision note, as an attempt does (1.0.1).
     *
     * @return void
     */
    public function test_video_sample_gives_delivery_the_vision_note(): void {
        set_config('audioscoring', 1, 'mod_presenterai');
        $this->use_video();
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5, 'audio' => true],
            ['name' => 'Gestures', 'description' => 'Uses the hands.', 'max_score' => 5, 'visual' => true],
        ]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([
            scorer_test::answer(['Introduction' => [3, true], 'Delivery' => [3, true], 'Gestures' => [3, true]]),
        ]));
        route_resolver::set_test_audio(new gemini_audio_client('k', 'gemini-3.1-flash-lite'));
        http_client::set_test_handler(fn() => ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['criteria' => [
                ['name' => 'Delivery', 'score' => 2, 'feedback' => 'You read your notes.', 'assessed' => true],
            ]])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 600, 'candidatesTokenCount' => 20],
        ])]);
        $audiokey = random_string(16) . '.ogg';
        $rec = $this->video_attempt(['audiokey' => $audiokey]);
        get_file_storage()->create_file_from_string([
            'contextid' => $this->ctx->id, 'component' => 'mod_presenterai', 'filearea' => 'audio',
            'itemid' => $rec->id, 'filepath' => '/', 'filename' => $audiokey,
        ], 'not really ogg');
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);

        calibration_samples::score($id);

        $requests = http_client::last_requests();
        $this->assertNotEmpty($requests, 'The audio pass was not called.');
        $body = json_decode(end($requests)['body'], true);
        $this->assertStringContainsString("<visual_evidence>\n" . self::VISION_NOTE, $body['contents'][0]['parts'][1]['text']);
    }

    /**
     * A generated sample, and attempts without frames, opted out or recorded as audio, are scored as before:
     * no visual criterion, no vision call, and no visual key.
     *
     * @return void
     */
    public function test_samples_without_frames_are_scored_as_before(): void {
        global $DB;
        $vision = $this->use_video();
        $samples = [
            'generated' => $this->generated_sample(),
            'no sheet' => calibration_samples::add_attempt(
                $this->instance,
                (int) $this->attempt()->id,
                (int) $this->teacher->id
            ),
            'opted out' => calibration_samples::add_attempt(
                $this->instance,
                (int) $this->video_attempt(['visualoptout' => 1])->id,
                (int) $this->teacher->id
            ),
            'audio' => calibration_samples::add_attempt(
                $this->instance,
                (int) $this->video_attempt(['mode' => 'audio'])->id,
                (int) $this->teacher->id
            ),
        ];
        foreach ($samples as $what => $id) {
            $client = $this->two_criteria_client();
            calibration_samples::score($id);
            $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]), $what);
            $this->assertSame(['Introduction'], $this->scored_names($id), $what);
            $this->assertNull($DB->get_field('presenterai_calsample', 'visualkey', ['id' => $id]), $what);
            $this->assertStringNotContainsString('Gestures', $client->calls[0][0] . $client->calls[0][1], $what);
        }
        $this->assertSame([], $vision->calls);
    }

    /**
     * Over the rater's calvision limit the sample is queued again unscored, never scored without its video.
     *
     * @return void
     */
    public function test_rate_limited_visual_pass_defers_the_sample(): void {
        global $DB;
        rate_limiter::set_test_now(1900000000);
        $vision = $this->use_video();
        $client = $this->two_criteria_client();
        for ($i = 0; $i < rate_limiter::CALSCORE_MAX; $i++) {
            rate_limiter::hit('calvision', (int) $this->teacher->id, rate_limiter::CALSCORE_MAX, rate_limiter::CALSCORE_WINDOW);
        }
        $id = calibration_samples::add_attempt($this->instance, (int) $this->video_attempt()->id, (int) $this->teacher->id);
        $DB->delete_records('task_adhoc');

        ob_start();
        calibration_samples::score($id, true, 0, (int) $this->teacher->id);
        ob_end_clean();

        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame([], $vision->calls);
        $this->assertSame([], $client->calls);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(score_calibration_sample::class));
    }

    /**
     * Unusable frames: the sample is scored without the visual criterion, and the visual key is recorded,
     * so it isn't offered for rescoring again and again.
     *
     * @return void
     */
    public function test_unusable_frames_score_without_the_visual_criterion(): void {
        global $DB;
        $this->use_video(['note' => 'Too dark.', 'unusable_frames' => 0, 'confidence' => 'low']);
        $client = $this->two_criteria_client();
        $id = calibration_samples::add_attempt($this->instance, (int) $this->video_attempt()->id, (int) $this->teacher->id);

        calibration_samples::score($id);

        $this->assertSame('scored', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame(['Introduction'], $this->scored_names($id));
        $this->assertStringNotContainsString('Gestures', $client->calls[0][0] . $client->calls[0][1]);
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $this->assertSame(
            calibration::visual_key($eligible, $this->instance),
            $DB->get_field('presenterai_calsample', 'visualkey', ['id' => $id])
        );
    }

    /**
     * Frames the site can't analyze are a transient failure: retried, then the sample fails.
     *
     * @return void
     */
    public function test_unavailable_vision_is_retried_then_fails(): void {
        global $DB;
        $this->use_video();
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, video_vision_test::fake_client([
            new ai_exception('http_5xx', true),
        ]));
        $client = $this->two_criteria_client();
        $id = calibration_samples::add_attempt($this->instance, (int) $this->video_attempt()->id, (int) $this->teacher->id);

        try {
            calibration_samples::score($id, true);
            $this->fail('Unavailable vision was not rethrown.');
        } catch (ai_exception $e) {
            $this->assertTrue($e->transient);
        }
        $this->assertDebuggingCalled();
        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));

        $this->use_video(false);
        ob_start();
        calibration_samples::score($id, false);
        ob_end_clean();
        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));
        $this->assertSame([], $client->calls);
    }

    /**
     * A sample with frames is stale while its visual key isn't the one now; one without frames never is
     * for a visual reason. rescorable() follows the same rule.
     *
     * @return void
     */
    public function test_visual_key_staleness_only_touches_samples_with_frames(): void {
        global $DB;
        $this->use_video();
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $key = calibration::visual_key($eligible, $this->instance);
        $model = calibration::current_model();
        $hash = calibration::rubric_hash($eligible, $this->instance);

        $video = calibration_samples::add_attempt($this->instance, (int) $this->video_attempt()->id, (int) $this->teacher->id);
        $this->set_scored($video, ['visualkey' => $key]);
        $plain = calibration_samples::add_attempt($this->instance, (int) $this->attempt()->id, (int) $this->teacher->id);
        $this->set_scored($plain);
        $generated = $this->generated_sample();
        $this->set_scored($generated);
        $DB->delete_records('task_adhoc');

        $list = calibration_samples::list((int) $this->instance->id);
        $this->assertTrue($list[$video]->hasframes);
        $this->assertFalse($list[$plain]->hasframes);
        $this->assertFalse($list[$generated]->hasframes);
        foreach ([$video, $plain, $generated] as $id) {
            $this->assertTrue(calibration_samples::is_current($list[$id], $model, $hash, '', $key), (string) $id);
        }
        $this->assertSame([], calibration_samples::rescorable($this->instance, $this->ctx));

        // Another visual key now (the vision model or a visual criterion changed): only the video sample.
        $this->assertFalse(calibration_samples::is_current($list[$video], $model, $hash, '', $key . 'x'));
        $this->assertTrue(calibration_samples::is_current($list[$plain], $model, $hash, '', $key . 'x'));
        $this->assertTrue(calibration_samples::is_current($list[$generated], $model, $hash, '', $key . 'x'));
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Gestures', 'description' => 'Uses the hands and face.', 'max_score' => 5, 'visual' => true],
        ]);
        $this->assertSame([$video], calibration_samples::rescorable($this->instance, $this->ctx));

        // Never scored with a visual key (scored before a visual criterion counted): stale too.
        $DB->set_field('presenterai_calsample', 'visualkey', null, ['id' => $video]);
        $list = calibration_samples::list((int) $this->instance->id);
        $this->assertFalse(calibration_samples::is_current($list[$video], $model, $hash, '', $key));

        // No visual key now: nothing is stale for a visual reason.
        $this->assertTrue(calibration_samples::is_current($list[$video], $model, $hash, '', ''));
    }

    /**
     * A visual level is kept only on a sample with frames.
     *
     * @return void
     */
    public function test_save_mark_drops_a_visual_level_on_a_sample_without_frames(): void {
        $this->use_video();
        $video = calibration_samples::add_attempt($this->instance, (int) $this->video_attempt()->id, (int) $this->teacher->id);
        $generated = $this->generated_sample();

        foreach ([$video, $generated] as $id) {
            calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, [
                'introduction' => 4,
                'gestures' => 3,
            ], '');
        }
        $marks = calibration_samples::marks([$video, $generated]);
        $this->assertSame(['introduction' => 4, 'gestures' => 3], $marks[$video][0]->levels);
        $this->assertSame(['introduction' => 4], $marks[$generated][0]->levels);
    }
}
