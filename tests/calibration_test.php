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
     * The hash ignores order and whitespace, and changes with a name or a maximum.
     *
     * @return void
     */
    public function test_hash_ignores_order_and_changes_with_a_name_or_maximum(): void {
        $instance = (object) ['id' => 1];
        $a = ['one' => ['max_score' => 5], 'two' => ['max_score' => 4]];
        $b = ['two' => ['max_score' => 4], 'one' => ['max_score' => 5]];
        $this->assertSame(calibration::rubric_hash($a, $instance), calibration::rubric_hash($b, $instance));
        $this->assertSame(40, strlen(calibration::rubric_hash($a, $instance)));
        $renamed = ['one' => ['max_score' => 5], 'three' => ['max_score' => 4]];
        $this->assertNotSame(calibration::rubric_hash($a, $instance), calibration::rubric_hash($renamed, $instance));
        $resized = ['one' => ['max_score' => 5], 'two' => ['max_score' => 5]];
        $this->assertNotSame(calibration::rubric_hash($a, $instance), calibration::rubric_hash($resized, $instance));
    }

    /**
     * The hash covers everything the scoring prompt is built from, and no whitespace-only difference.
     *
     * @return void
     */
    public function test_hash_covers_the_prompt_inputs_but_not_whitespace(): void {
        $levels = self::levels();
        $criterion = ['name' => 'One', 'max_score' => 5, 'description' => 'Opens  well.', 'levels' => $levels];
        $instance = (object) [
            'id' => 1, 'scoringguidance' => 'Be strict.', 'speakinglevel' => 'general', 'ptype' => 'persuasive',
            'minseconds' => 60, 'maxseconds' => 300, 'sources' => "Source A\nSource B", 'minsources' => 1,
        ];
        $base = calibration::rubric_hash(['one' => $criterion], $instance);

        $spaced = $criterion;
        $spaced['description'] = "  Opens \n well. ";
        $spaced['levels'][0]['label'] = ' ' . $levels[0]['label'] . '  ';
        $spacedinstance = clone $instance;
        $spacedinstance->scoringguidance = "Be \n strict.  ";
        $this->assertSame($base, calibration::rubric_hash(['one' => $spaced], $spacedinstance));

        $changes = [
            'description' => ['description' => 'Opens badly.'],
            'level label' => ['levels' => array_replace($levels, [0 => ['label' => 'Superb'] + $levels[0]])],
            'level text' => ['levels' => array_replace($levels, [4 => ['description' => 'Nothing.'] + $levels[4]])],
            'audio' => ['audio' => true],
        ];
        foreach ($changes as $what => $change) {
            $this->assertNotSame($base, calibration::rubric_hash(['one' => $change + $criterion], $instance), $what);
        }
        $fields = [
            'scoringguidance' => 'Be kind.', 'speakinglevel' => 'esl_beginner', 'ptype' => 'informative',
            'minseconds' => 30, 'maxseconds' => 200, 'sources' => 'Source A', 'minsources' => 2,
        ];
        foreach ($fields as $field => $value) {
            $changed = clone $instance;
            $changed->$field = $value;
            $this->assertNotSame($base, calibration::rubric_hash(['one' => $criterion], $changed), $field);
        }
    }

    /**
     * A fixed eligible list and activity, for pinning rubric_hash() across releases.
     *
     * @return array [array $eligible, \stdClass $instance].
     */
    private static function pinned_fixture(): array {
        $eligible = [
            'introduction' => [
                'name' => 'Introduction', 'max_score' => 5, 'description' => 'Opens  with a clear purpose.',
                'levels' => [
                    ['score' => 1, 'label' => 'Missing', 'description' => 'No opening.'],
                    ['score' => 2, 'label' => 'Weak', 'description' => 'A vague opening.'],
                    ['score' => 3, 'label' => 'Fair', 'description' => 'States the topic.'],
                    ['score' => 4, 'label' => 'Good', 'description' => 'States the topic and purpose.'],
                    ['score' => 5, 'label' => 'Strong', 'description' => 'A hook, the topic and the purpose.'],
                ],
            ],
            'pronunciation' => ['name' => 'Pronunciation', 'max_score' => 4, 'description' => 'Clear sounds.', 'audio' => true],
        ];
        $instance = (object) [
            'id' => 1, 'scoringguidance' => 'Be strict.', 'speakinglevel' => 'general', 'ptype' => 'persuasive',
            'minseconds' => 60, 'maxseconds' => 300, 'sources' => "Source A\nSource B", 'minsources' => 1,
        ];
        return [$eligible, $instance];
    }

    /**
     * rubric_hash() returns what 0.10.1 returned for the same rubric, so an upgrade keeps every
     * calibration applying, and a visual criterion in the list changes nothing.
     *
     * @return void
     */
    public function test_hash_is_pinned_to_the_0_10_1_value_and_ignores_visual_criteria(): void {
        [$eligible, $instance] = self::pinned_fixture();
        // Computed on main at b27896e (0.10.1) before visual criteria could be eligible.
        $pinned = '8b8d1db557a0087a8eb1ae4891a487072e75168b';
        $this->assertSame($pinned, calibration::rubric_hash($eligible, $instance));

        $withvisual = $eligible + [
            'gesture and eye contact' => [
                'name' => 'Gesture and Eye Contact', 'max_score' => 5, 'description' => 'Looks up.', 'visual' => true,
                'levels' => self::levels(),
            ],
        ];
        $this->assertSame($pinned, calibration::rubric_hash($withvisual, $instance));
    }

    /**
     * Flagging or unflagging "judged from audio" after applying stops the calibration.
     *
     * @return void
     */
    public function test_changing_the_audio_flag_stops_the_calibration(): void {
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5],
        ]);
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['applies']);

        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true],
        ]);
        $this->assertSame('rubric', calibration::state($this->instance, $this->ctx)['reason']);

        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['applies']);
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5],
        ]);
        $this->assertSame('rubric', calibration::state($this->instance, $this->ctx)['reason']);
        $input = [self::entry('Introduction', 5)];
        $this->assertSame($input, calibration::apply_to_criteria($input, $this->instance, $this->ctx));
    }

    /**
     * Changing the activity's scoring guidance stops the calibration.
     *
     * @return void
     */
    public function test_changing_the_scoring_guidance_stops_the_calibration(): void {
        $this->use_mixed_rubric();
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $this->instance->scoringguidance = 'Mark the opening hard.';
        $this->assertSame('rubric', calibration::state($this->instance, $this->ctx)['reason']);
    }

    /**
     * An audio scoring client double reporting this model.
     *
     * @param string $model The model.
     * @return gemini_audio_client
     */
    private static function audio(string $model): gemini_audio_client {
        return new gemini_audio_client('test-key', $model);
    }

    /**
     * An audio criterion is adjusted while the audio model matches the one recorded on save.
     *
     * @return void
     */
    public function test_audio_criterion_applies_when_the_audio_model_matches(): void {
        $this->use_mixed_rubric();
        route_resolver::set_test_audio(self::audio('audio-one'));
        $id = calibration::save($this->instance, $this->ctx, ['pronunciation' => [5 => 4]], ['pronunciation' => ['n' => 10]], 2);

        $stats = json_decode((string) calibration::active((int) $this->instance->id)->stats, true);
        $this->assertSame(['route' => 'gemini', 'model' => 'audio-one'], $stats['_audio']);
        $this->assertSame(['n' => 10], $stats['pronunciation']);

        $audio = self::entry('Pronunciation', 5, ['basis' => audio_criteria::BASIS_AUDIO, 'provisional' => false]);
        $out = calibration::apply_to_criteria([$audio], $this->instance, $this->ctx);
        $this->assertSame(4, $out[0]['score']);
        $this->assertSame($id, $out[0]['calibrationid']);
        $this->assertFalse(calibration::state($this->instance, $this->ctx)['audiostopped']);
    }

    /**
     * A different audio model stops only the audio criteria, and the state says so.
     *
     * @return void
     */
    public function test_audio_criterion_skipped_when_the_audio_model_changed(): void {
        $this->use_mixed_rubric();
        route_resolver::set_test_audio(self::audio('audio-one'));
        calibration::save($this->instance, $this->ctx, ['pronunciation' => [5 => 4], 'introduction' => [5 => 4]], [], 2);
        route_resolver::set_test_audio(self::audio('audio-two'));

        $audio = self::entry('Pronunciation', 5, ['basis' => audio_criteria::BASIS_AUDIO, 'provisional' => false]);
        $out = calibration::apply_to_criteria([$audio, self::entry('Introduction', 5)], $this->instance, $this->ctx);
        $this->assertSame($audio, $out[0]);
        $this->assertSame(4, $out[1]['score']);
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertTrue($state['applies']);
        $this->assertTrue($state['audiostopped']);
    }

    /**
     * With no audio model recorded (audio scoring was off on save), audio criteria are never adjusted.
     *
     * @return void
     */
    public function test_audio_criterion_skipped_when_no_audio_model_was_recorded(): void {
        $this->use_mixed_rubric();
        route_resolver::set_test_audio(null);
        calibration::save($this->instance, $this->ctx, ['pronunciation' => [5 => 4]], [], 2);
        route_resolver::set_test_audio(self::audio('audio-one'));

        $audio = self::entry('Pronunciation', 5, ['basis' => audio_criteria::BASIS_AUDIO, 'provisional' => false]);
        $this->assertSame([$audio], calibration::apply_to_criteria([$audio], $this->instance, $this->ctx));
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['audiostopped']);

        // A row from before the key existed reads the same way.
        global $DB;
        $DB->set_field('presenterai_calibration', 'stats', '{}', ['presenteraiid' => $this->instance->id]);
        $this->assertSame([$audio], calibration::apply_to_criteria([$audio], $this->instance, $this->ctx));
    }

    /**
     * A table that moves a level more than one step, leaves 1 to the maximum, or isn't monotone is not
     * saved and, planted in a row by hand, not applied; other criteria still are.
     *
     * @return void
     */
    public function test_tables_outside_the_fit_rules_are_dropped(): void {
        global $DB;
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Body', 'description' => 'd', 'max_score' => 5],
        ]);
        $bad = [
            'shift of two' => [5 => 3],
            'below one' => [1 => 0],
            'above the maximum' => [5 => 6],
            'level above the maximum' => [6 => 5],
            'not monotone' => [3 => 4, 4 => 3],
        ];
        foreach ($bad as $what => $table) {
            $id = calibration::save($this->instance, $this->ctx, ['introduction' => $table, 'body' => [5 => 4]], [], 2);
            $this->assertSame(
                ['body' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
                calibration::active((int) $this->instance->id)->tables,
                $what
            );

            $DB->set_field('presenterai_calibration', 'mapping', json_encode([
                'introduction' => array_map('intval', $table),
                'body' => ['1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 4],
            ], JSON_FORCE_OBJECT), ['id' => $id]);
            $input = [];
            foreach (array_keys($table) as $from) {
                $input[] = self::entry('Introduction', (int) $from);
            }
            $out = calibration::apply_to_criteria(array_merge($input, [self::entry('Body', 5)]), $this->instance, $this->ctx);
            $this->assertSame($input, array_slice($out, 0, count($input)), $what);
            $this->assertSame(4, end($out)['score'], $what);
        }

        $this->expectException(\invalid_parameter_exception::class);
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 3]], [], 2);
    }

    /**
     * A table must name every level from 1 with no gap: planted by hand as {"3": 4}, it is not applied,
     * while a table save() filled in is.
     *
     * @return void
     */
    public function test_a_table_with_missing_levels_is_not_applied(): void {
        global $DB;
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Body', 'description' => 'd', 'max_score' => 5],
        ]);
        $id = calibration::save($this->instance, $this->ctx, ['introduction' => [3 => 4], 'body' => [5 => 4]], [], 2);
        $this->assertSame(
            ['introduction' => [1 => 1, 2 => 2, 3 => 4, 4 => 4, 5 => 5], 'body' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
            calibration::active((int) $this->instance->id)->tables,
            'save() fills each level it was not given with itself.'
        );

        $DB->set_field('presenterai_calibration', 'mapping', json_encode([
            'introduction' => ['3' => 4],
            'body' => ['1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 4],
        ]), ['id' => $id]);

        $this->assertSame(
            ['body' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
            calibration::active((int) $this->instance->id)->tables
        );
        $out = calibration::apply_to_criteria(
            [self::entry('Introduction', 3), self::entry('Body', 5)],
            $this->instance,
            $this->ctx
        );
        $this->assertSame(3, $out[0]['score'], 'A table with missing levels was applied.');
        $this->assertArrayNotHasKey('calibrated', $out[0]);
        $this->assertSame(4, $out[1]['score']);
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
        $second = calibration::save($this->instance, $this->ctx, ['introduction' => [4 => 3]], ['n' => 2], 2);

        $this->assertSame(2, $DB->count_records('presenterai_calibration', ['presenteraiid' => $this->instance->id]));
        $this->assertSame(
            1,
            $DB->count_records('presenterai_calibration', ['presenteraiid' => $this->instance->id, 'active' => 1])
        );
        $active = calibration::active((int) $this->instance->id);
        $this->assertSame($second, (int) $active->id);
        $this->assertNotSame($first, $second);
        $this->assertSame(['introduction' => [1 => 1, 2 => 2, 3 => 3, 4 => 3, 5 => 5]], $active->tables);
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
            'introduction' => [5 => 4],
            'gestures' => [5 => 4],
            'citing' => [5 => 4],
            'nonesuch' => [5 => 4],
        ], [], 2);
        $this->assertSame(
            ['introduction' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 4]],
            calibration::active((int) $this->instance->id)->tables
        );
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
        route_resolver::set_test_audio(self::audio('audio-one'));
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
        $this->assertSame(
            ['row' => null, 'applies' => false, 'reason' => '', 'audiostopped' => false, 'visualstopped' => false],
            $state
        );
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

    /**
     * Turn on still frames and counting the visual criteria, and install a vision model double.
     *
     * @param string $model The vision model the double reports.
     * @return void
     */
    private function use_video(string $model = 'vision-one'): void {
        global $DB;
        foreach (['videovision' => 1, 'visualscored' => 1, 'mode' => 'video'] as $field => $value) {
            $DB->set_field('presenterai', $field, $value, ['id' => $this->instance->id]);
            $this->instance->$field = $value;
        }
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, self::client('openai', $model));
    }

    /**
     * A visual criterion is eligible only while the activity counts it and takes frames, in rubric order.
     *
     * @return void
     */
    public function test_eligible_takes_a_visual_criterion_when_counted_and_frames_are_taken(): void {
        $this->use_mixed_rubric();
        $this->use_video();
        $this->assertSame(['introduction', 'pronunciation', 'citing', 'gestures'], array_keys(
            calibration::eligible($this->resolved(), $this->instance)
        ));

        $notcounted = clone $this->instance;
        $notcounted->visualscored = 0;
        $this->assertArrayNotHasKey('gestures', calibration::eligible($this->resolved(), $notcounted));

        $noframes = clone $this->instance;
        $noframes->videovision = 0;
        $this->assertArrayNotHasKey('gestures', calibration::eligible($this->resolved(), $noframes));

        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, self::client('core', 'core_ai'));
        $this->assertArrayNotHasKey('gestures', calibration::eligible($this->resolved(), $this->instance));
    }

    /**
     * visual_hash() follows the visual criteria's description, levels and maximum, not a spoken one's.
     *
     * @return void
     */
    public function test_visual_hash_follows_only_the_visual_criteria(): void {
        $instance = (object) ['id' => 1];
        $visual = ['name' => 'Gestures', 'max_score' => 5, 'description' => 'Looks up.', 'visual' => true,
            'levels' => self::levels()];
        $spoken = ['name' => 'Introduction', 'max_score' => 5, 'description' => 'Opens.'];
        $base = calibration::visual_hash(['introduction' => $spoken, 'gestures' => $visual], $instance);
        $this->assertSame(40, strlen($base));
        $this->assertSame('', calibration::visual_hash(['introduction' => $spoken], $instance));

        $respoken = ['description' => 'Opens with a story.', 'max_score' => 4] + $spoken;
        $this->assertSame($base, calibration::visual_hash(['introduction' => $respoken, 'gestures' => $visual], $instance));

        $levels = self::levels();
        $changes = [
            'description' => ['description' => 'Uses the hands.'],
            'levels' => ['levels' => array_replace($levels, [0 => ['label' => 'Frozen'] + $levels[0]])],
            'max' => ['max_score' => 4],
        ];
        foreach ($changes as $what => $change) {
            $this->assertNotSame(
                $base,
                calibration::visual_hash(['introduction' => $spoken, 'gestures' => $change + $visual], $instance),
                $what
            );
        }
    }

    /**
     * A visual criterion's table applies while the vision model and the visual criteria are the ones
     * recorded on save; otherwise only it stops, and the spoken tables keep applying.
     *
     * @return void
     */
    public function test_visual_table_applies_only_while_the_visual_key_matches(): void {
        global $DB;
        $this->use_mixed_rubric();
        $this->use_video();
        $id = calibration::save($this->instance, $this->ctx, ['gestures' => [5 => 4], 'introduction' => [5 => 4]], [], 2);
        $key = calibration::visual_key(calibration::eligible($this->resolved(), $this->instance), $this->instance);
        $this->assertStringStartsWith('openai:vision-one:', $key);
        $stats = json_decode((string) calibration::active((int) $this->instance->id)->stats, true);
        $this->assertSame($key, $stats[calibration::STATS_VISUAL]);

        $visual = self::entry('Gestures', 5, ['visual' => true]);
        $spoken = self::entry('Introduction', 5);
        $out = calibration::apply_to_criteria([$visual, $spoken], $this->instance, $this->ctx);
        $this->assertSame(4, $out[0]['score']);
        $this->assertSame(5, $out[0]['ai_score']);
        $this->assertSame($id, $out[0]['calibrationid']);
        $this->assertFalse(calibration::state($this->instance, $this->ctx)['visualstopped']);

        // An unassessed visual entry (no usable evidence) is never adjusted.
        $unassessed = self::entry('Gestures', 5, ['visual' => true, 'assessed' => false]);
        $this->assertSame([$unassessed], calibration::apply_to_criteria([$unassessed], $this->instance, $this->ctx));

        // Another vision model.
        $this->use_video('vision-two');
        $out = calibration::apply_to_criteria([$visual, $spoken], $this->instance, $this->ctx);
        $this->assertSame($visual, $out[0]);
        $this->assertSame(4, $out[1]['score']);
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertTrue($state['applies']);
        $this->assertTrue($state['visualstopped']);
        $this->assertFalse($state['audiostopped']);

        // No vision model at all.
        route_resolver::set_test_client(route_resolver::PURPOSE_VISION, null);
        $out = calibration::apply_to_criteria([$visual, $spoken], $this->instance, $this->ctx);
        $this->assertSame($visual, $out[0]);
        $this->assertSame(4, $out[1]['score']);

        // The visual criterion changed: the spoken hash is the same, so only the visual table stops.
        $this->use_video();
        $this->use_rubric([
            ['name' => 'Introduction', 'description' => 'd', 'max_score' => 5],
            ['name' => 'Pronunciation', 'description' => 'd', 'max_score' => 5, 'audio' => true],
            ['name' => 'Citing', 'description' => 'd', 'max_score' => 5, 'sources' => true, 'levels' => self::levels()],
            ['name' => 'Gestures', 'description' => 'Uses the hands.', 'max_score' => 5, 'visual' => true],
        ]);
        $out = calibration::apply_to_criteria([$visual, $spoken], $this->instance, $this->ctx);
        $this->assertSame($visual, $out[0]);
        $this->assertSame(4, $out[1]['score']);
        $this->assertTrue(calibration::state($this->instance, $this->ctx)['visualstopped']);

        // A calibration with no STATS_VISUAL (saved before 0.11.0) never adjusts a visual criterion.
        $this->use_mixed_rubric();
        $this->assertSame(4, calibration::apply_to_criteria([$visual], $this->instance, $this->ctx)[0]['score']);
        $DB->set_field('presenterai_calibration', 'stats', '{}', ['id' => $id]);
        $out = calibration::apply_to_criteria([$visual, $spoken], $this->instance, $this->ctx);
        $this->assertSame($visual, $out[0]);
        $this->assertSame(4, $out[1]['score']);
    }

    /**
     * Adding a counted visual criterion to an activity leaves rubric_hash() as it was, so a calibration
     * applied before keeps applying to the spoken criteria.
     *
     * @return void
     */
    public function test_turning_on_visual_scoring_keeps_an_existing_calibration(): void {
        $this->use_mixed_rubric();
        calibration::save($this->instance, $this->ctx, ['introduction' => [5 => 4]], [], 2);
        $this->use_video();
        $state = calibration::state($this->instance, $this->ctx);
        $this->assertTrue($state['applies']);
        $this->assertSame('', $state['reason']);
        $this->assertFalse($state['visualstopped'], 'It has no visual table to stop.');
    }
}
