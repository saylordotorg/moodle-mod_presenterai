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

use mod_presenterai\local\calibration_generator;
use mod_presenterai\local\calibration_samples;

/**
 * Write the calibration sample speeches for one activity, off the web request.
 *
 * Custom data: {sampleids: int[], tiers: string[]}, the tiers in the same order as the ids. The tiers
 * travel only here: nothing stored on a sample says which one it was. A sample that fails is marked
 * failed and the rest carry on. The task never rethrows and never queues itself again.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_calibration_samples extends \core\task\adhoc_task {
    /**
     * Queue the writing of these samples.
     *
     * @param int[] $sampleids The placeholder sample ids.
     * @param string[] $tiers One of calibration_generator::TIERS for each id, in order.
     * @return void
     */
    public static function queue(array $sampleids, array $tiers): void {
        $task = new self();
        $task->set_component('mod_presenterai');
        $task->set_custom_data(['sampleids' => array_values($sampleids), 'tiers' => array_values($tiers)]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * A name for the task, for the admin task logs.
     *
     * @return string
     */
    public function get_name() {
        return get_string('calibration_generate_task', 'mod_presenterai');
    }

    /**
     * Write each sample that is still waiting to be written.
     *
     * @return void
     */
    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $ids = array_values((array) ($data->sampleids ?? []));
        $tiers = array_values((array) ($data->tiers ?? []));
        foreach ($ids as $i => $id) {
            $sample = $DB->get_record('presenterai_calsample', ['id' => (int) $id]);
            if (!$sample || $sample->aistatus !== calibration_samples::STATUS_GENERATING) {
                continue;
            }
            try {
                $instance = $DB->get_record('presenterai', ['id' => $sample->presenteraiid], '*', MUST_EXIST);
                $cm = get_coursemodule_from_instance('presenterai', $instance->id, 0, false, MUST_EXIST);
                $tier = (string) ($tiers[$i] ?? '');
                calibration_generator::generate(
                    $sample,
                    $instance,
                    \context_module::instance($cm->id),
                    in_array($tier, calibration_generator::TIERS, true) ? $tier : 'middling'
                );
            } catch (\Throwable $e) {
                // Whatever went wrong, only this sample fails, and the reason carries no text.
                $DB->set_field('presenterai_calsample', 'aistatus', calibration_samples::STATUS_FAILED, ['id' => $sample->id]);
                mtrace('PresenterAI calibration: sample ' . (int) $sample->id . ' failed to generate ('
                    . clean_param(get_class($e), PARAM_ALPHANUMEXT) . ').');
            }
        }
    }
}
