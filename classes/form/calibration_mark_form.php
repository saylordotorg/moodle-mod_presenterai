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

namespace mod_presenterai\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use mod_presenterai\local\rubric_manager;

/**
 * The rater's marks for one calibration sample: a level per criterion and an optional comment.
 *
 * Custom data: 'cmid', 'sample' (the sample row) and 'criteria'. The criteria are the calibratable
 * ones for this sample (a criterion judged from video only on a sample with still frames, labelled
 * "from video"), resolved on the server, with their levels where the rubric has them, and they are
 * the only source of names and maxima: get_levels() maps each select back by its position in that
 * list, never by a name from the POST. "Not scored" leaves a criterion out, so that sample doesn't
 * count for it. Nothing about the AI's scores is in this form.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calibration_mark_form extends \moodleform {
    /**
     * The form elements.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id', (int) ($this->_customdata['cmid'] ?? 0));
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'mark');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('hidden', 'sampleid', (int) ($this->_customdata['sample']->id ?? 0));
        $mform->setType('sampleid', PARAM_INT);

        foreach ($this->criteria() as $i => $criterion) {
            $max = max(1, (int) ($criterion['max_score'] ?? 0));
            $labels = [];
            foreach ($criterion['levels'] ?? [] as $level) {
                $labels[(int) $level['score']] = (string) $level['label'];
            }
            $options = ['' => get_string('calibration_notscored', 'mod_presenterai')];
            for ($n = 1; $n <= $max; $n++) {
                $options[$n] = isset($labels[$n])
                    ? get_string('calibration_levellabel', 'mod_presenterai', (object) ['level' => $n, 'label' => s($labels[$n])])
                    : (string) $n;
            }
            $label = format_string((string) $criterion['name']);
            if (!empty($criterion['visual'])) {
                $label = get_string('calibration_fromvideo', 'mod_presenterai', $label);
            }
            $mform->addElement('select', 'level_' . $i, $label, $options);
            $mform->setType('level_' . $i, PARAM_RAW_TRIMMED);
            $mform->setDefault('level_' . $i, '');
            if (trim((string) ($criterion['description'] ?? '')) !== '') {
                $mform->addElement('static', 'leveldesc_' . $i, '', s($criterion['description']));
            }
        }

        $mform->addElement(
            'textarea',
            'ratercomment',
            get_string('calibration_comment', 'mod_presenterai'),
            ['rows' => 3, 'cols' => 60]
        );
        $mform->setType('ratercomment', PARAM_TEXT);

        $this->add_action_buttons(true, get_string('calibration_savemarks', 'mod_presenterai'));
    }

    /**
     * A chosen level must be a whole number from 1 to the criterion's maximum, and at least one
     * criterion must have one: a save with nothing scored would count as having scored the sample.
     *
     * @param array $data The submitted values.
     * @param array $files Unused.
     * @return array Element name => error.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $chosen = false;
        foreach ($this->criteria() as $i => $criterion) {
            $value = trim((string) ($data['level_' . $i] ?? ''));
            if ($value === '') {
                continue;
            }
            $chosen = true;
            $max = max(1, (int) ($criterion['max_score'] ?? 0));
            if (!ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
                $errors['level_' . $i] = get_string('calibration_levelinvalid', 'mod_presenterai');
            }
        }
        if (!$chosen && !empty($this->criteria())) {
            $errors['level_0'] = get_string('calibration_levelrequired', 'mod_presenterai');
        }
        return $errors;
    }

    /**
     * Prefill the form from a saved mark.
     *
     * @param array $levels Normalised criterion name => level.
     * @param string $comment The saved comment.
     * @return void
     */
    public function set_mark(array $levels, string $comment): void {
        $defaults = ['ratercomment' => $comment];
        foreach ($this->criteria() as $i => $criterion) {
            $key = rubric_manager::normalise_name((string) $criterion['name']);
            if (isset($levels[$key]) && is_numeric($levels[$key])) {
                $defaults['level_' . $i] = (string) (int) $levels[$key];
            }
        }
        $this->set_data($defaults);
    }

    /**
     * The submitted levels, by normalised criterion name, leaving out those not scored.
     *
     * @return int[] normalised name => level; empty when nothing valid was submitted.
     */
    public function get_levels(): array {
        $data = $this->get_data();
        if (!$data) {
            return [];
        }
        $out = [];
        foreach ($this->criteria() as $i => $criterion) {
            $field = 'level_' . $i;
            $value = trim((string) ($data->$field ?? ''));
            if ($value === '' || !ctype_digit($value)) {
                continue;
            }
            $out[rubric_manager::normalise_name((string) $criterion['name'])] = (int) $value;
        }
        return $out;
    }

    /**
     * The submitted comment.
     *
     * @return string '' when there is none.
     */
    public function get_comment(): string {
        $data = $this->get_data();
        return $data ? trim((string) ($data->ratercomment ?? '')) : '';
    }

    /**
     * The calibratable criteria, indexed from 0.
     *
     * @return array[]
     */
    private function criteria(): array {
        return array_values($this->_customdata['criteria'] ?? []);
    }
}
