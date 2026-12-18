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

use mod_presenterai\local\ai\client_interface;
use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\audio_criteria;
use mod_presenterai\local\calibration;
use mod_presenterai\local\calibration_report;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\local\rubric_manager;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');

/**
 * The comparison of the AI's scores with the instructors' scores.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\calibration_report
 */
final class calibration_report_test extends \advanced_testcase {
    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /** @var \stdClass The first instructor. */
    private \stdClass $teacher;

    /** @var \stdClass The second instructor. */
    private \stdClass $second;

    /**
     * One activity, two instructors and a scoring model double.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        $course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id, 'grade' => 100]);
        $this->ctx = \context_module::instance($this->instance->cmid);
        $this->gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->second = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5],
        ]);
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
     * An AI score entry in the stored shape.
     *
     * @param string $name The criterion.
     * @param int $score The level.
     * @param array $extra More keys, such as 'assessed' or 'basis'.
     * @return array
     */
    private static function entry(string $name, int $score, array $extra = []): array {
        return $extra + ['name' => $name, 'score' => $score, 'max_score' => 5, 'feedback' => '', 'assessed' => true];
    }

    /**
     * Add a scored sample with the current model, and marks.
     *
     * @param array[] $entries The AI's entries.
     * @param array[] $raters One list of normalised name => level per rater, the first rater being the first instructor.
     * @param array $fields Overrides for the sample row.
     * @return int The sample id.
     */
    private function sample(array $entries, array $raters, array $fields = []): int {
        global $DB;
        $model = calibration::current_model();
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $id = $DB->insert_record('presenterai_calsample', (object) ($fields + [
            'presenteraiid' => $this->instance->id,
            'kind' => calibration_samples::KIND_GENERATED,
            'transcript' => 'A speech.',
            'durationseconds' => 60,
            'aiscores' => json_encode($entries),
            'aistatus' => calibration_samples::STATUS_SCORED,
            'airoute' => $model['route'],
            'aimodel' => $model['model'],
            'rubrichash' => calibration::rubric_hash($eligible, $this->instance),
            'createdby' => $this->teacher->id,
            'timecreated' => time(),
        ]));
        $users = [$this->teacher, $this->second];
        foreach ($raters as $index => $levels) {
            calibration_samples::save_mark((int) $this->instance->id, $id, (int) $users[$index]->id, $levels, '');
        }
        return $id;
    }

    /**
     * Add several samples that all have the same AI level and the same one rater's level on one criterion.
     *
     * @param string $name The criterion's display name.
     * @param int $count How many samples.
     * @param int $ai The AI's level.
     * @param int $human The rater's level.
     * @return void
     */
    private function samples(string $name, int $count, int $ai, int $human): void {
        for ($i = 0; $i < $count; $i++) {
            $this->sample([self::entry($name, $ai)], [[strtolower($name) => $human]]);
        }
    }

    /**
     * The report's entry for one criterion.
     *
     * @param array $report As build() returns it.
     * @param string $key The normalised name.
     * @return array
     */
    private static function row(array $report, string $key): array {
        foreach ($report['criteria'] as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
        self::fail('No row for ' . $key);
    }

    /**
     * A scoring model double that reports this route and model.
     *
     * @param string $route The route.
     * @param string $model The model.
     * @return client_interface
     */
    private static function client(string $route, string $model): client_interface {
        return new class ($route, $model) implements client_interface {
            /**
             * Hold the route and model.
             *
             * @param string $route The route.
             * @param string $model The model.
             */
            public function __construct(
                /** @var string The route. */
                private string $route,
                /** @var string The model. */
                private string $model
            ) {
            }

            /**
             * Answer nothing.
             *
             * @param string $system The system prompt.
             * @param string $user The user message.
             * @param array $opts The options.
             * @return string
             */
            public function generate_text(string $system, string $user, array $opts = []): string {
                return '';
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
             * Whether structured output is claimed.
             *
             * @return bool
             */
            public function supports_json_schema(): bool {
                return true;
            }

            /**
             * The route.
             *
             * @return string
             */
            public function route(): string {
                return $this->route;
            }

            /**
             * The model.
             *
             * @return string
             */
            public function model(): string {
                return $this->model;
            }

            /**
             * The last call's token usage.
             *
             * @return array
             */
            public function last_usage(): array {
                return [];
            }
        };
    }

    /**
     * A steady one-level bias across enough samples is measured and offered.
     *
     * @return void
     */
    public function test_counts_gap_exact_and_offer_for_a_consistent_bias(): void {
        $this->samples('Introduction', 12, 5, 4);

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertTrue($report['available']);
        $this->assertSame(12, $report['samples']);
        $this->assertSame(0, $report['stale']);
        $this->assertSame(0, $report['pending']);
        $row = self::row($report, 'introduction');
        $this->assertSame('Introduction', $row['name']);
        $this->assertSame(5, $row['max']);
        $this->assertSame(12, $row['n']);
        // Every pair is 5 - 4 = 1, so the mean gap is 12 / 12 = 1.0.
        $this->assertSame(1.0, $row['gap']);
        $this->assertSame(0, $row['exact']);
        // All twelve raters' levels are 4; none is 5.
        $this->assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 12, 5 => 0], $row['raterlevels']);
        $this->assertTrue($row['fewtop']);
        $this->assertNull($row['raterspread']);
        // Level 5 has 12 samples (3 needed) with median 4, so 5 becomes 4; the lower levels have none.
        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4], $row['table']);
        // Unadjusted error is 1 each time; held out, the other eleven teach 5 -> 4, so the error is 0.
        $this->assertSame(1.0, $row['before']);
        $this->assertSame(0.0, $row['after']);
        $this->assertTrue($row['offered']);
        $this->assertSame([], $row['mixed']);
        $this->assertFalse($row['audio']);
        // The second criterion has no pairs.
        $this->assertSame(0, self::row($report, 'delivery')['n']);
    }

    /**
     * With two raters the median is the human level, and their disagreement is reported.
     *
     * @return void
     */
    public function test_two_raters_use_the_median_and_report_their_spread(): void {
        $ai = [self::entry('Introduction', 4)];
        $this->sample($ai, [['introduction' => 3], ['introduction' => 5]]);
        $this->sample($ai, [['introduction' => 4], ['introduction' => 5]]);
        $this->sample($ai, [['introduction' => 4]]);

        $row = self::row(calibration_report::build($this->instance, $this->ctx), 'introduction');

        $this->assertSame(3, $row['n']);
        // Medians are 4, 4.5 and 4, against an AI level of 4: gaps 0, -0.5, 0; mean -0.5 / 3 = -0.1667 -> -0.17.
        $this->assertSame(-0.17, $row['gap']);
        // The 4.5 sits exactly between 4 and 5 and goes to the AI's 4, so all three are exact.
        $this->assertSame(3, $row['exact']);
        // Rounded human levels are 4, 4, 4.
        $this->assertSame(3, $row['raterlevels'][4]);
        // Only the two samples with two raters count: |3 - 5| = 2 and |4 - 5| = 1, mean 1.5.
        $this->assertSame(1.5, $row['raterspread']);
    }

    /**
     * A criterion nobody scored, and one the AI didn't assess, make no pairs.
     *
     * @return void
     */
    public function test_unscored_criterion_and_ai_not_assessed_are_left_out(): void {
        for ($i = 0; $i < 3; $i++) {
            $this->sample(
                [self::entry('Introduction', 3), self::entry('Delivery', 3, ['assessed' => false])],
                [['introduction' => 3, 'delivery' => 2]]
            );
        }
        // A sample whose rater scored only the first criterion: the second has an assessed AI entry, but no rater level.
        $this->sample(
            [self::entry('Introduction', 3), self::entry('Delivery', 4)],
            [['introduction' => 3]]
        );

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(4, $report['samples']);
        // Introduction: 4 samples, each with an assessed entry and a rater level.
        $this->assertSame(4, self::row($report, 'introduction')['n']);
        // Delivery: three were not assessed and the fourth had no rater level, so none.
        $delivery = self::row($report, 'delivery');
        $this->assertSame(0, $delivery['n']);
        $this->assertSame(0.0, $delivery['gap']);
        $this->assertFalse($delivery['offered']);
    }

    /**
     * An attempt sample whose recording is gone is skipped, and the report still builds.
     *
     * @return void
     */
    public function test_deleted_recording_sample_is_skipped(): void {
        global $DB;
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $learner->id,
            'transcript' => 'A speech that is long enough.',
        ]);
        $fields = ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null];
        $ai = [self::entry('Introduction', 3)];
        $this->sample($ai, [['introduction' => 3]], $fields);
        $this->sample($ai, [['introduction' => 3]]);
        $this->assertSame(2, calibration_report::build($this->instance, $this->ctx)['samples']);

        $DB->delete_records('presenterai_recording', ['id' => $rec->id]);
        $report = calibration_report::build($this->instance, $this->ctx);

        // Only the generated sample is left to count.
        $this->assertSame(1, $report['samples']);
        $this->assertSame(1, self::row($report, 'introduction')['n']);
    }

    /**
     * An audio criterion counts an attempt only when the audio scored it.
     *
     * @return void
     */
    public function test_audio_criterion_counts_only_attempt_samples_scored_from_audio(): void {
        $this->use_rubric([['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true]]);
        route_resolver::set_test_audio(new gemini_audio_client('k', 'audio-one'));
        $audiokey = calibration::audio_model_key(calibration::current_audio_model());
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        foreach ([audio_criteria::BASIS_AUDIO, audio_criteria::BASIS_TRANSCRIPT, null] as $basis) {
            $rec = $this->gen->create_recording([
                'presenteraiid' => $this->instance->id,
                'userid' => $learner->id,
                'transcript' => 'A speech that is long enough.',
            ]);
            $entry = self::entry('Pronunciation', 4, $basis === null ? [] : ['basis' => $basis]);
            $this->sample(
                [$entry],
                [['pronunciation' => 3]],
                ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null,
                    'audiomodel' => $basis === audio_criteria::BASIS_AUDIO ? $audiokey : null]
            );
        }

        // A generated sample can't carry audio scores, so even a stored basis of 'audio' doesn't count.
        $this->sample(
            [self::entry('Pronunciation', 1, ['basis' => audio_criteria::BASIS_AUDIO])],
            [['pronunciation' => 5]]
        );

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(4, $report['samples']);
        $row = self::row($report, 'pronunciation');
        $this->assertTrue($row['audio']);
        // Four samples, but only the attempt with basis 'audio' counts: AI 4 against rater 3.
        $this->assertSame(1, $row['n']);
        $this->assertSame(1.0, $row['gap']);
    }

    /**
     * A visual criterion's pairs come only from real attempts scored under the visual key now.
     *
     * @return void
     */
    public function test_visual_criterion_counts_only_video_samples_with_the_current_key(): void {
        global $DB;
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Gestures', 'description' => 'd', 'max_score' => 5, 'visual' => true],
        ]);
        foreach (['videovision' => 1, 'visualscored' => 1, 'mode' => 'video'] as $field => $value) {
            $DB->set_field('presenterai', $field, $value, ['id' => $this->instance->id]);
            $this->instance->$field = $value;
        }
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, self::client('openai', 'vision-one'));
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        $key = calibration::visual_key($eligible, $this->instance);
        $this->assertNotSame('', $key);
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        $attempt = function (bool $frames, ?string $visualkey, int $ai, int $rater) use ($learner): int {
            $rec = $this->gen->create_recording([
                'presenteraiid' => $this->instance->id,
                'userid' => $learner->id,
                'transcript' => 'A speech that is long enough.',
                'frameskey' => $frames ? random_string(10) . '.jpg' : null,
            ]);
            return $this->sample(
                [self::entry('Introduction', $ai), self::entry('Gestures', $ai, ['visual' => true])],
                [['introduction' => $rater, 'gestures' => $rater]],
                ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null,
                    'visualkey' => $visualkey]
            );
        };
        for ($i = 0; $i < 8; $i++) {
            $attempt(true, $key, 5, 4);
        }
        // Scored under another key: stale, so left out of both criteria.
        $attempt(true, 'openai:vision-zero:' . sha1('old'), 1, 5);
        // No frames: the rater's visual level is dropped, and the AI's visual entry doesn't count.
        $attempt(false, null, 3, 3);
        // A generated sample has no video at all.
        $this->sample(
            [self::entry('Introduction', 3), self::entry('Gestures', 1, ['visual' => true])],
            [['introduction' => 3, 'gestures' => 5]]
        );

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(10, $report['samples']);
        $this->assertSame(1, $report['stale']);
        $gestures = self::row($report, 'gestures');
        $this->assertTrue($gestures['visual']);
        $this->assertSame(8, $gestures['n']);
        $this->assertSame(1.0, $gestures['gap']);
        $this->assertTrue($gestures['offered']);
        $introduction = self::row($report, 'introduction');
        $this->assertFalse($introduction['visual']);
        $this->assertSame(10, $introduction['n']);

        // Another vision model now: the video samples go stale and no visual pair is left.
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, self::client('openai', 'vision-two'));
        $report = calibration_report::build($this->instance, $this->ctx);
        $this->assertSame(0, self::row($report, 'gestures')['n']);
        $this->assertSame(9, $report['stale']);
    }

    /**
     * An attempt sample scored from the audio, with its audio model recorded.
     *
     * @param \stdClass $learner Whose attempt it is.
     * @param int $ai The AI's level on both criteria.
     * @param int $rater The rater's level on both.
     * @param string|null $audiomodel The audio model key to record.
     * @return int The sample id.
     */
    private function audio_sample(\stdClass $learner, int $ai, int $rater, ?string $audiomodel): int {
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $learner->id,
            'transcript' => 'A speech that is long enough.',
        ]);
        return $this->sample(
            [self::entry('Introduction', $ai), self::entry('Pronunciation', $ai, ['basis' => audio_criteria::BASIS_AUDIO])],
            [['introduction' => $rater, 'pronunciation' => $rater]],
            ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null,
                'audiomodel' => $audiomodel]
        );
    }

    /**
     * After the site's audio model changes, samples it scored from the audio are stale: left out of the
     * comparison, offered for rescoring, and no table can be applied from them.
     *
     * @return void
     */
    public function test_audio_scored_samples_go_stale_when_the_audio_model_changes(): void {
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true],
        ]);
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        route_resolver::set_test_audio(new gemini_audio_client('k', 'audio-one'));
        $old = calibration::audio_model_key(calibration::current_audio_model());
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = $this->audio_sample($learner, 5, 4, $old);
        }
        $report = calibration_report::build($this->instance, $this->ctx);
        $this->assertSame(12, self::row($report, 'pronunciation')['n']);
        $this->assertTrue(self::row($report, 'pronunciation')['offered']);
        $this->assertSame([], calibration_samples::rescorable($this->instance, $this->ctx));

        route_resolver::set_test_audio(new gemini_audio_client('k', 'audio-two'));
        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(0, $report['samples']);
        $this->assertSame(12, $report['stale']);
        $this->assertSame(0, self::row($report, 'pronunciation')['n']);
        $this->assertFalse(self::row($report, 'pronunciation')['offered']);
        $this->assertSame([], calibration_report::tables_to_apply($report, ['pronunciation', 'introduction']));
        $this->assertEqualsCanonicalizing($ids, calibration_samples::rescorable($this->instance, $this->ctx));

        // A sample with an audio score but no recorded audio model is stale too.
        route_resolver::set_test_audio(new gemini_audio_client('k', 'audio-one'));
        $unknown = $this->audio_sample($learner, 5, 4, null);
        $this->assertSame([$unknown], calibration_samples::rescorable($this->instance, $this->ctx));
    }

    /**
     * Without audio-basis scores, the audio model makes no difference.
     *
     * @return void
     */
    public function test_samples_without_audio_scores_ignore_the_audio_model(): void {
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $learner->id,
            'transcript' => 'A speech that is long enough.',
        ]);
        $this->sample(
            [self::entry('Introduction', 4)],
            [['introduction' => 3]],
            ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null]
        );
        $this->sample([self::entry('Introduction', 4)], [['introduction' => 3]]);

        route_resolver::set_test_audio(new gemini_audio_client('k', 'audio-two'));
        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(2, $report['samples']);
        $this->assertSame(0, $report['stale']);
        $this->assertSame(2, self::row($report, 'introduction')['n']);
        $this->assertSame([], calibration_samples::rescorable($this->instance, $this->ctx));
    }

    /**
     * Samples scored by another model are counted as stale and not compared.
     *
     * @return void
     */
    public function test_stale_model_samples_are_counted_as_stale_and_left_out(): void {
        $ai = [self::entry('Introduction', 4)];
        $this->sample($ai, [['introduction' => 4]]);
        $this->sample($ai, [['introduction' => 4]]);
        $this->sample($ai, [['introduction' => 2]], ['aimodel' => 'an-older-model']);
        $this->sample($ai, [['introduction' => 2]], ['airoute' => 'another-route']);
        // A stale sample nobody has marked is not counted, as an unmarked current one isn't.
        $this->sample($ai, [], ['aimodel' => 'an-older-model']);
        $this->sample($ai, []);

        $report = calibration_report::build($this->instance, $this->ctx);

        // Two marked samples match the current model; two marked ones differ in model or route.
        $this->assertSame(2, $report['samples']);
        $this->assertSame(2, $report['stale']);
        $row = self::row($report, 'introduction');
        $this->assertSame(2, $row['n']);
        $this->assertSame(0.0, $row['gap']);
    }

    /**
     * Samples scored under another rubric hash, or none, are stale exactly like another model's.
     *
     * @return void
     */
    public function test_samples_scored_under_another_rubric_are_stale(): void {
        $ai = [self::entry('Introduction', 4)];
        $this->sample($ai, [['introduction' => 4]]);
        $this->sample($ai, [['introduction' => 2]], ['rubrichash' => sha1('an older rubric')]);
        $this->sample($ai, [['introduction' => 2]], ['rubrichash' => null]);
        $this->sample($ai, [], ['rubrichash' => null]);

        $report = calibration_report::build($this->instance, $this->ctx);
        $this->assertSame(1, $report['samples']);
        $this->assertSame(2, $report['stale']);
        $this->assertSame(1, self::row($report, 'introduction')['n']);

        // Editing the scoring guidance makes every sample stale.
        $this->instance->scoringguidance = 'Mark the opening hard.';
        $report = calibration_report::build($this->instance, $this->ctx);
        $this->assertSame(0, $report['samples']);
        $this->assertSame(3, $report['stale']);
    }

    /**
     * Samples still being written or scored are counted as pending, and nothing else is.
     *
     * @return void
     */
    public function test_pending_counts_generating_and_pending_samples_only(): void {
        $ai = [self::entry('Introduction', 4)];
        $this->sample($ai, [['introduction' => 4]]);
        $this->sample([], [], ['aistatus' => calibration_samples::STATUS_GENERATING, 'aiscores' => null]);
        $this->sample([], [], ['aistatus' => calibration_samples::STATUS_PENDING, 'aiscores' => null]);
        $this->sample([], [], ['aistatus' => calibration_samples::STATUS_FAILED, 'aiscores' => null]);

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(2, $report['pending']);
        $this->assertSame(1, $report['samples']);
        $this->assertSame(0, $report['stale']);
    }

    /**
     * An AI level is listed only when two rater levels each have at least two samples there.
     *
     * @return void
     */
    public function test_mixed_levels_are_reported(): void {
        // AI 5: raters 5, 5, 3, 3 (two levels, two each). AI 4: raters 4, 4, 2 (a 2 + 1 split).
        // AI 3: raters 3 and 2 (a 1 + 1 split). AI 2: raters 2, 2, 2 (one level only).
        $this->samples('Introduction', 2, 5, 5);
        $this->samples('Introduction', 2, 5, 3);
        $this->samples('Introduction', 2, 4, 4);
        $this->samples('Introduction', 1, 4, 2);
        $this->samples('Introduction', 1, 3, 3);
        $this->samples('Introduction', 1, 3, 2);
        $this->samples('Introduction', 3, 2, 2);

        $row = self::row(calibration_report::build($this->instance, $this->ctx), 'introduction');

        // Only AI 5 qualifies, and it shows its full map of rater levels.
        $this->assertSame([['ai' => 5, 'levels' => [3 => 2, 5 => 2]]], $row['mixed']);
    }

    /**
     * An error that rounds to the same two decimals before and after is not offered.
     *
     * @return void
     */
    public function test_not_offered_when_the_rounded_errors_match(): void {
        global $DB;
        // 201 samples with AI 3 and rater 4, 199 with AI 3 and rater 3: 400 pairs, and the median is 4.
        // Unadjusted error is 201 / 400 = 0.5025 -> 0.50. Adjusting 3 to 4 and holding each sample out
        // leaves the 199 rater-3 samples wrong by 1 (the other 201 get 0): 199 / 400 = 0.4975 -> 0.50.
        $now = time();
        $model = calibration::current_model();
        $hash = calibration::rubric_hash(
            calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance),
            $this->instance
        );
        for ($i = 0; $i < 400; $i++) {
            $id = $DB->insert_record('presenterai_calsample', (object) [
                'presenteraiid' => $this->instance->id,
                'kind' => calibration_samples::KIND_GENERATED,
                'transcript' => 'A speech.',
                'durationseconds' => 60,
                'aiscores' => json_encode([self::entry('Introduction', 3)]),
                'aistatus' => calibration_samples::STATUS_SCORED,
                'airoute' => $model['route'],
                'aimodel' => $model['model'],
                'rubrichash' => $hash,
                'createdby' => $this->teacher->id,
                'timecreated' => $now,
            ]);
            $DB->insert_record('presenterai_calmark', (object) [
                'sampleid' => $id,
                'userid' => $this->teacher->id,
                'scores' => json_encode(['introduction' => $i < 201 ? 4 : 3]),
                'timemodified' => $now,
            ]);
        }

        $row = self::row(calibration_report::build($this->instance, $this->ctx), 'introduction');

        $this->assertSame(400, $row['n']);
        $this->assertSame(0.5, $row['before']);
        $this->assertSame(0.5, $row['after']);
        $this->assertSame(4, $row['table'][3]);
        $this->assertFalse($row['offered']);
    }

    /**
     * An attempt whose transcript was blanked can't be compared, and is skipped.
     *
     * @return void
     */
    public function test_attempt_with_a_blank_transcript_is_skipped(): void {
        global $DB;
        $learner = $this->getDataGenerator()->create_and_enrol(get_course($this->instance->course), 'student');
        $rec = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $learner->id,
            'transcript' => 'A speech that is long enough.',
        ]);
        $this->sample(
            [self::entry('Introduction', 3)],
            [['introduction' => 3]],
            ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id, 'transcript' => null]
        );
        $DB->set_field('presenterai_recording', 'transcript', '  ', ['id' => $rec->id]);

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertSame(0, $report['samples']);
        $this->assertSame(0, self::row($report, 'introduction')['n']);
    }

    /**
     * AI scores that aren't a list are ignored without an error.
     *
     * @return void
     */
    public function test_malformed_ai_scores_are_ignored(): void {
        $this->sample([], [['introduction' => 3]], ['aiscores' => 'not json {']);
        $this->sample([], [['introduction' => 3]], ['aiscores' => '{"name":"Introduction","score":3,"assessed":true}']);
        $this->sample([], [['introduction' => 3]], ['aiscores' => '']);
        $this->sample([self::entry('Introduction', 3)], [['introduction' => 3]]);

        $report = calibration_report::build($this->instance, $this->ctx);

        // Only the well formed sample counts.
        $this->assertSame(1, $report['samples']);
        $this->assertSame(1, self::row($report, 'introduction')['n']);
    }

    /**
     * A rater level above the criterion's maximum is ignored.
     *
     * @return void
     */
    public function test_a_rater_level_above_the_maximum_is_ignored(): void {
        global $DB;
        $id = $this->sample([self::entry('Introduction', 4)], [['introduction' => 4]]);
        $DB->insert_record('presenterai_calmark', (object) [
            'sampleid' => $id,
            'userid' => $this->second->id,
            'scores' => json_encode(['introduction' => 9]),
            'timemodified' => time(),
        ]);
        // A second sample whose only mark is out of range makes no pair at all.
        $other = $this->sample([self::entry('Introduction', 4)], []);
        $DB->insert_record('presenterai_calmark', (object) [
            'sampleid' => $other,
            'userid' => $this->second->id,
            'scores' => json_encode(['introduction' => 6]),
            'timemodified' => time(),
        ]);

        $row = self::row(calibration_report::build($this->instance, $this->ctx), 'introduction');

        // The 9 and the 6 are dropped: one pair, AI 4 against the one valid rater level 4; no second rater.
        $this->assertSame(1, $row['n']);
        $this->assertSame(0.0, $row['gap']);
        $this->assertNull($row['raterspread']);
    }

    /**
     * The page warns when fewer than two samples reach the top level.
     *
     * @return void
     */
    public function test_fewtop_warns_when_under_two_samples_reach_the_top_level(): void {
        $ai = [self::entry('Introduction', 3), self::entry('Delivery', 3)];
        $this->sample($ai, [['introduction' => 5, 'delivery' => 5]]);
        $this->sample($ai, [['introduction' => 3, 'delivery' => 5]]);
        $this->sample($ai, [['introduction' => 3, 'delivery' => 3]]);

        $report = calibration_report::build($this->instance, $this->ctx);

        // Introduction has one sample at 5 and Delivery has two.
        $this->assertTrue(self::row($report, 'introduction')['fewtop']);
        $this->assertSame(1, self::row($report, 'introduction')['raterlevels'][5]);
        $this->assertFalse(self::row($report, 'delivery')['fewtop']);
        $this->assertSame(2, self::row($report, 'delivery')['raterlevels'][5]);
    }

    /**
     * On Moodle core AI nothing is offered, though the table is still worked out.
     *
     * @return void
     */
    public function test_nothing_is_offered_on_the_core_route(): void {
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('core', 'core-model'));
        $this->samples('Introduction', 12, 5, 4);

        $report = calibration_report::build($this->instance, $this->ctx);

        $this->assertFalse($report['available']);
        $row = self::row($report, 'introduction');
        $this->assertSame(12, $row['n']);
        // The same twelve pairs that are offered on any other route.
        $this->assertSame(4, $row['table'][5]);
        $this->assertFalse($row['offered']);
    }

    /**
     * Only offered, ticked criteria are applied, each with its own table.
     *
     * @return void
     */
    public function test_tables_to_apply_takes_only_offered_and_ticked_criteria(): void {
        $report = ['criteria' => [
            ['key' => 'one', 'offered' => true, 'table' => [1 => 1, 2 => 1]],
            ['key' => 'two', 'offered' => false, 'table' => [1 => 1, 2 => 2]],
            ['key' => 'three', 'offered' => true, 'table' => [1 => 1, 2 => 1]],
        ]];

        $this->assertSame(['one' => [1 => 1, 2 => 1]], calibration_report::tables_to_apply($report, ['one', 'two', 'zzz']));
        $this->assertSame([], calibration_report::tables_to_apply($report, []));
    }
}
