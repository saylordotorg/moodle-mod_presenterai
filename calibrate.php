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

/**
 * Calibrate scoring: compare the AI's scores with instructors' on sample speeches, and apply an adjustment.
 *
 * The page needs mod/presenterai:calibrate. Every state-changing action (generate, addattempts,
 * deletesample, rescore, apply, remove) goes through calibration_actions::run(), which refuses
 * anything but a POST with the sesskey and checks each action's own capabilities, then the page
 * redirects back with a notice. Deleting a sample that raters have scored first shows the standard
 * confirmation page; only its continue button (another POST, with confirm=1) deletes. action=mark
 * shows one sample's marking form on a GET; the form carries its own sesskey when it's saved.
 * Blind marking: neither screen shows the AI's scores for a sample until the viewer has saved
 * their own (calibrate_page).
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_presenterai\form\calibration_mark_form;
use mod_presenterai\local\calibration_actions;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\output\calibrate_page;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$showcomparison = optional_param('showcomparison', false, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'presenterai');
require_login($course, false, $cm);

$context = context_module::instance($cm->id);
require_capability('mod/presenterai:calibrate', $context);
$instance = $DB->get_record('presenterai', ['id' => $cm->instance], '*', MUST_EXIST);

$baseurl = new moodle_url('/mod/presenterai/calibrate.php', ['id' => $cm->id]);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_activity_record($instance);
$title = get_string('calibrate_scoring', 'mod_presenterai');
$PAGE->set_title($title . moodle_page::TITLE_SEPARATOR . format_string($instance->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add($title, $baseurl);

// The same active group as the submissions report: in separate groups core limits it to the
// viewer's own groups unless they hold accessallgroups.
$groupid = (int) groups_get_activity_group($cm, true);

if (in_array($action, calibration_actions::ACTIONS, true)) {
    [$message, $type] = calibration_actions::run($action, $instance, $cm, $context, (int) $USER->id, $groupid);
    if ($type === calibration_actions::CONFIRM) {
        // Deleting a sample raters have scored: ask first, with a plain POST form that carries the sesskey.
        $continue = new single_button(new moodle_url($baseurl, [
            'action' => 'deletesample',
            'sampleid' => required_param('sampleid', PARAM_INT),
            'confirm' => 1,
            'sesskey' => sesskey(),
        ]), get_string('calibration_delete', 'mod_presenterai'), 'post', single_button::BUTTON_DANGER);
        echo $OUTPUT->header();
        echo $OUTPUT->heading($title);
        echo $OUTPUT->confirm($message, $continue, $baseurl);
        echo $OUTPUT->footer();
        exit;
    }
    redirect($baseurl, $message, null, $type);
}

if ($action === 'mark') {
    $sample = calibrate_page::markable_sample($instance, $context, (int) $USER->id, required_param('sampleid', PARAM_INT));
    $page = new calibrate_page($instance, $cm, $context, (int) $USER->id, $groupid);
    $form = new calibration_mark_form(
        new moodle_url($baseurl, ['action' => 'mark', 'sampleid' => (int) $sample->id]),
        ['cmid' => (int) $cm->id, 'sample' => $sample, 'criteria' => $page->criteria($sample)]
    );
    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    if ($form->get_data()) {
        [$message, $type] = calibration_actions::save_mark($instance, $cm, $context, (int) $USER->id, (int) $sample->id, $form);
        redirect($baseurl, $message, null, $type);
    }
    $mine = calibration_samples::marks([(int) $sample->id])[(int) $sample->id] ?? [];
    foreach ($mine as $mark) {
        if ((int) $mark->userid === (int) $USER->id) {
            $form->set_mark($mark->levels, (string) ($mark->ratercomment ?? ''));
        }
    }

    $markcontext = $page->mark_context($sample, $form->render());
    $PAGE->set_url(new moodle_url($baseurl, ['action' => 'mark', 'sampleid' => (int) $sample->id]));
    $PAGE->navbar->add($markcontext['heading']);
    if ($markcontext['canplay']) {
        // The grading screen's controller, which opens the shared player and checks access again.
        $PAGE->requires->js_call_amd('mod_presenterai/grading', 'init', ['#' . calibrate_page::MARK_ROOT_ID]);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($title);
    echo $OUTPUT->render_from_template('mod_presenterai/calibrate_mark', $markcontext);
    echo $OUTPUT->footer();
    exit;
}

$groupselector = has_capability('mod/presenterai:viewallattempts', $context) ? groups_print_activity_menu($cm, $baseurl, true) : '';
$page = new calibrate_page($instance, $cm, $context, (int) $USER->id, $groupid, $groupselector, $showcomparison);
echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render_from_template('mod_presenterai/calibrate', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
