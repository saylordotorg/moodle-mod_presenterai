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

use mod_presenterai\form\calibration_mark_form;
use mod_presenterai\local\ai\client_interface;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\calibration;
use mod_presenterai\local\calibration_actions;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\local\rubric_manager;
use mod_presenterai\output\calibrate_page;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');

/**
 * The "Calibrate scoring" page: what it shows, to whom, and what its actions refuse.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\output\calibrate_page
 * @covers     \mod_presenterai\local\calibration_actions
 * @covers     \mod_presenterai\form\calibration_mark_form
 */
final class calibrate_page_test extends \advanced_testcase {
    /** @var int[] The Introduction table offerable_samples() leads to. */
    private const INTRO_TABLE = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4];

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \cm_info The course module. */
    private \cm_info $cm;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /** @var \stdClass An editing teacher. */
    private \stdClass $teacher;

    /** @var \stdClass A learner. */
    private \stdClass $student;

    /**
     * One activity with a two-criterion rubric, a teacher, a learner and a scoring model double.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        $this->course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($this->instance->cmid);
        $this->ctx = \context_module::instance($this->instance->cmid);
        $this->gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Ada']);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5],
        ]);
        $this->setUser($this->teacher);
    }

    /**
     * Never leave a double behind for the next test class.
     *
     * @return void
     */
    protected function tearDown(): void {
        route_resolver::reset_test_doubles();
        $_POST = [];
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
     * Take a capability away from editing teachers in the activity.
     *
     * @param string $capability The capability.
     * @return void
     */
    private function prohibit(string $capability): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability($capability, CAP_PROHIBIT, $roleid, $this->ctx->id, true);
        accesslib_clear_all_caches_for_unit_testing();
    }

    /**
     * A scoring client that reports a route and model and answers nothing.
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
     * Put scoring on Moodle core AI.
     *
     * @return void
     */
    private function use_core_route(): void {
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('core', 'core_ai'));
    }

    /**
     * An AI score entry in the stored shape.
     *
     * @param string $name The criterion.
     * @param int $score The level.
     * @return array
     */
    private static function entry(string $name, int $score): array {
        return ['name' => $name, 'score' => $score, 'max_score' => 5, 'feedback' => 'AIFEEDBACKMARKER', 'assessed' => true];
    }

    /**
     * Add a scored generated sample with the current model.
     *
     * @param int $intro The AI's Introduction level.
     * @param int $delivery The AI's Delivery level.
     * @param array $fields Overrides for the row.
     * @return int The sample id.
     */
    private function sample(int $intro, int $delivery, array $fields = []): int {
        global $DB;
        $model = calibration::current_model();
        $eligible = calibration::eligible(rubric_manager::resolve($this->instance, $this->ctx)['criteria'], $this->instance);
        return (int) $DB->insert_record('presenterai_calsample', (object) ($fields + [
            'presenteraiid' => $this->instance->id,
            'kind' => calibration_samples::KIND_GENERATED,
            'transcript' => 'A speech about rivers.',
            'durationseconds' => 60,
            'aiscores' => json_encode([self::entry('Introduction', $intro), self::entry('Delivery', $delivery)]),
            'aistatus' => calibration_samples::STATUS_SCORED,
            'airoute' => $model['route'],
            'aimodel' => $model['model'],
            'rubrichash' => calibration::rubric_hash($eligible, $this->instance),
            'createdby' => $this->teacher->id,
            'timecreated' => time(),
        ]));
    }

    /**
     * Twelve samples where the teacher is one level below the AI on Introduction and agrees on Delivery.
     *
     * @return void
     */
    private function offerable_samples(): void {
        for ($i = 0; $i < 12; $i++) {
            $id = $this->sample(5, 3);
            calibration_samples::save_mark(
                (int) $this->instance->id,
                $id,
                (int) $this->teacher->id,
                ['introduction' => 4, 'delivery' => 3],
                ''
            );
        }
    }

    /**
     * A learner's scored attempt with a transcript.
     *
     * @param array $fields Overrides for the recording.
     * @return \stdClass The recording.
     */
    private function attempt(array $fields = []): \stdClass {
        $rec = $this->gen->create_recording($fields + [
            'presenteraiid' => $this->instance->id,
            'userid' => $this->student->id,
            'transcript' => 'My real speech about rivers.',
        ]);
        $this->gen->create_score(['recordingid' => $rec->id, 'origin' => 'ai']);
        return $rec;
    }

    /**
     * The page's context for the current user.
     *
     * @return array
     */
    private function export(): array {
        global $PAGE, $USER;
        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $USER->id);
        return $page->export_for_template($PAGE->get_renderer('core'));
    }

    /**
     * The exported row of one sample.
     *
     * @param array $context The page's context.
     * @param int $sampleid The sample.
     * @return array
     */
    private static function row(array $context, int $sampleid): array {
        foreach ($context['samples'] as $row) {
            if ((int) $row['id'] === $sampleid) {
                return $row;
            }
        }
        throw new \coding_exception('No row for sample ' . $sampleid);
    }

    /**
     * Simulate a POST with the sesskey.
     *
     * @param array $fields The posted fields.
     * @return void
     */
    private static function post(array $fields): void {
        $_POST = $fields + ['sesskey' => sesskey()];
    }

    /**
     * The AI's level for a criterion stays out of the page until the viewer has saved their own level for
     * that criterion on that sample: in the context and in the HTML.
     *
     * @return void
     */
    public function test_ai_scores_are_hidden_until_the_viewer_has_marked_the_sample(): void {
        global $PAGE;
        $id = $this->sample(5, 2);

        $context = $this->export();
        $row = self::row($context, $id);
        $this->assertFalse($row['showai']);
        $this->assertSame([], $row['ailevels']);
        $json = json_encode($context);
        $this->assertStringNotContainsString('AIFEEDBACKMARKER', $json);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringNotContainsString(get_string('calibration_aiscores', 'mod_presenterai'), $html);

        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, ['introduction' => 4], '');

        $context = $this->export();
        $row = self::row($context, $id);
        $this->assertTrue($row['showai']);
        $this->assertSame(
            [['name' => 'Introduction', 'hidden' => false, 'level' => 5], ['name' => 'Delivery', 'hidden' => true]],
            $row['ailevels']
        );
        $this->assertStringNotContainsString('AIFEEDBACKMARKER', json_encode($context));
        $this->assertStringNotContainsString('"level":2', json_encode($row));
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString('Introduction: 5', $html);
        $this->assertStringNotContainsString('Delivery: 2', $html);
        $this->assertStringContainsString(
            'Delivery: <span class="text-muted">' . get_string('calibration_aihidden_criterion', 'mod_presenterai'),
            $html
        );

        // Scoring the second criterion shows its level too.
        calibration_samples::save_mark(
            (int) $this->instance->id,
            $id,
            (int) $this->teacher->id,
            ['introduction' => 4, 'delivery' => 3],
            ''
        );
        $context = $this->export();
        $this->assertSame(
            [['name' => 'Introduction', 'hidden' => false, 'level' => 5], ['name' => 'Delivery', 'hidden' => false, 'level' => 2]],
            self::row($context, $id)['ailevels']
        );
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString('Delivery: 2', $html);

        // Another teacher's mark doesn't open them for this viewer.
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($other);
        $this->assertFalse(self::row($this->export(), $id)['showai']);
        $this->assertSame([], self::row($this->export(), $id)['ailevels']);
    }

    /**
     * The mark screen never carries the AI's levels, even when the viewer is editing a saved mark.
     *
     * @return void
     */
    public function test_mark_screen_never_shows_ai_scores(): void {
        global $PAGE;
        $id = $this->sample(5, 2);
        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, ['introduction' => 4], '');

        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $sample = calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $id);
        $context = $page->mark_context($sample, '<form></form>');
        $json = json_encode($context);
        $this->assertStringNotContainsString('AIFEEDBACKMARKER', $json);
        $this->assertArrayNotHasKey('ailevels', $context);
        $this->assertStringContainsString('A speech about rivers.', $context['transcript']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate_mark', $context);
        $this->assertStringNotContainsString(get_string('calibration_aiscores', 'mod_presenterai'), $html);
    }

    /**
     * The Apply form ticks only the criteria the comparison offers.
     *
     * @return void
     */
    public function test_apply_form_lists_only_offered_criteria(): void {
        $this->offerable_samples();

        $context = $this->export();
        $this->assertTrue($context['comparison']['canapply']);
        $byname = array_column($context['comparison']['criteria'], null, 'name');
        $this->assertTrue($byname['Introduction']['offered']);
        $this->assertSame(
            calibration_actions::key_token('introduction', self::INTRO_TABLE),
            $byname['Introduction']['token']
        );
        $change = get_string('calibration_change', 'mod_presenterai', (object) ['from' => 5, 'to' => 4]);
        $this->assertSame([$change], $byname['Introduction']['changes']);
        $this->assertFalse($byname['Delivery']['offered']);
    }

    /**
     * With nothing offered there's no Apply form.
     *
     * @return void
     */
    public function test_no_apply_form_when_nothing_is_offered(): void {
        $id = $this->sample(5, 3);
        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, ['introduction' => 4], '');

        $context = $this->export();
        $this->assertFalse($context['comparison']['canapply']);
        foreach ($context['comparison']['criteria'] as $criterion) {
            $this->assertFalse($criterion['offered']);
        }
    }

    /**
     * A calibration whose rubric changed is reported as stopped, with the reason, and can still be removed.
     *
     * @return void
     */
    public function test_stopped_reason_is_exported_when_the_rubric_changed(): void {
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $context = $this->export();
        $this->assertTrue($context['status']['applies']);
        $this->assertSame('', $context['status']['reason']);

        $this->use_rubric([
            ['name' => 'Opening', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5],
        ]);
        $status = $this->export()['status'];
        $this->assertTrue($status['hasrow']);
        $this->assertFalse($status['applies']);
        $this->assertTrue($status['stopped']);
        $this->assertSame(get_string('calibration_reason_rubric', 'mod_presenterai'), $status['reason']);
        $this->assertArrayNotHasKey('canremove', $status);
        $this->assertFalse($status['offerrescore']);
    }

    /**
     * A model change offers "Score the samples again" beside the reason.
     *
     * @return void
     */
    public function test_model_change_offers_rescore(): void {
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $this->sample(5, 3);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('claude', 'another-model'));

        $context = $this->export();
        $status = $context['status'];
        $this->assertTrue($status['stopped']);
        $this->assertSame(get_string('calibration_reason_model', 'mod_presenterai'), $status['reason']);
        $this->assertTrue($status['offerrescore']);
        $this->assertTrue($context['canrescore']);
    }

    /**
     * After a change to the rubric's wording, samples scored before it are stale: the page says so in both
     * places and offers "Score the samples again" to a user who may use the AI.
     *
     * @return void
     */
    public function test_rubric_change_offers_rescore_and_says_why(): void {
        global $PAGE;
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $id = $this->sample(5, 3);
        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, ['introduction' => 4], '');
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'Opens with a clear purpose.', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5],
        ]);

        $context = $this->export();
        $this->assertSame(get_string('calibration_reason_rubric', 'mod_presenterai'), $context['status']['reason']);
        $this->assertTrue($context['status']['offerrescore']);
        $this->assertTrue($context['hasstale']);
        $this->assertSame(get_string('calibration_stale_one', 'mod_presenterai', 1), $context['staletext']);
        $this->assertStringContainsString('the rubric, the scoring settings or the model changed', $context['staletext']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString('value="rescore"', $html);

        $this->prohibit('mod/presenterai:useai');
        $context = $this->export();
        $this->assertFalse($context['canrescore']);
        $this->assertFalse($context['status']['offerrescore']);
    }

    /**
     * A failed sample with text can be scored again and marked; a written sample that failed before it had
     * text can't be either, and offers no rescore.
     *
     * @return void
     */
    public function test_failed_samples_offer_rescore_and_stay_markable(): void {
        global $DB;
        $failed = $this->sample(1, 1, ['aistatus' => calibration_samples::STATUS_FAILED, 'aiscores' => null]);
        $unwritten = (int) $DB->insert_record('presenterai_calsample', (object) [
            'presenteraiid' => $this->instance->id,
            'kind' => calibration_samples::KIND_GENERATED,
            'durationseconds' => 0,
            'aistatus' => calibration_samples::STATUS_FAILED,
            'airoute' => '',
            'aimodel' => '',
            'createdby' => $this->teacher->id,
            'timecreated' => time(),
        ]);

        $context = $this->export();
        $this->assertTrue($context['canrescore']);
        $this->assertTrue($context['hasfailed']);
        $this->assertSame(get_string('calibration_rescorefailed_one', 'mod_presenterai', 1), $context['failedtext']);
        $this->assertTrue(self::row($context, $failed)['canmark']);
        $this->assertFalse(self::row($context, $unwritten)['canmark']);
        $this->assertSame(
            $failed,
            (int) calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $failed)->id
        );

        $DB->delete_records('presenterai_calsample', ['id' => $failed]);
        $context = $this->export();
        $this->assertFalse($context['canrescore']);
        $this->assertFalse($context['hasrescore']);
    }

    /**
     * On Moodle core AI the page says so, hides every AI form, and keeps Remove.
     *
     * @return void
     */
    public function test_core_route_shows_the_notice_and_hides_the_forms(): void {
        global $PAGE;
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $this->offerable_samples();
        $this->attempt();
        $this->use_core_route();

        $context = $this->export();
        $this->assertFalse($context['available']);
        $this->assertFalse($context['cangenerate']);
        $this->assertFalse($context['attempts']['canadd']);
        $this->assertFalse($context['comparison']['canapply']);
        $this->assertFalse($context['canrescore']);
        $this->assertFalse($context['status']['offerrescore']);
        $this->assertSame(get_string('calibration_reason_core', 'mod_presenterai'), $context['status']['reason']);

        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString(get_string('calibration_unavailable_core', 'mod_presenterai'), $html);
        $this->assertStringNotContainsString('value="generate"', $html);
        $this->assertStringNotContainsString('value="addattempts"', $html);
        $this->assertStringNotContainsString('value="apply"', $html);
        $this->assertStringNotContainsString('value="rescore"', $html);
        $this->assertStringContainsString('value="remove"', $html);
    }

    /**
     * The attempt picker is empty, and the form hidden, without viewallattempts.
     *
     * @return void
     */
    public function test_attempt_picker_is_empty_without_viewallattempts(): void {
        $rec = $this->attempt();
        $attempts = $this->export()['attempts'];
        $this->assertTrue($attempts['canadd']);
        $this->assertSame([(int) $rec->id], array_column($attempts['list'], 'id'));

        $this->prohibit('mod/presenterai:viewallattempts');
        $attempts = $this->export()['attempts'];
        $this->assertFalse($attempts['canadd']);
        $this->assertSame([], $attempts['list']);
    }

    /**
     * The picker leaves out attempts with no score, no transcript, another activity's, or already a sample.
     *
     * @return void
     */
    public function test_attempt_picker_lists_only_eligible_attempts(): void {
        $good = $this->attempt();
        $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $this->student->id,
            'transcript' => 'Not scored yet.',
        ]);
        $this->attempt(['transcript' => '']);
        $taken = $this->attempt();
        calibration_samples::add_attempt($this->instance, (int) $taken->id, (int) $this->teacher->id);
        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id]);
        $foreign = $this->gen->create_recording([
            'presenteraiid' => $other->id,
            'userid' => $this->student->id,
            'transcript' => 'Elsewhere.',
        ]);
        $this->gen->create_score(['recordingid' => $foreign->id, 'origin' => 'ai']);

        $ids = array_column($this->export()['attempts']['list'], 'id');
        $this->assertSame([(int) $good->id], $ids);
    }

    /**
     * An attempt sample names its learner only for a viewer with viewallattempts.
     *
     * @return void
     */
    public function test_attempt_sample_name_hidden_without_viewallattempts(): void {
        $rec = $this->attempt();
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $name = fullname($this->student);

        $row = self::row($this->export(), $id);
        $this->assertSame(get_string('calibration_samplenumber', 'mod_presenterai', 1), $row['label']);
        $this->assertSame(get_string('calibration_kind_attempt', 'mod_presenterai'), $row['kind']);
        $this->assertStringContainsString($name, $row['learner']);
        $this->assertTrue($row['canmark']);
        $this->assertFalse($row['cantscore']);
        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $sample = calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $id);
        $mark = $page->mark_context($sample, '');
        $this->assertTrue($mark['canplay']);
        $this->assertStringContainsString($name, $mark['learner']);

        $this->prohibit('mod/presenterai:viewallattempts');
        $context = $this->export();
        $row = self::row($context, $id);
        $this->assertSame(get_string('calibration_samplenumber', 'mod_presenterai', 1), $row['label']);
        $this->assertSame('', $row['learner']);
        $this->assertFalse($row['canmark']);
        $this->assertTrue($row['cantscore']);
        $this->assertStringNotContainsString($name, json_encode($context));
    }

    /**
     * Without the right to view the learner's attempt, its mark screen and its save are refused,
     * while a generated sample stays open.
     *
     * @return void
     */
    public function test_attempt_sample_mark_refused_without_the_right_to_view_it(): void {
        global $DB;
        $rec = $this->attempt();
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $generated = $this->sample(5, 3);
        $this->prohibit('mod/presenterai:viewallattempts');
        $userid = (int) $this->teacher->id;

        $this->assertSame($generated, (int) calibrate_page::markable_sample($this->instance, $this->ctx, $userid, $generated)->id);
        try {
            calibrate_page::markable_sample($this->instance, $this->ctx, $userid, $id);
            $this->fail('The mark screen opened for a hidden attempt.');
        } catch (\moodle_exception $e) {
            $this->assertSame('calibration_samplenotfound', $e->errorcode);
        }
        $form = $this->submitted_form($id, ['level_0' => '4']);
        try {
            calibration_actions::save_mark($this->instance, $this->cm, $this->ctx, $userid, $id, $form);
            $this->fail('A mark was saved for a hidden attempt.');
        } catch (\moodle_exception $e) {
            $this->assertSame('calibration_samplenotfound', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('presenterai_calmark', ['sampleid' => $id]));
    }

    /**
     * The mark-save flow: the submitted form's levels are saved against the page's own activity;
     * another activity's sample is refused before anything is shown or saved.
     *
     * @return void
     */
    public function test_mark_save_flow_and_foreign_sample_refused(): void {
        global $DB;
        $id = $this->sample(5, 3);
        $form = $this->submitted_form($id, ['level_0' => '4', 'level_1' => '', 'ratercomment' => 'Fine.']);
        [$message, $type] = calibration_actions::save_mark(
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            $id,
            $form
        );
        $this->assertSame(get_string('calibration_marksaved', 'mod_presenterai'), $message);
        $this->assertSame(\core\output\notification::NOTIFY_SUCCESS, $type);
        $row = $DB->get_record('presenterai_calmark', ['sampleid' => $id, 'userid' => $this->teacher->id], '*', MUST_EXIST);
        $this->assertSame(['introduction' => 4], json_decode($row->scores, true));
        $this->assertSame('Fine.', $row->ratercomment);

        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id]);
        $theirs = $this->sample(5, 3, ['presenteraiid' => $other->id]);
        try {
            calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $theirs);
            $this->fail('Another activity\'s sample opened.');
        } catch (\moodle_exception $e) {
            $this->assertSame('calibration_samplenotfound', $e->errorcode);
        }
    }

    /**
     * A save with every criterion "Not scored" fails validation, and an empty mark row unlocks nothing.
     *
     * @return void
     */
    public function test_empty_save_keeps_ai_scores_hidden(): void {
        $id = $this->sample(5, 2);
        $form = $this->submitted_form($id, ['level_0' => '', 'level_1' => '']);
        $this->assertNull($form->get_data());

        calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, [], '');
        $row = self::row($this->export(), $id);
        $this->assertFalse($row['showai']);
        $this->assertSame([], $row['ailevels']);
        $this->assertSame(0, $row['raters']);
        $this->assertSame(get_string('calibration_score', 'mod_presenterai'), $row['marklabel']);
    }

    /**
     * A level label is escaped in the select's option text.
     *
     * @return void
     */
    public function test_level_labels_are_escaped(): void {
        $levels = [];
        foreach ([5, 4, 3, 2, 1] as $score) {
            $levels[] = ['score' => $score, 'label' => $score === 5 ? '<b>Bold</b> top' : 'L' . $score, 'description' => ''];
        }
        $form = new calibration_mark_form(null, [
            'criteria' => [['name' => 'Introduction', 'description' => '', 'max_score' => 5, 'levels' => $levels]],
            'cmid' => $this->cm->id,
            'sample' => (object) ['id' => 9],
        ]);
        $html = $form->render();
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; top', $html);
    }

    /**
     * While the viewer has samples left to score, the comparison and Apply are left out; the
     * parameter shows them, as does having nothing left.
     *
     * @return void
     */
    public function test_comparison_hidden_until_the_viewer_has_scored_every_sample(): void {
        global $PAGE;
        $this->offerable_samples();
        $left = $this->sample(5, 3);

        $context = $this->export();
        $this->assertTrue($context['comparison']['hidden']);
        $this->assertSame([], $context['comparison']['criteria']);
        $this->assertFalse($context['comparison']['canapply']);
        $this->assertSame(
            get_string('calibration_comparisonhidden_one', 'mod_presenterai', 1),
            $context['comparison']['hiddentext']
        );
        $change = get_string('calibration_change', 'mod_presenterai', (object) ['from' => 5, 'to' => 4]);
        $this->assertStringNotContainsString($change, json_encode($context));
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringNotContainsString($change, $html);
        $this->assertStringNotContainsString(get_string('calibration_caption_comparison', 'mod_presenterai'), $html);
        $this->assertStringNotContainsString('value="apply"', $html);
        $this->assertStringContainsString('showcomparison=1', $html);

        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0, '', true);
        $shown = $page->export_for_template($PAGE->get_renderer('core'));
        $this->assertFalse($shown['comparison']['hidden']);
        $this->assertTrue($shown['comparison']['canapply']);

        calibration_samples::save_mark((int) $this->instance->id, $left, (int) $this->teacher->id, ['delivery' => 3], '');
        $context = $this->export();
        $this->assertFalse($context['comparison']['hidden']);
        $this->assertNotEmpty($context['comparison']['criteria']);
    }

    /**
     * A submitted marking form for a sample.
     *
     * @param int $sampleid The sample.
     * @param array $levels The posted level_N and comment fields.
     * @return calibration_mark_form
     */
    private function submitted_form(int $sampleid, array $levels): calibration_mark_form {
        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        calibration_mark_form::mock_submit($levels + ['id' => $this->cm->id, 'action' => 'mark', 'sampleid' => $sampleid]);
        return new calibration_mark_form(null, [
            'criteria' => $page->criteria(),
            'cmid' => $this->cm->id,
            'sample' => (object) ['id' => $sampleid],
        ]);
    }

    /**
     * Stuck and failed samples show their state, a failed one with text can still be marked, and every
     * sample can be deleted.
     *
     * @return void
     */
    public function test_stuck_and_failed_samples_show_status_and_delete(): void {
        global $DB, $PAGE;
        $stuck = (int) $DB->insert_record('presenterai_calsample', (object) [
            'presenteraiid' => $this->instance->id,
            'kind' => calibration_samples::KIND_GENERATED,
            'durationseconds' => 0,
            'aistatus' => calibration_samples::STATUS_GENERATING,
            'airoute' => '',
            'aimodel' => '',
            'createdby' => $this->teacher->id,
            'timecreated' => time() - 3600,
        ]);
        $failed = $this->sample(1, 1, ['aistatus' => calibration_samples::STATUS_FAILED, 'aiscores' => null]);

        $context = $this->export();
        $row = self::row($context, $stuck);
        $this->assertArrayNotHasKey('candelete', $row);
        $this->assertFalse($row['canmark']);
        $this->assertStringContainsString(format_time(3600), $row['status']);
        $row = self::row($context, $failed);
        $this->assertTrue($row['canmark']);
        $this->assertSame(get_string('calibration_status_failed', 'mod_presenterai'), $row['status']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertSame(2, substr_count($html, 'value="deletesample"'));
        $this->assertSame(1, $context['pending']);
        $this->assertSame(get_string('calibration_pending_one', 'mod_presenterai', 1), $context['pendingtext']);
    }

    /**
     * The mark form returns levels by normalised criterion name and leaves out "Not scored".
     *
     * @return void
     */
    public function test_mark_form_returns_levels_by_normalised_name_and_skips_not_scored(): void {
        $criteria = array_values(calibration::eligible(
            \mod_presenterai\local\rubric_manager::resolve($this->instance, $this->ctx)['criteria'],
            $this->instance
        ));
        calibration_mark_form::mock_submit([
            'id' => $this->cm->id,
            'action' => 'mark',
            'sampleid' => 9,
            'level_0' => '4',
            'level_1' => '',
            'ratercomment' => 'Strong start.',
        ]);
        $form = new calibration_mark_form(null, [
            'criteria' => $criteria,
            'cmid' => $this->cm->id,
            'sample' => (object) ['id' => 9],
        ]);
        $this->assertNotNull($form->get_data());
        $this->assertSame(['introduction' => 4], $form->get_levels());
        $this->assertSame('Strong start.', $form->get_comment());
    }

    /**
     * A ticked token that matches no offered criterion and table applies nothing at all.
     *
     * @return void
     */
    public function test_apply_with_an_unknown_token_applies_nothing(): void {
        $this->offerable_samples();
        $intro = calibration_actions::key_token('introduction', self::INTRO_TABLE);

        foreach ([calibration_actions::key_token('delivery', [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5]), 'notakey'] as $bad) {
            [$message, $type] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [
                $intro,
                $bad,
            ]);
            $this->assertSame(get_string('calibration_changed', 'mod_presenterai'), $message);
            $this->assertSame(\core\output\notification::NOTIFY_ERROR, $type);
            $this->assertNull(calibration::active((int) $this->instance->id));
        }

        [$message] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [$intro]);
        $this->assertSame(get_string('calibration_applied', 'mod_presenterai'), $message);
        $row = calibration::active((int) $this->instance->id);
        $this->assertSame(['introduction'], array_keys($row->tables));
        $this->assertSame(4, $row->tables['introduction'][5]);
        $stats = json_decode($row->stats, true);
        $this->assertSame(['introduction', calibration::STATS_AUDIO, calibration::STATS_VISUAL], array_keys($stats));
        $this->assertSame('', $stats[calibration::STATS_VISUAL], 'No visual criterion is eligible.');
        $this->assertSame(['route' => '', 'model' => ''], $stats[calibration::STATS_AUDIO]);
        $this->assertSame(12, $stats['introduction']['n']);
        $this->assertEqualsWithDelta(1.0, $stats['introduction']['before'], 0.001);
        $this->assertEqualsWithDelta(0.0, $stats['introduction']['after'], 0.001);
    }

    /**
     * A mark saved between showing the page and Apply changes a table: nothing is applied.
     *
     * @return void
     */
    public function test_apply_refuses_when_a_table_changed_after_render(): void {
        $this->offerable_samples();
        $context = $this->export();
        $tokens = array_values(array_filter(array_column($context['comparison']['criteria'], 'token')));
        $this->assertCount(1, $tokens);

        // Another rater's work moves AI level 4 down to 3.
        for ($i = 0; $i < 3; $i++) {
            $id = $this->sample(4, 3);
            calibration_samples::save_mark((int) $this->instance->id, $id, (int) $this->teacher->id, ['introduction' => 3], '');
        }
        [$message] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, $tokens);
        $this->assertSame(get_string('calibration_changed', 'mod_presenterai'), $message);
        $this->assertNull(calibration::active((int) $this->instance->id));
    }

    /**
     * Apply with nothing ticked, or on core AI, saves nothing.
     *
     * @return void
     */
    public function test_apply_refuses_when_nothing_is_offered(): void {
        $this->offerable_samples();
        [$message] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, []);
        $this->assertSame(get_string('calibration_nothingtoapply', 'mod_presenterai'), $message);
        $this->assertNull(calibration::active((int) $this->instance->id));

        $this->use_core_route();
        [$message] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [
            calibration_actions::key_token('introduction', self::INTRO_TABLE),
        ]);
        $this->assertSame(get_string('calibration_unavailable_core', 'mod_presenterai'), $message);
        $this->assertNull(calibration::active((int) $this->instance->id));
    }

    /**
     * Every action needs mod/presenterai:calibrate.
     *
     * @return void
     */
    public function test_every_action_needs_calibrate(): void {
        $this->prohibit('mod/presenterai:calibrate');
        $calls = [
            fn() => calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 3),
            fn() => calibration_actions::add_attempts($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [], 0),
            fn() => calibration_actions::delete_sample($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 1),
            fn() => calibration_actions::rescore($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id),
            fn() => calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, []),
            fn() => calibration_actions::remove($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id),
        ];
        foreach ($calls as $i => $call) {
            try {
                $call();
                $this->fail('Action ' . $i . ' ran without the capability.');
            } catch (\required_capability_exception $e) {
                $this->assertStringContainsString(get_string('presenterai:calibrate', 'mod_presenterai'), $e->getMessage());
            }
        }
    }

    /**
     * Generate needs useai, and on core AI it says so and writes nothing.
     *
     * @return void
     */
    public function test_generate_refusals(): void {
        global $DB;
        $this->use_core_route();
        [$message, $type] = calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 3);
        $this->assertSame(get_string('calibration_unavailable_core', 'mod_presenterai'), $message);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $type);
        $this->assertSame(0, $DB->count_records('presenterai_calsample'));

        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        $this->prohibit('mod/presenterai:useai');
        $this->expectException(\required_capability_exception::class);
        calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 3);
    }

    /**
     * Generate past the hourly limit says so and writes nothing more.
     *
     * @return void
     */
    public function test_generate_rate_limit_is_a_plain_notice(): void {
        global $DB;
        $this->assertSame(0, $DB->count_records('presenterai_calsample'));
        calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 1);
        calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 1);
        $this->assertSame(2, $DB->count_records('presenterai_calsample'));

        [$message, $type] = calibration_actions::generate($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 1);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $type);
        $marker = (object) ['max' => '@@', 'window' => '@@', 'wait' => '@@'];
        $prefix = explode('@@', get_string('calibration_ratelimited', 'mod_presenterai', $marker))[0];
        $this->assertStringStartsWith($prefix, $message);
        $this->assertSame(2, $DB->count_records('presenterai_calsample'));
    }

    /**
     * Adding attempts needs viewallattempts, and ignores ids outside the allowed list.
     *
     * @return void
     */
    public function test_add_attempts_refusals(): void {
        global $DB;
        $good = $this->attempt();
        $unscored = $this->gen->create_recording([
            'presenteraiid' => $this->instance->id,
            'userid' => $this->student->id,
            'transcript' => 'Not scored yet.',
        ]);
        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id]);
        $foreign = $this->gen->create_recording([
            'presenteraiid' => $other->id,
            'userid' => $this->student->id,
            'transcript' => 'Elsewhere.',
        ]);
        $this->gen->create_score(['recordingid' => $foreign->id, 'origin' => 'ai']);

        [$message] = calibration_actions::add_attempts(
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            [(int) $foreign->id, (int) $unscored->id, (int) $good->id, 999999],
            0
        );
        $this->assertSame(get_string('calibration_attemptsadded_one', 'mod_presenterai', 1), $message);
        $this->assertSame(
            [(int) $good->id],
            array_map('intval', $DB->get_fieldset_select('presenterai_calsample', 'recordingid', 'kind = ?', ['attempt']))
        );

        // A learner outside the viewer's groups, in separate groups mode.
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->cm->id]);
        $this->prohibit('moodle/site:accessallgroups');
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        rebuild_course_cache($this->course->id, true);
        $cm = get_fast_modinfo($this->course->id)->get_cm($this->instance->cmid);
        $hidden = $this->attempt(['attemptnumber' => 2]);
        [$message] = calibration_actions::add_attempts(
            $this->instance,
            $cm,
            $this->ctx,
            (int) $this->teacher->id,
            [(int) $hidden->id],
            (int) $group->id
        );
        $this->assertSame(get_string('calibration_attemptsnone', 'mod_presenterai'), $message);

        $this->prohibit('mod/presenterai:viewallattempts');
        $this->expectException(\required_capability_exception::class);
        calibration_actions::add_attempts($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [], 0);
    }

    /**
     * Deleting refuses another activity's sample.
     *
     * @return void
     */
    public function test_delete_sample_refuses_another_activitys_sample(): void {
        global $DB;
        $other = $this->getDataGenerator()->create_module('presenterai', ['course' => $this->course->id]);
        $theirs = $this->sample(3, 3, ['presenteraiid' => $other->id]);
        $mine = $this->sample(3, 3);

        $userid = (int) $this->teacher->id;
        [$message, $type] = calibration_actions::delete_sample($this->instance, $this->cm, $this->ctx, $userid, $theirs);
        $this->assertSame(\core\output\notification::NOTIFY_ERROR, $type);
        $this->assertSame(get_string('calibration_samplenotfound', 'mod_presenterai'), $message);
        $this->assertTrue($DB->record_exists('presenterai_calsample', ['id' => $theirs]));

        calibration_actions::delete_sample($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, $mine);
        $this->assertFalse($DB->record_exists('presenterai_calsample', ['id' => $mine]));
    }

    /**
     * Deleting a sample a rater has scored asks first: the unconfirmed POST changes nothing and returns the
     * question with the rater count; the confirmed POST deletes. An unscored sample goes at once.
     *
     * @return void
     */
    public function test_delete_sample_with_scores_asks_first(): void {
        global $DB;
        $scored = $this->sample(3, 3);
        calibration_samples::save_mark((int) $this->instance->id, $scored, (int) $this->teacher->id, ['introduction' => 3], '');
        $second = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        calibration_samples::save_mark((int) $this->instance->id, $scored, (int) $second->id, ['delivery' => 2], '');
        $unscored = $this->sample(3, 3);
        // A mark with no level that counts doesn't make a sample scored.
        calibration_samples::save_mark((int) $this->instance->id, $unscored, (int) $this->teacher->id, [], '');

        self::post(['id' => $this->cm->id, 'action' => 'deletesample', 'sampleid' => $scored]);
        [$message, $type] = calibration_actions::run(
            'deletesample',
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            0
        );
        $this->assertSame(calibration_actions::CONFIRM, $type);
        $this->assertSame(get_string('calibration_deleteconfirm', 'mod_presenterai', 2), $message);
        $this->assertTrue($DB->record_exists('presenterai_calsample', ['id' => $scored]));
        $this->assertSame(2, $DB->count_records('presenterai_calmark', ['sampleid' => $scored]));

        self::post(['id' => $this->cm->id, 'action' => 'deletesample', 'sampleid' => $scored, 'confirm' => 1]);
        [$message, $type] = calibration_actions::run(
            'deletesample',
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            0
        );
        $this->assertSame(\core\output\notification::NOTIFY_SUCCESS, $type);
        $this->assertFalse($DB->record_exists('presenterai_calsample', ['id' => $scored]));
        $this->assertSame(0, $DB->count_records('presenterai_calmark', ['sampleid' => $scored]));

        self::post(['id' => $this->cm->id, 'action' => 'deletesample', 'sampleid' => $unscored]);
        [, $type] = calibration_actions::run('deletesample', $this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0);
        $this->assertSame(\core\output\notification::NOTIFY_SUCCESS, $type);
        $this->assertFalse($DB->record_exists('presenterai_calsample', ['id' => $unscored]));
    }

    /**
     * The attempt list shows the 100 newest eligible attempts with a note when there are more, and
     * adding checks the posted ids by the same rule without the cap.
     *
     * @return void
     */
    public function test_attempt_picker_caps_at_one_hundred_and_validates_past_the_cap(): void {
        global $DB;
        $studentroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        $enrol = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $base = time() - 100000;
        $ids = [];
        for ($i = 0; $i < 150; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $enrol->enrol_user($instance, (int) $user->id, $studentroleid);
            $recid = (int) $DB->insert_record('presenterai_recording', (object) [
                'presenteraiid' => $this->instance->id,
                'userid' => $user->id,
                'attemptnumber' => 1,
                'status' => 'scored',
                'transcript' => 'Speech ' . $i,
                'durationseconds' => 60,
                'timecreated' => $base + $i,
                'timemodified' => $base + $i,
            ]);
            $DB->insert_record('presenterai_score', (object) [
                'recordingid' => $recid, 'userid' => $user->id, 'origin' => 'ai', 'scores' => '[]',
                'rawsum' => 0, 'rawmax' => 0, 'released' => 1, 'timecreated' => $base + $i,
            ]);
            $ids[] = $recid;
        }

        $attempts = $this->export()['attempts'];
        $this->assertCount(calibrate_page::PICKER_LIMIT, $attempts['list']);
        $this->assertTrue($attempts['capped']);
        $this->assertSame(get_string('calibration_attemptscapped', 'mod_presenterai', 100), $attempts['cappedtext']);
        $this->assertSame(array_reverse(array_slice($ids, 50)), array_column($attempts['list'], 'id'));

        // The helper takes the limit itself, rather than reading every attempt.
        $this->assertCount(7, calibration_samples::pickable_attempts(
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            0,
            7
        ));

        // The oldest attempt isn't listed, but can still be added.
        [$message] = calibration_actions::add_attempts(
            $this->instance,
            $this->cm,
            $this->ctx,
            (int) $this->teacher->id,
            [$ids[0]],
            0
        );
        $this->assertSame(get_string('calibration_attemptsadded_one', 'mod_presenterai', 1), $message);
        $this->assertTrue($DB->record_exists('presenterai_calsample', ['recordingid' => $ids[0]]));
    }

    /**
     * Apply ticks every offered criterion and says it replaces the calibration in use; applying fewer
     * criteria than are active now is allowed.
     *
     * @return void
     */
    public function test_apply_replaces_and_may_apply_fewer_criteria(): void {
        global $PAGE;
        calibration::save(
            $this->instance,
            $this->ctx,
            ['introduction' => [5 => 4], 'delivery' => [5 => 4]],
            [],
            (int) $this->teacher->id
        );
        $this->offerable_samples();

        $context = $this->export();
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString(get_string('calibration_apply_replaces', 'mod_presenterai'), $html);
        $token = calibration_actions::key_token('introduction', self::INTRO_TABLE);
        $this->assertMatchesRegularExpression('~name="apply\[\]" value="' . $token . '" checked~', $html);

        [, $type] = calibration_actions::apply($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, [$token]);
        $this->assertSame(\core\output\notification::NOTIFY_SUCCESS, $type);
        $this->assertSame(['introduction' => self::INTRO_TABLE], calibration::active((int) $this->instance->id)->tables);
    }

    /**
     * Criteria adjusted now that the comparison no longer offers are listed beside Apply, because
     * applying drops them; with none to drop there is no list.
     *
     * @return void
     */
    public function test_apply_lists_criteria_it_would_stop_adjusting(): void {
        global $PAGE;
        $this->offerable_samples();
        $line = get_string('calibration_apply_dropped', 'mod_presenterai');

        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $context = $this->export();
        $this->assertTrue($context['comparison']['canapply']);
        $this->assertArrayNotHasKey('dropped', $context['comparison']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringNotContainsString($line, $html);

        calibration::save(
            $this->instance,
            $this->ctx,
            ['introduction' => [5 => 4], 'delivery' => [5 => 4]],
            [],
            (int) $this->teacher->id
        );
        $context = $this->export();
        $this->assertSame(['names' => ['Delivery']], $context['comparison']['dropped']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString($line, $html);
        $this->assertMatchesRegularExpression('~<li>\s*Delivery\s*</li>~', $html);
    }

    /**
     * Rescoring needs useai, and on core AI it says so and queues nothing.
     *
     * @return void
     */
    public function test_rescore_refusals(): void {
        global $DB;
        $id = $this->sample(3, 3, ['aimodel' => 'an-older-model']);
        $this->use_core_route();
        [$message] = calibration_actions::rescore($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $this->assertSame(get_string('calibration_unavailable_core', 'mod_presenterai'), $message);
        $this->assertSame(calibration_samples::STATUS_SCORED, $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));

        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        [$message] = calibration_actions::rescore($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $this->assertSame(get_string('calibration_rescorequeued_one', 'mod_presenterai', 1), $message);
        $this->assertSame(calibration_samples::STATUS_PENDING, $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $id]));

        $this->prohibit('mod/presenterai:useai');
        $this->expectException(\required_capability_exception::class);
        calibration_actions::rescore($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
    }

    /**
     * Remove works on core AI too.
     *
     * @return void
     */
    public function test_remove_works_on_core_route(): void {
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $this->use_core_route();
        [$message] = calibration_actions::remove($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $this->assertSame(get_string('calibration_removed', 'mod_presenterai'), $message);
        $this->assertNull(calibration::active((int) $this->instance->id));
    }

    /**
     * A GET with an action name changes nothing; a POST without the sesskey is refused.
     *
     * @return void
     */
    public function test_run_needs_a_post_with_the_sesskey(): void {
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], (int) $this->teacher->id);
        $_POST = [];
        try {
            calibration_actions::run('remove', $this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0);
            $this->fail('A GET ran an action.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidrequest', $e->errorcode);
        }
        $this->assertNotNull(calibration::active((int) $this->instance->id));

        $_POST = ['action' => 'remove', 'sesskey' => 'wrong'];
        try {
            calibration_actions::run('remove', $this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0);
            $this->fail('A POST without the sesskey ran an action.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }
        $this->assertNotNull(calibration::active((int) $this->instance->id));

        self::post(['action' => 'remove']);
        calibration_actions::run('remove', $this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0);
        $this->assertNull(calibration::active((int) $this->instance->id));
    }

    /**
     * Both templates render with scoped headers, labelled controls and escaped text.
     *
     * @return void
     */
    public function test_templates_render_accessibly_and_escape_text(): void {
        global $PAGE;
        $this->offerable_samples();
        $rec = $this->attempt(['transcript' => "<script>alert(1)</script>\nSecond line"]);
        $id = calibration_samples::add_attempt($this->instance, (int) $rec->id, (int) $this->teacher->id);
        $output = $PAGE->get_renderer('core');

        $html = $output->render_from_template('mod_presenterai/calibrate', $this->export());
        $this->assertSame(0, preg_match('/<th(?=[\s>])(?![^>]*scope=)/', $html), 'A header cell without a scope.');
        $this->assertStringContainsString('<caption', $html);
        preg_match_all('/<input[^>]*type="(?:checkbox|number)"[^>]*id="([^"]+)"/', $html, $inputs);
        $this->assertNotEmpty($inputs[1]);
        foreach ($inputs[1] as $inputid) {
            $this->assertStringContainsString('for="' . $inputid . '"', $html, 'No label for ' . $inputid);
        }
        $this->assertStringContainsString(get_string('calibration_limit', 'mod_presenterai'), $html);

        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $sample = calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $id);
        $mark = $page->mark_context($sample, '<form></form>');
        $html = $output->render_from_template('mod_presenterai/calibrate_mark', $mark);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;<br />', $html);
        $this->assertStringContainsString('data-region="player"', $html);
    }

    /**
     * A rubric with a visual criterion that the activity counts, frames taken, and a vision model double.
     *
     * @param string $model The vision model the double reports.
     * @return void
     */
    private function use_video(string $model = 'vision-one'): void {
        global $DB;
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Delivery', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Gestures', 'description' => 'd', 'max_score' => 5, 'visual' => true],
        ]);
        foreach (['videovision' => 1, 'visualscored' => 1, 'mode' => 'video'] as $field => $value) {
            $DB->set_field('presenterai', $field, $value, ['id' => $this->instance->id]);
            $this->instance->$field = $value;
        }
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, self::client('openai', $model));
    }

    /**
     * The mark screen offers a visual criterion, labelled "from video" with a note, only on a sample with
     * still frames; the form for a sample without frames has no visual select, and neither screen shows
     * the AI's levels.
     *
     * @return void
     */
    public function test_mark_screen_offers_a_visual_criterion_only_on_a_sample_with_frames(): void {
        global $PAGE;
        $this->use_video();
        $output = $PAGE->get_renderer('core');
        $rec = $this->attempt(['frameskey' => 'sheet.jpg']);
        $video = $this->sample(5, 2, ['kind' => calibration_samples::KIND_ATTEMPT, 'recordingid' => $rec->id,
            'transcript' => null]);
        $generated = $this->sample(5, 2);
        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id);
        $note = get_string('calibration_mark_videonote', 'mod_presenterai');
        $label = get_string('calibration_fromvideo', 'mod_presenterai', 'Gestures');

        $sample = calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $video);
        $criteria = $page->criteria($sample);
        $this->assertSame(['Introduction', 'Delivery', 'Gestures'], array_column($criteria, 'name'));
        $form = new calibration_mark_form(null, ['cmid' => $this->cm->id, 'sample' => $sample, 'criteria' => $criteria]);
        $mark = $page->mark_context($sample, $form->render());
        $this->assertTrue($mark['fromvideo']);
        $html = $output->render_from_template('mod_presenterai/calibrate_mark', $mark);
        $this->assertStringContainsString($note, $html);
        $this->assertStringContainsString($label, $html);
        $this->assertStringNotContainsString('AIFEEDBACKMARKER', $html);

        $sample = calibrate_page::markable_sample($this->instance, $this->ctx, (int) $this->teacher->id, $generated);
        $criteria = $page->criteria($sample);
        $this->assertSame(['Introduction', 'Delivery'], array_column($criteria, 'name'));
        $form = new calibration_mark_form(null, ['cmid' => $this->cm->id, 'sample' => $sample, 'criteria' => $criteria]);
        $mark = $page->mark_context($sample, $form->render());
        $this->assertFalse($mark['fromvideo']);
        $html = $output->render_from_template('mod_presenterai/calibrate_mark', $mark);
        $this->assertStringNotContainsString($note, $html);
        $this->assertStringNotContainsString('Gestures', $html);
    }

    /**
     * The comparison labels a visual criterion "judged from video", and the status box warns when its
     * table stopped applying because the vision model changed.
     *
     * @return void
     */
    public function test_comparison_labels_a_visual_criterion_and_status_warns_when_it_stops(): void {
        global $PAGE;
        $this->use_video();
        calibration::save($this->instance, $this->ctx, ['gestures' => [5 => 4], 'introduction' => [5 => 4]], [], 2);
        $warning = get_string('calibration_warn_visual', 'mod_presenterai');

        $page = new calibrate_page($this->instance, $this->cm, $this->ctx, (int) $this->teacher->id, 0, '', true);
        $context = $page->export_for_template($PAGE->get_renderer('core'));
        $rows = array_column($context['comparison']['criteria'], 'warnings', 'name');
        $this->assertContains($warning, $rows['Gestures']);
        $this->assertNotContains($warning, $rows['Introduction']);
        $this->assertFalse($context['status']['visualstopped']);
        $this->assertSame('', $context['status']['visualtext']);

        $this->use_video('vision-two');
        $context = $this->export();
        $this->assertTrue($context['status']['applies']);
        $this->assertTrue($context['status']['visualstopped']);
        $text = get_string('calibration_reason_visual', 'mod_presenterai');
        $this->assertSame($text, $context['status']['visualtext']);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_presenterai/calibrate', $context);
        $this->assertStringContainsString(s($text), $html);
    }
}
