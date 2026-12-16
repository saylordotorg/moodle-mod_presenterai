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
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\audio_criteria;
use mod_presenterai\local\calibration;
use mod_presenterai\local\rubric_manager;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');

/**
 * The active calibration: saving it, when it applies, and what it changes.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\calibration
 */
final class calibration_test extends \advanced_testcase {
    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \mod_presenterai_generator The plugin generator. */
    private \mod_presenterai_generator $gen;

    /**
     * One activity with a scoring model double installed.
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
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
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
     * Five written levels, as a source scored criterion needs.
     *
     * @return array[]
     */
    private static function levels(): array {
        return rubric_manager::preset_criteria(rubric_manager::PRESET_PRACTICE, false)[0]['levels'];
    }

    /**
     * A rubric with one criterion of each kind.
     *
     * @return void
     */
    private function use_mixed_rubric(): void {
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true],
            ['name' => 'Citing', 'description' => 'd', 'max_score' => 5, 'sources' => true, 'levels' => self::levels()],
            ['name' => 'Gestures', 'description' => 'd', 'max_score' => 5, 'visual' => true],
        ]);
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
     * The resolved criteria of the activity.
     *
     * @return array[]
     */
    private function resolved(): array {
        return rubric_manager::resolve($this->instance, $this->ctx)['criteria'];
    }

    /**
     * A scorer entry.
     *
     * @param string $name The criterion.
     * @param int $score Its score.
     * @param array $extra More keys.
     * @return array
     */
    private static function entry(string $name, int $score, array $extra = []): array {
        return $extra + ['name' => $name, 'score' => $score, 'max_score' => 5, 'feedback' => '', 'assessed' => true,
            'visual' => false, 'counts' => true];
    }

    /**
     * The hash ignores order and changes with a name or a maximum.
     *
     * @return void
     */
    public function test_hash_ignores_order_and_changes_with_a_name_or_maximum(): void {
        $a = ['one' => ['max_score' => 5], 'two' => ['max_score' => 4]];
        $b = ['two' => ['max_score' => 4], 'one' => ['max_score' => 5]];
        $this->assertSame(calibration::rubric_hash($a), calibration::rubric_hash($b));
        $this->assertSame(40, strlen(calibration::rubric_hash($a)));
        $renamed = ['one' => ['max_score' => 5], 'three' => ['max_score' => 4]];
        $this->assertNotSame(calibration::rubric_hash($a), calibration::rubric_hash($renamed));
        $resized = ['one' => ['max_score' => 5], 'two' => ['max_score' => 5]];
        $this->assertNotSame(calibration::rubric_hash($a), calibration::rubric_hash($resized));
    }

    /**
     * Two saves leave one active row and two rows in all.
     *
     * @return void
     */
    public function test_save_retires_the_previous_active_row(): void {
        global $DB;
        $this->use_mixed_rubric();
        $first = calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], ['n' => 1], 2);
        $second = calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 3]], ['n' => 2], 2);

        $this->assertSame(2, $DB->count_records('presenterai_calibration', ['presenteraiid' => $this->instance->id]));
        $this->assertSame(
            1,
            $DB->count_records('presenterai_calibration', ['presenteraiid' => $this->instance->id, 'active' => 1])
        );
        $active = calibration::active((int) $this->instance->id);
        $this->assertSame($second, (int) $active->id);
        $this->assertNotSame($first, $second);
        $this->assertSame(['introduction' => [5 => 3]], $active->tables);
        $this->assertSame('openai', $active->route);
        $this->assertSame('fake-model', $active->model);
        $this->assertSame(2, (int) $active->appliedby);
    }

    /**
     * Only calibratable criteria are saved, and nothing to save is an error.
     *
     * @return void
     */
    public function test_save_drops_ineligible_criteria_and_needs_one(): void {
        global $DB;
        $this->use_mixed_rubric();
        $DB->set_field('presenterai', 'sources', 'A source, 2020', ['id' => $this->instance->id]);
        $this->instance->sources = 'A source, 2020';
        $id = calibration::save($this->instance, $this->ctx, [
            'introduction' => [5 => 4, 9 => 2],
            'gestures' => [5 => 4],
            'citing' => [5 => 4],
            'nonesuch' => [5 => 4],
        ], [], 2);
        $this->assertSame(['introduction' => [5 => 4]], calibration::active((int) $this->instance->id)->tables);
        $this->assertGreaterThan(0, $id);

        $this->expectException(\invalid_parameter_exception::class);
        calibration::save($this->instance, $this->ctx, ['gestures' => [5 => 4]], [], 2);
    }

    /**
     * A table level moves the score, keeping the AI's own, and an untouched level gets no keys.
     *
     * @return void
     */
    public function test_apply_adjusts_and_keeps_ai_score(): void {
        $this->use_mixed_rubric();
        $id = calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);

        $out = calibration::apply_to_criteria([
            self::entry('Introduction', 5),
            self::entry('Introduction ', 3),
        ], $this->instance, $this->ctx);

        $this->assertSame(4, $out[0]['score']);
        $this->assertSame(5, $out[0]['ai_score']);
        $this->assertTrue($out[0]['calibrated']);
        $this->assertSame($id, $out[0]['calibrationid']);
        $this->assertSame(self::entry('Introduction ', 3), $out[1]);
        $this->assertArrayNotHasKey('calibrated', $out[1]);
    }

    /**
     * A table entry equal to the score changes nothing, and nothing applies without a row.
     *
     * @return void
     */
    public function test_apply_without_a_change_or_a_row_is_a_no_op(): void {
        $this->use_mixed_rubric();
        $input = [self::entry('Introduction', 5)];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));

        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 5, 4 => 3]], [], 2);
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));
    }

    /**
     * An unassessed, visual or code scored entry is never adjusted.
     *
     * @return void
     */
    public function test_apply_skips_unassessed_visual_and_code_scored(): void {
        global $DB;
        $this->use_mixed_rubric();
        $DB->set_field('presenterai', 'sources', 'A source, 2020', ['id' => $this->instance->id]);
        $this->instance->sources = 'A source, 2020';
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        // Plant tables for criteria that are not eligible, as a corrupted row might hold.
        $row = calibration::active((int) $this->instance->id);
        $DB->set_field('presenterai_calibration', 'mapping', json_encode([
            'introduction' => ['5' => 4],
            'gestures' => ['5' => 4],
            'citing' => ['5' => 4],
        ]), ['id' => $row->id]);

        $input = [
            self::entry('Introduction', 5, ['assessed' => false]),
            self::entry('Gestures', 5, ['visual' => true]),
            self::entry('Citing', 5),
        ];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));
    }

    /**
     * An audio criterion is adjusted only when the audio scored it.
     *
     * @return void
     */
    public function test_apply_skips_audio_criterion_scored_from_the_transcript(): void {
        $this->use_mixed_rubric();
        calibration::save($this->instance, $this->ctx, ['pronunciation' => [5 => 4]], [], 2);

        $transcript = self::entry('Pronunciation', 5, ['basis' => audio_criteria::BASIS_TRANSCRIPT, 'provisional' => false]);
        $audio = self::entry('Pronunciation', 5, ['basis' => audio_criteria::BASIS_AUDIO, 'provisional' => false]);
        $out = calibration::apply_to_criteria([$transcript, $audio], $this->instance, $this->ctx);

        $this->assertSame($transcript, $out[0]);
        $this->assertSame(4, $out[1]['score']);
        $this->assertSame(5, $out[1]['ai_score']);
        $this->assertTrue($out[1]['calibrated']);
    }

    /**
     * Unreadable stored data never throws and never applies.
     *
     * @return void
     */
    public function test_a_row_with_a_bad_mapping_does_not_apply(): void {
        global $DB;
        $this->use_mixed_rubric();
        $id = calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $input = [self::entry('Introduction', 5)];
        foreach (['not json', '[1,2]', '{"introduction":"x"}', '{"introduction":{"5":"4","x":3,"9":2}}'] as $mapping) {
            $DB->set_field('presenterai_calibration', 'mapping', $mapping, ['id' => $id]);
            $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx), $mapping);
        }
        // A table level outside 1..max is ignored when the table is otherwise fine.
        $DB->set_field('presenterai_calibration', 'mapping', '{"introduction":{"5":9}}', ['id' => $id]);
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));
    }

    /**
     * A changed rubric switches the calibration off, and the reason is the rubric.
     *
     * @return void
     */
    public function test_stops_applying_when_the_rubric_changes(): void {
        $this->use_mixed_rubric();
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['applies']);

        $this->use_rubric([
            ['name' => 'Opening', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true],
        ]);
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertFalse($state['applies']);
        $this->assertSame('rubric', $state['reason']);
        $this->assertNotNull($state['row']);

        $input = [self::entry('Introduction', 5)];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));
    }

    /**
     * A changed model switches it off, but a changed rubric is named first.
     *
     * @return void
     */
    public function test_stops_applying_when_the_model_changes(): void {
        $this->use_mixed_rubric();
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);

        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('openai', 'another-model'));
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertFalse($state['applies']);
        $this->assertSame('model', $state['reason']);

        $input = [self::entry('Introduction', 5)];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));

        $this->use_rubric([['name' => 'Opening', 'description' => 'd', 'max_score' => 5]]);
        $this->assertSame('rubric', calibration::state($this->instance, $this->ctx)['reason']);
    }

    /**
     * Calibration is unavailable on the core route, and a calibration from another route stops applying.
     *
     * @return void
     */
    public function test_not_available_on_the_core_route(): void {
        $this->use_mixed_rubric();
        $this->assertTrue(calibration::available());
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);

        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('core', 'core_ai'));
        $this->assertFalse(calibration::available());
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertFalse($state['applies']);
        $this->assertSame('core', $state['reason']);
        $input = [self::entry('Introduction', 5)];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));

        try {
            calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 3]], [], 2);
            $this->fail('save() should refuse on the core route');
        } catch (\moodle_exception $e) {
            $this->assertSame('calibration_unavailable_core', $e->errorcode);
        }
    }

    /**
     * A model id longer than the column still compares equal to what was stored.
     *
     * @return void
     */
    public function test_a_very_long_model_name_still_applies(): void {
        $this->use_mixed_rubric();
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('openai', str_repeat('m', 120)));
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);

        $this->assertTrue(calibration::state($this->instance, $this->ctx)['applies']);
        $out = calibration::apply_to_criteria([self::entry('Introduction', 5)], $this->instance, $this->ctx);
        $this->assertSame(4, $out[0]['score']);
    }

    /**
     * With no calibration there is nothing to apply.
     *
     * @return void
     */
    public function test_state_without_a_row(): void {
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertSame(['row' => null, 'applies' => false, 'reason' => ''], $state);
        $this->assertNull(calibration::active((int) $this->instance->id));
    }

    /**
     * Removing stops it applying but keeps the row, and a score can still say when it was applied.
     *
     * @return void
     */
    public function test_remove_keeps_the_row_and_describe_still_finds_its_date(): void {
        global $DB;
        $this->use_mixed_rubric();
        $id = calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        calibration::remove((int) $this->instance->id);

        $this->assertNull(calibration::active((int) $this->instance->id));
        $this->assertFalse(calibration::state($this->instance, $this->ctx)['applies']);
        $this->assertTrue($DB->record_exists('presenterai_calibration', ['id' => $id]));

        $criterion = self::entry('Introduction', 4, ['ai_score' => 5, 'calibrated' => true, 'calibrationid' => $id]);
        $time = (int) $DB->get_field('presenterai_calibration', 'timeapplied', ['id' => $id]);
        $this->assertGreaterThan(0, $time);
        $this->assertSame(['ai' => 5, 'adjusted' => 4, 'time' => $time], calibration::describe($criterion));

        $DB->delete_records('presenterai_calibration', ['id' => $id]);
        $this->assertSame(['ai' => 5, 'adjusted' => 4, 'time' => 0], calibration::describe($criterion));
        $this->assertNull(calibration::describe(self::entry('Introduction', 4)));
    }

    /**
     * Eligible criteria are spoken and model scored, keyed by normalised name.
     *
     * @return void
     */
    public function test_eligible(): void {
        $this->use_mixed_rubric();
        $this->assertSame(['introduction', 'pronunciation', 'citing'], array_keys(
            calibration::eligible($this->resolved(), $this->instance)
        ));
        $this->instance->sources = 'A source, 2020';
        $this->assertSame(['introduction', 'pronunciation'], array_keys(
            calibration::eligible($this->resolved(), $this->instance)
        ));
    }
}
