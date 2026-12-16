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

namespace mod_presenterai\task;

/**
 * Score one calibration sample with the scoring model, off the web request.
 *
 * Custom data: {sampleid: int}, plus userid: int, the user whose action queued the scoring
 * and whom it runs as (calibration_samples::score() falls back to the sample's creator), and
 * deferrals: int on a task queued again because the rate limiter was refusing it (the running
 * task's own row would suppress an identical one, so the count also keeps the new task
 * distinct). A sample never gets a score row; the work is calibration_samples::score().
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class score_calibration_sample extends \core\task\adhoc_task {
    /**
     * Queue scoring for one sample.
     *
     * An identical task already queued isn't queued again.
     *
     * @param int $sampleid The calibration sample id.
     * @param int $userid The user whose action queued it; 0 for none.
     * @param int $runat When to run, a timestamp; 0 for as soon as possible.
     * @param int $deferrals How many times a rate limit has already deferred this sample.
     * @return void
     */
    public static function queue(int $sampleid, int $userid = 0, int $runat = 0, int $deferrals = 0): void {
        $task = new self();
        $task->set_component('mod_presenterai');
        $data = ['sampleid' => $sampleid];
        if ($userid > 0) {
            $data['userid'] = $userid;
        }
        if ($deferrals > 0) {
            $data['deferrals'] = $deferrals;
        }
        $task->set_custom_data($data);
        if ($runat > 0) {
            $task->set_next_run_time($runat);
        }
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * A name for the task, for the admin task logs.
     *
     * @return string
     */
    public function get_name() {
        return get_string('calibration_score_task', 'mod_presenterai');
    }

    /**
     * Score the sample named in the custom data.
     *
     * Transient failures are retried while the backoff is young, as for a recording: from the
     * fail delay score_recording::RETRY_UNTIL_DELAY on, the sample is failed instead.
     *
     * @return void
     */
    public function execute() {
        $data = $this->get_custom_data();
        $sampleid = (int) ($data->sampleid ?? 0);
        if ($sampleid <= 0) {
            return;
        }
        $mayretry = $this->get_fail_delay() < score_recording::RETRY_UNTIL_DELAY;
        \mod_presenterai\local\calibration_samples::score(
            $sampleid,
            $mayretry,
            (int) ($data->deferrals ?? 0),
            (int) ($data->userid ?? 0)
        );
    }
}
