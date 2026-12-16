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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/presenterai/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/presenterai/mod_form.php');

/**
 * The lib.php callbacks phase 2 adds, and the settings form they rely on.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::presenterai_delete_instance
 * @covers     ::presenterai_get_coursemodule_info
 * @covers     ::presenterai_scale_used
 * @covers     ::presenterai_scale_used_anywhere
 * @covers     \mod_presenterai_mod_form
 */
final class lib_test extends \advanced_testcase {
    /**
     * Custom rules reach customdata only with automatic completion, and the name and intro are cached.
     *
     * @return void
     */
    public function test_get_coursemodule_info(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('presenterai', [
            'course' => $course->id,
            'name' => 'Pitch practice',
            'intro' => '<p>Say it well.</p>',
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmit' => 1,
            'completionminscore' => 65,
            'showdescription' => 1,
        ]);
        $cm = $DB->get_record('course_modules', ['id' => $instance->cmid]);

        $info = presenterai_get_coursemodule_info($cm);
        $this->assertInstanceOf(\cached_cm_info::class, $info);
        $this->assertSame('Pitch practice', $info->name);
        $this->assertStringContainsString('Say it well.', $info->content);
        $this->assertSame(
            ['completionsubmit' => 1, 'completionminscore' => 65],
            $info->customdata['customcompletionrules']
        );

        $cm->completion = COMPLETION_TRACKING_MANUAL;
        $cm->showdescription = 0;
        $info = presenterai_get_coursemodule_info($cm);
        $this->assertTrue(empty($info->customdata['customcompletionrules']));
        $this->assertTrue(empty($info->content));

        $cm->instance = $instance->id + 1000;
        $this->assertNull(presenterai_get_coursemodule_info($cm));
    }

    /**
     * A scale is in use by the activity that grades with it, and only that one.
     *
     * @return void
     */
    public function test_scale_used(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $scale = $this->getDataGenerator()->create_scale();
        $unused = $this->getDataGenerator()->create_scale();
        $graded = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id, 'grade' => -$scale->id]);
        $points = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id, 'grade' => 10]);

        $this->assertTrue(presenterai_scale_used($graded->id, $scale->id));
        $this->assertFalse(presenterai_scale_used($points->id, $scale->id));
        $this->assertFalse(presenterai_scale_used($graded->id, $unused->id));
        $this->assertTrue(presenterai_scale_used_anywhere($scale->id));
        $this->assertFalse(presenterai_scale_used_anywhere($unused->id));
        $this->assertFalse(presenterai_scale_used_anywhere(0));
    }

    /**
     * The settings form offers the grade, the grading method and both completion rules.
     *
     * @return void
     */
    public function test_form_has_grade_and_completion_elements(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $PAGE->set_course($course);
        [, , , , $data] = $this->prepare_new($course);
        $form = new \mod_presenterai_mod_form($data, 0, null, $course);
        $mform = (fn() => $this->_form)->call($form);

        foreach (['grade', 'gradingmethod', 'completionsubmitgroup', 'completionminscoregroup'] as $name) {
            $this->assertTrue($mform->elementExists($name), "Missing element {$name}.");
        }
        $this->assertSame('highest', $mform->getElement('gradingmethod')->getValue()[0]);

        $this->assertFalse($form->completion_rule_enabled(['completionsubmitenabled' => 1, 'completionsubmit' => 0]));
        $this->assertFalse($form->completion_rule_enabled(['completionsubmitenabled' => 0, 'completionsubmit' => 2]));
        $this->assertTrue($form->completion_rule_enabled(['completionminscoreenabled' => 1, 'completionminscore' => 40]));

        $submitted = (object) [
            'completionunlocked' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmitenabled' => 0,
            'completionsubmit' => 3,
            'completionminscoreenabled' => 1,
            'completionminscore' => 40,
        ];
        $form->data_postprocessing($submitted);
        $this->assertSame(0, $submitted->completionsubmit, 'An unticked rule is zeroed.');
        $this->assertSame(40, $submitted->completionminscore);

        $submitted->completion = COMPLETION_TRACKING_MANUAL;
        $form->data_postprocessing($submitted);
        $this->assertSame(0, $submitted->completionminscore, 'Manual completion zeroes every rule.');
    }

    /**
     * Deleting an activity keeps its spend rows for cost totals but strips the learner from them.
     *
     * @return void
     */
    public function test_delete_instance_anonymises_aiusage(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $learner = $this->getDataGenerator()->create_user();
        $doomed = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);
        $kept = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');

        $usageids = [];
        foreach ([$doomed, $kept] as $instance) {
            $rec = $generator->create_recording(['presenteraiid' => $instance->id, 'userid' => $learner->id]);
            $usageids[$instance->id] = $DB->insert_record('presenterai_aiusage', (object) [
                'presenteraiid' => $instance->id,
                'recordingid' => $rec->id,
                'userid' => $learner->id,
                'action' => 'score',
                'estmicrocents' => 500,
                'timecreated' => time(),
            ]);
        }

        course_delete_module($doomed->cmid);

        $gone = $DB->get_record('presenterai_aiusage', ['id' => $usageids[$doomed->id]], '*', MUST_EXIST);
        $this->assertSame(0, (int) $gone->userid);
        $this->assertSame(0, (int) $gone->recordingid);
        $this->assertSame(500, (int) $gone->estmicrocents);
        $this->assertFalse($DB->record_exists('presenterai_recording', ['presenteraiid' => $doomed->id]));

        $other = $DB->get_record('presenterai_aiusage', ['id' => $usageids[$kept->id]], '*', MUST_EXIST);
        $this->assertSame((int) $learner->id, (int) $other->userid);
    }

    /**
     * Deleting an activity removes its calibration samples, marks and calibrations, and no other activity's.
     *
     * @return void
     */
    public function test_delete_instance_removes_calibration_rows(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $doomed = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);
        $kept = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);

        $sampleids = [];
        foreach ([$doomed, $kept] as $instance) {
            $sampleids[$instance->id] = $DB->insert_record('presenterai_calsample', (object) [
                'presenteraiid' => $instance->id,
                'kind' => 'generated',
                'durationseconds' => 30,
                'aistatus' => 'pending',
                'airoute' => '',
                'aimodel' => '',
                'createdby' => $user->id,
                'timecreated' => time(),
            ]);
            $DB->insert_record('presenterai_calmark', (object) [
                'sampleid' => $sampleids[$instance->id],
                'userid' => $user->id,
                'scores' => '{"clarity":3}',
                'timemodified' => time(),
            ]);
            $DB->insert_record('presenterai_calibration', (object) [
                'presenteraiid' => $instance->id,
                'rubricid' => 0,
                'rubrichash' => sha1('rubric'),
                'route' => '',
                'model' => '',
                'mapping' => '{}',
                'active' => 1,
                'appliedby' => $user->id,
                'timeapplied' => time(),
            ]);
        }

        course_delete_module($doomed->cmid);

        $this->assertFalse($DB->record_exists('presenterai_calsample', ['presenteraiid' => $doomed->id]));
        $this->assertFalse($DB->record_exists('presenterai_calmark', ['sampleid' => $sampleids[$doomed->id]]));
        $this->assertFalse($DB->record_exists('presenterai_calibration', ['presenteraiid' => $doomed->id]));

        $this->assertTrue($DB->record_exists('presenterai_calsample', ['presenteraiid' => $kept->id]));
        $this->assertTrue($DB->record_exists('presenterai_calmark', ['sampleid' => $sampleids[$kept->id]]));
        $this->assertTrue($DB->record_exists('presenterai_calibration', ['presenteraiid' => $kept->id]));
    }

    /**
     * prepare_new_moduleinfo_data() for a PresenterAI in section 0.
     *
     * @param \stdClass $course The course.
     * @return array As prepare_new_moduleinfo_data() returns.
     */
    private function prepare_new(\stdClass $course): array {
        return prepare_new_moduleinfo_data($course, 'presenterai', 0);
    }

    /**
     * Deleting a course deletes its course level rubrics, and no other course's.
     *
     * @covers \mod_presenterai\local\hook_callbacks::before_course_deleted
     * @return void
     */
    public function test_course_delete_removes_course_rubrics(): void {
        global $DB;
        $this->resetAfterTest();

        $criteria = [['name' => 'Content', 'description' => 'What was said.', 'max_score' => 5, 'visual' => false]];
        $doomed = $this->getDataGenerator()->create_course();
        $kept = $this->getDataGenerator()->create_course();
        $doomedctx = \context_course::instance($doomed->id);
        $keptctx = \context_course::instance($kept->id);
        \mod_presenterai\local\rubric_manager::create((int) $doomedctx->id, 'speech', 'Doomed', $criteria);
        $keep = \mod_presenterai\local\rubric_manager::create((int) $keptctx->id, 'speech', 'Kept', $criteria);

        delete_course($doomed, false);

        $this->assertFalse($DB->record_exists('presenterai_rubric', ['contextid' => $doomedctx->id]));
        $this->assertTrue($DB->record_exists('presenterai_rubric', ['id' => $keep]));
    }

    /**
     * "Calibrate scoring" follows Rubrics in the settings menu, for holders of mod/presenterai:calibrate only.
     *
     * @covers ::presenterai_extend_settings_navigation
     * @return void
     */
    public function test_navigation_adds_calibrate_for_the_capability_only(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $ctx = \context_module::instance($cm->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $keys = function () use ($course, $cm, $ctx): array {
            $page = new \moodle_page();
            $page->set_url('/mod/presenterai/view.php', ['id' => $cm->id]);
            $page->set_cm($cm, $course);
            $page->set_context($ctx);
            $node = \navigation_node::create('Activity', null, \navigation_node::TYPE_SETTING, null, 'modulesettings');
            presenterai_extend_settings_navigation(new \settings_navigation($page), $node);
            return $node->children->get_key_list();
        };

        $list = $keys();
        $this->assertContains('mod_presenterai_calibrate', $list);
        $this->assertSame(
            array_search('mod_presenterai_rubrics', $list, true) + 1,
            array_search('mod_presenterai_calibrate', $list, true)
        );

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/presenterai:calibrate', CAP_PROHIBIT, $roleid, $ctx->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertNotContains('mod_presenterai_calibrate', $keys());
    }
}
