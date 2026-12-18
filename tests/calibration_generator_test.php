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
use mod_presenterai\local\ai\http_client;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\calibration_generator;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\task\generate_calibration_samples;
use mod_presenterai\task\score_calibration_sample;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');

/**
 * Calibration sample generation: the tiers, the prompt, the one call per sample and the run limits.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\calibration_generator
 * @covers     \mod_presenterai\task\generate_calibration_samples
 */
final class calibration_generator_test extends \advanced_testcase {
    /** @var string A speech long enough to keep. */
    private const SPEECH = 'Good afternoon everyone. Today I want to talk about wind turbines and why they matter for '
        . 'the power we all use every day, starting with how a blade catches the air.';

    /** @var \stdClass The activity, carrying cmid. */
    private \stdClass $instance;

    /** @var \context_module The activity's context. */
    private \context_module $ctx;

    /** @var \stdClass The instructor. */
    private \stdClass $teacher;

    /**
     * One activity with a topic and sources, an instructor, and a writing model double.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        route_resolver::reset_test_doubles();
        $course = $this->getDataGenerator()->create_course();
        $this->instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $course->id,
            'name' => 'Energy talk',
            'grade' => 100,
            'ptype' => 'persuasive',
            'minseconds' => 60,
            'maxseconds' => 180,
            'sources' => "Smith 2020, Wind Power\nhttps://example.org/grid",
            'minsources' => 1,
        ]);
        $this->ctx = \context_module::instance($this->instance->cmid);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $DB->insert_record('presenterai_topic', (object) [
            'presenteraiid' => $this->instance->id,
            'title' => 'Why wind power wins',
            'instructions' => '',
            'instructionsformat' => 1,
            'sortorder' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([self::SPEECH]));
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
     * One placeholder sample for the instructor.
     *
     * @param int $userid The creator, the instructor by default.
     * @return \stdClass The sample row.
     */
    private function placeholder(int $userid = 0): \stdClass {
        global $DB;
        $id = calibration_samples::add_generated_placeholders(
            (int) $this->instance->id,
            1,
            $userid ?: (int) $this->teacher->id
        )[0];
        return $DB->get_record('presenterai_calsample', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Counts of each tier in a list.
     *
     * @param string[] $tiers The tiers.
     * @return array tier => count
     */
    private static function tally(array $tiers): array {
        $counts = array_count_values($tiers);
        ksort($counts);
        return $counts;
    }

    /**
     * Tiers are as even as the count allows, with the extras going to middling and then weak.
     *
     * @return void
     */
    public function test_tiers_are_spread_evenly(): void {
        $this->assertSame(['middling' => 3, 'strong' => 2, 'weak' => 3], self::tally(calibration_generator::tiers_for(8)));
        $this->assertSame(['middling' => 1, 'strong' => 1, 'weak' => 1], self::tally(calibration_generator::tiers_for(3)));
        $this->assertSame(['middling'], calibration_generator::tiers_for(1));
        $this->assertSame(['middling' => 1, 'weak' => 1], self::tally(calibration_generator::tiers_for(2)));
        $this->assertCount(20, calibration_generator::tiers_for(20));

        // The order is shuffled: over many runs more than one order comes out.
        $orders = [];
        for ($i = 0; $i < 40; $i++) {
            $orders[implode(',', calibration_generator::tiers_for(8))] = true;
        }
        $this->assertGreaterThan(1, count($orders));
    }

    /**
     * The prompt carries the topic, every source and the target length, and tells the model not to state the quality.
     *
     * @return void
     */
    public function test_prompt_names_topic_sources_and_target_length(): void {
        $prompt = calibration_generator::prompt($this->instance, $this->ctx, 'middling');

        // The midpoint of 60 and 180 seconds is 2 minutes, 280 words at 140 a minute.
        $this->assertStringContainsString('Why wind power wins', $prompt['user']);
        $this->assertStringContainsString('Smith 2020, Wind Power', $prompt['user']);
        $this->assertStringContainsString('https://example.org/grid', $prompt['user']);
        $this->assertStringContainsString('280 words', $prompt['user']);
        $this->assertStringContainsString('persuasive', $prompt['user']);
        $this->assertStringContainsString('roughly 2 minutes', $prompt['user']);
        $this->assertStringContainsString('cites at least 1 of them', $prompt['user']);
        $this->assertStringContainsString('Never state or hint at how good the speech is', $prompt['system']);
        $this->assertStringContainsString('no title, no headings, no stage directions', $prompt['system']);
    }

    /**
     * Each tier brings its own wording, and only its own.
     *
     * @return void
     */
    public function test_each_tier_has_its_own_wording(): void {
        $weak = calibration_generator::prompt($this->instance, $this->ctx, 'weak')['user'];
        $middling = calibration_generator::prompt($this->instance, $this->ctx, 'middling')['user'];
        $strong = calibration_generator::prompt($this->instance, $this->ctx, 'strong')['user'];

        $this->assertStringContainsString('a weak speech', $weak);
        $this->assertStringContainsString('its conclusion is brief', $middling);
        $this->assertStringContainsString('a middling speech', $middling);
        $this->assertStringContainsString('a strong speech', $strong);
        foreach (['a weak speech' => $weak, 'a middling speech' => $middling, 'a strong speech' => $strong] as $label => $text) {
            foreach (['a weak speech', 'a middling speech', 'a strong speech'] as $other) {
                $this->assertSame($other === $label, str_contains($text, $other), $label . ' vs ' . $other);
            }
        }
        $this->assertCount(3, array_unique([$weak, $middling, $strong]));
    }

    /**
     * Without a topic the activity's name is used, with no limits the length is 3 minutes, and a tier steers the text.
     *
     * @return void
     */
    public function test_prompt_falls_back_to_the_activity_name_and_three_minutes(): void {
        global $DB;
        $DB->delete_records('presenterai_topic');
        $this->instance->minseconds = 0;
        $this->instance->maxseconds = 0;
        $this->instance->sources = null;

        $weak = calibration_generator::prompt($this->instance, $this->ctx, 'weak');
        $strong = calibration_generator::prompt($this->instance, $this->ctx, 'strong');

        $this->assertStringContainsString('Energy talk', $weak['user']);
        $this->assertStringContainsString('420 words', $weak['user']);
        $this->assertStringNotContainsString('cite these sources', $weak['user']);
        $this->assertStringContainsString('no clear thesis', $weak['user']);
        $this->assertStringContainsString('meets every top-level description', $strong['user']);
        $this->assertNotSame($weak['user'], $strong['user']);
    }

    /**
     * The rubric's criteria and their level 5 and level 1 text are in the prompt, and the scorer's guidance is not.
     *
     * @return void
     */
    public function test_prompt_includes_the_rubric_and_leaves_out_scoring_guidance(): void {
        global $DB;
        $DB->set_field('presenterai', 'scoringguidance', 'Be harsh on conclusions.', ['id' => $this->instance->id]);
        $this->instance->scoringguidance = 'Be harsh on conclusions.';
        $this->use_rubric([[
            'name' => 'Opening hook',
            'description' => 'plain description',
            'max_score' => 5,
            'levels' => [
                ['score' => 5, 'label' => 'Gripping', 'description' => 'Opens with a vivid story.'],
                ['score' => 4, 'label' => 'Good', 'description' => 'Four text.'],
                ['score' => 3, 'label' => 'Fair', 'description' => 'Three text.'],
                ['score' => 2, 'label' => 'Weak', 'description' => 'Two text.'],
                ['score' => 1, 'label' => 'Missing', 'description' => 'Starts with no hook at all.'],
            ],
        ], ['name' => 'Pacing', 'description' => 'Steady pace throughout.', 'max_score' => 5]]);

        $prompt = calibration_generator::prompt($this->instance, $this->ctx, 'strong');

        $this->assertStringContainsString('Opening hook | 5: Gripping Opens with a vivid story.', $prompt['user']);
        $this->assertStringContainsString('| 1: Missing Starts with no hook at all.', $prompt['user']);
        $this->assertStringNotContainsString('Four text.', $prompt['user']);
        $this->assertStringContainsString('Pacing: Steady pace throughout.', $prompt['user']);
        $this->assertStringNotContainsString('Be harsh on conclusions.', $prompt['user'] . $prompt['system']);
    }

    /**
     * A criterion judged from video is left out of the writing prompt even when it is calibratable: a
     * written sample has no video to judge.
     *
     * @return void
     */
    public function test_prompt_leaves_out_criteria_judged_from_video(): void {
        global $DB;
        foreach (['videovision' => 1, 'visualscored' => 1, 'mode' => 'video'] as $field => $value) {
            $DB->set_field('presenterai', $field, $value, ['id' => $this->instance->id]);
            $this->instance->$field = $value;
        }
        $this->use_rubric([
            ['name' => 'Pacing', 'description' => 'Steady pace throughout.', 'max_score' => 5],
            ['name' => 'Gesture and Eye Contact', 'description' => 'Looks at the audience.', 'max_score' => 5,
                'visual' => true],
        ]);
        $eligible = \mod_presenterai\local\calibration::eligible(
            \mod_presenterai\local\rubric_manager::resolve($this->instance, $this->ctx)['criteria'],
            $this->instance
        );
        $this->assertArrayHasKey('gesture and eye contact', $eligible);

        $prompt = calibration_generator::prompt($this->instance, $this->ctx, 'strong');

        $this->assertStringContainsString('Pacing: Steady pace throughout.', $prompt['user']);
        $this->assertStringNotContainsString('Gesture and Eye Contact', $prompt['user']);
        $this->assertStringNotContainsString('Looks at the audience.', $prompt['user']);
    }

    /**
     * A long topic and long rubric text are cut to the scoring prompt's topic limit.
     *
     * @return void
     */
    public function test_prompt_caps_topic_and_rubric_text(): void {
        global $DB;
        $cap = \mod_presenterai\local\scoring_prompt::MAX_TOPIC_CHARS;
        // A topic title column is shorter than the cap, so the name fallback carries the long text.
        $DB->delete_records('presenterai_topic');
        $this->instance->name = str_repeat('T', $cap + 50);
        $this->use_rubric([['name' => 'Pacing', 'description' => str_repeat('D', $cap + 50), 'max_score' => 5]]);

        $user = calibration_generator::prompt($this->instance, $this->ctx, 'weak')['user'];

        $this->assertStringContainsString(str_repeat('T', $cap), $user);
        $this->assertStringNotContainsString(str_repeat('T', $cap + 1), $user);
        $this->assertStringContainsString(str_repeat('D', $cap), $user);
        $this->assertStringNotContainsString(str_repeat('D', $cap + 1), $user);
    }

    /**
     * Point the activity at a new rubric with these criteria.
     *
     * @param array[] $criteria Rubric criteria as the editor stores them.
     * @return void
     */
    private function use_rubric(array $criteria): void {
        global $DB;
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        $rubric = $gen->create_rubric(['contextid' => $this->ctx->id, 'criteria' => json_encode($criteria)]);
        $DB->set_field('presenterai', 'rubricid', $rubric->id, ['id' => $this->instance->id]);
        $this->instance->rubricid = $rubric->id;
    }

    /**
     * A written speech fills the sample, sets pending, queues scoring and logs usage for the instructor, without the tier.
     *
     * @return void
     */
    public function test_generate_fills_the_transcript_and_queues_scoring(): void {
        global $DB;
        $client = scorer_test::fake_client([self::SPEECH]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $sample = $this->placeholder();

        calibration_generator::generate($sample, $this->instance, $this->ctx, 'strong');

        $row = $DB->get_record('presenterai_calsample', ['id' => $sample->id], '*', MUST_EXIST);
        $this->assertSame('pending', $row->aistatus);
        $this->assertSame(self::SPEECH, $row->transcript);
        $words = count_words(self::SPEECH);
        $this->assertSame((int) round($words / 140 * 60), (int) $row->durationseconds);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(score_calibration_sample::class));
        $usage = $DB->get_records('presenterai_aiusage');
        $this->assertCount(1, $usage);
        $this->assertSame('cal_generate', reset($usage)->action);
        $this->assertSame((int) $this->teacher->id, (int) reset($usage)->userid);
        $this->assertCount(1, $client->calls);
        $this->assertArrayNotHasKey('temperature', $client->calls[0][2]);
        $this->assertArrayNotHasKey('schema', $client->calls[0][2]);
        $this->assertSame((int) $this->teacher->id, $client->calls[0][2]['userid']);
        $this->assertSame((int) $this->ctx->id, $client->calls[0][2]['contextid']);
        $this->assertSame(120, $client->calls[0][2]['timeout']);
        // 280 words at the midpoint of the limits: 2 tokens a word plus headroom.
        $this->assertSame(min(4096, 2 * 280 + 400), $client->calls[0][2]['max_tokens']);
        $this->assertStringNotContainsString('strong', json_encode($row));
    }

    /**
     * A long talk's token allowance stops at 4096.
     *
     * @return void
     */
    public function test_max_tokens_is_capped_at_4096(): void {
        $client = scorer_test::fake_client([self::SPEECH]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $this->instance->minseconds = 1800;
        $this->instance->maxseconds = 3600;

        calibration_generator::generate($this->placeholder(), $this->instance, $this->ctx, 'strong');

        $this->assertSame(4096, $client->calls[0][2]['max_tokens']);
        $this->assertStringContainsString('6300 words', $client->calls[0][1]);
    }

    /**
     * A reply shorter than the scorer's minimum fails that sample and queues nothing, and usage is still recorded.
     *
     * @return void
     */
    public function test_short_reply_fails_the_sample(): void {
        global $DB;
        $this->expectOutputRegex('/was not written \(short reply\)/');
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client(['Too short.']));
        $sample = $this->placeholder();

        calibration_generator::generate($sample, $this->instance, $this->ctx, 'weak');

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $sample->id]));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(score_calibration_sample::class));
        $this->assertSame(1, $DB->count_records('presenterai_aiusage'));
    }

    /**
     * An exception from the model fails the sample, and the call is still recorded.
     *
     * @return void
     */
    public function test_a_model_error_fails_only_that_sample(): void {
        global $DB;
        $this->expectOutputRegex('/was not written \(timeout\)/');
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([
            ai_exception::for_reason(ai_exception::TIMEOUT),
        ]));
        $sample = $this->placeholder();

        calibration_generator::generate($sample, $this->instance, $this->ctx, 'weak');

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $sample->id]));
        $this->assertSame(1, $DB->count_records('presenterai_aiusage'));
    }

    /**
     * An instructor who may not use AI gets a failed sample and no model call.
     *
     * @return void
     */
    public function test_instructor_without_useai_fails_the_sample_with_no_call(): void {
        global $DB;
        $this->expectOutputRegex('/was not written \(not allowed\)/');
        $client = scorer_test::fake_client([self::SPEECH]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $outsider = $this->getDataGenerator()->create_user();
        $sample = $this->placeholder((int) $outsider->id);

        calibration_generator::generate($sample, $this->instance, $this->ctx, 'middling');

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $sample->id]));
        $this->assertCount(0, $client->calls);
        $this->assertSame(0, $DB->count_records('presenterai_aiusage'));
    }

    /**
     * Run as the real task, each waiting sample is written in turn, a failure doesn't stop the rest, and none is retried.
     *
     * @return void
     */
    public function test_the_task_writes_each_sample_and_carries_on_after_a_failure(): void {
        global $DB;
        $this->preventResetByRollback();
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([
            'Short.',
            self::SPEECH,
        ]));
        $ids = calibration_samples::add_generated_placeholders((int) $this->instance->id, 2, (int) $this->teacher->id);
        generate_calibration_samples::queue($ids, ['weak', 'strong']);
        $queued = \core\task\manager::get_adhoc_tasks(generate_calibration_samples::class);
        $this->assertCount(1, $queued);

        ob_start();
        reset($queued)->execute();
        ob_end_clean();

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $ids[0]]));
        $this->assertSame('pending', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $ids[1]]));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(generate_calibration_samples::class));
    }

    /**
     * A sample that has already been written or removed is left alone by the task.
     *
     * @return void
     */
    public function test_the_task_skips_samples_that_are_no_longer_waiting(): void {
        global $DB;
        $client = scorer_test::fake_client([self::SPEECH]);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $ids = calibration_samples::add_generated_placeholders((int) $this->instance->id, 2, (int) $this->teacher->id);
        $DB->set_field('presenterai_calsample', 'aistatus', 'scored', ['id' => $ids[0]]);
        $DB->delete_records('presenterai_calsample', ['id' => $ids[1]]);
        generate_calibration_samples::queue($ids, ['weak', 'strong']);
        $queued = \core\task\manager::get_adhoc_tasks(generate_calibration_samples::class);

        reset($queued)->execute();

        $this->assertCount(0, $client->calls);
    }

    /**
     * Starting a run makes placeholders and one task whose data holds the tiers, and nothing on the rows does.
     *
     * @return void
     */
    public function test_start_makes_placeholders_and_one_task(): void {
        global $DB;
        $count = calibration_generator::start($this->instance, 5, (int) $this->teacher->id);

        $this->assertSame(5, $count);
        $rows = $DB->get_records('presenterai_calsample');
        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertSame('generating', $row->aistatus);
            $this->assertStringNotContainsString('weak', json_encode($row));
        }
        $tasks = \core\task\manager::get_adhoc_tasks(generate_calibration_samples::class);
        $this->assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        $this->assertCount(5, $data->sampleids);
        $this->assertCount(5, $data->tiers);
    }

    /**
     * The third run in an hour is refused with a rate limit error and adds no rows.
     *
     * @return void
     */
    public function test_third_run_in_an_hour_is_refused(): void {
        global $DB;
        rate_limiter::set_test_now(1900000000);
        calibration_generator::start($this->instance, 2, (int) $this->teacher->id);
        calibration_generator::start($this->instance, 2, (int) $this->teacher->id);
        $this->assertSame(4, $DB->count_records('presenterai_calsample'));

        try {
            calibration_generator::start($this->instance, 2, (int) $this->teacher->id);
            $this->fail('The third run was accepted.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::RATE_LIMITED, $e->reason);
            $this->assertGreaterThan(0, $e->retryafter);
        }
        $this->assertSame(4, $DB->count_records('presenterai_calsample'));
        $this->assertCount(2, \core\task\manager::get_adhoc_tasks(generate_calibration_samples::class));
    }

    /**
     * Asking for more than twenty, or fewer than one, is clamped.
     *
     * @return void
     */
    public function test_start_clamps_the_count_to_twenty(): void {
        global $DB;
        $this->assertSame(20, calibration_generator::start($this->instance, 99, (int) $this->teacher->id));
        $this->assertSame(20, $DB->count_records('presenterai_calsample'));
        $this->assertSame(1, calibration_generator::start($this->instance, 0, (int) $this->teacher->id));
        $this->assertSame(21, $DB->count_records('presenterai_calsample'));
    }

    /**
     * On the core AI route a run is refused before the limiter is touched and adds no rows.
     *
     * @return void
     */
    public function test_start_is_refused_on_the_core_route_and_costs_no_rate_limit(): void {
        global $DB;
        rate_limiter::set_test_now(1900000000);
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $this->core_client());

        for ($i = 0; $i < rate_limiter::CALGENERATE_MAX + 1; $i++) {
            try {
                calibration_generator::start($this->instance, 3, (int) $this->teacher->id);
                $this->fail('A run was accepted on the core route.');
            } catch (\moodle_exception $e) {
                $this->assertSame('calibration_unavailable_core', $e->errorcode);
            }
        }
        $this->assertSame(0, $DB->count_records('presenterai_calsample'));

        // None of those refusals counted: a run on a real route still goes through.
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        $this->assertSame(3, calibration_generator::start($this->instance, 3, (int) $this->teacher->id));
    }

    /**
     * Without a scoring model or transcription a run is refused as not configured.
     *
     * @return void
     */
    public function test_start_needs_ai_to_be_ready(): void {
        global $DB;
        route_resolver::set_test_stt(null);

        try {
            calibration_generator::start($this->instance, 3, (int) $this->teacher->id);
            $this->fail('A run was accepted with AI not ready.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::NOT_CONFIGURED, $e->reason);
        }
        $this->assertSame(0, $DB->count_records('presenterai_calsample'));

        // The refusal didn't count: every run the limit allows is still there.
        route_resolver::set_test_stt(scorer_test::fake_stt([]));
        for ($i = 0; $i < rate_limiter::CALGENERATE_MAX; $i++) {
            $this->assertSame(1, calibration_generator::start($this->instance, 1, (int) $this->teacher->id));
        }
    }

    /**
     * A sample written while the route is core fails with no model call, for its own reason.
     *
     * @return void
     */
    public function test_a_sample_generated_on_the_core_route_fails_with_no_call(): void {
        global $DB;
        $client = $this->core_client();
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, $client);
        $sample = $this->placeholder();
        $this->expectOutputRegex('/was not written \(unavailable on the core route\)/');

        calibration_generator::generate($sample, $this->instance, $this->ctx, 'middling');

        $this->assertSame('failed', $DB->get_field('presenterai_calsample', 'aistatus', ['id' => $sample->id]));
        $this->assertSame(0, $DB->count_records('presenterai_aiusage'));
    }

    /**
     * A scoring client double that reports the Moodle core route.
     *
     * @return client_interface
     */
    private function core_client(): client_interface {
        return new class implements client_interface {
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
                return false;
            }

            /**
             * Whether structured output is claimed.
             *
             * @return bool
             */
            public function supports_json_schema(): bool {
                return false;
            }

            /**
             * The route.
             *
             * @return string
             */
            public function route(): string {
                return 'core';
            }

            /**
             * The model.
             *
             * @return string
             */
            public function model(): string {
                return 'core_ai';
            }

            /**
             * The last call's usage.
             *
             * @return array
             */
            public function last_usage(): array {
                return [];
            }
        };
    }
}
