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
 * Backup structure step for mod_presenterai.
 *
 * @package    mod_presenterai
 * @category   backup
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * The structure of presenterai.xml: the instance, its topics and rubrics, and with user data its attempts.
 *
 * Configuration (the instance, its topics, the rubrics defined in its own
 * context) is always backed up. Learner work (recordings and the scores on
 * them) is backed up only when the backup includes user data, and never an
 * attempt still uploading, which has no finished media and whose page cannot
 * come back to it on another course.
 *
 * Media follows plan section 4.7. On the File API the recording, deck,
 * frame sheet and audio track are annotated, so the bytes travel inside the .mbz. On S3 only
 * the rows travel, carrying their keys, because the bytes are in a bucket the
 * backup cannot reach; the restore keeps the keys on the same site and drops
 * them elsewhere. No S3 setting, credential or other secret is ever written
 * here, and neither are clienttoken and uploadid, which belong to a page that
 * no longer exists.
 *
 * Calibration: the active calibration and the generated samples are backed up whatever the userinfo setting
 * says, with no user id. Attempt samples (they read a learner's transcript) and every mark (a rater's
 * data) only travel with user data.
 *
 * presenterai_gatelog is never backed up. It holds text the visual feedback
 * gate refused to show a learner, kept seven days for staff to tune the gate,
 * and a copy in a backup file would outlive that clock indefinitely.
 *
 * @package    mod_presenterai
 * @category   backup
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_presenterai_activity_structure_step extends backup_activity_structure_step {
    /**
     * Define the tree, its sources and its file annotations.
     *
     * @return backup_nested_element The root element wrapped in the standard activity structure.
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        // Every presenterai column except id (the element's attribute) and
        // course (the restore target supplies it).
        $presenterai = new backup_nested_element('presenterai', ['id'], [
            'name', 'intro', 'introformat', 'ptype', 'mode', 'minseconds', 'maxseconds',
            'maxattempts', 'storedattempts', 'rubricid', 'speakinglevel', 'preset', 'sources', 'minsources',
            'scoringguidance', 'slidesenabled', 'slidevision', 'videovision', 'visualscored', 'allowvisualoptout',
            'reviewbeforerelease', 'retentiondays', 'grade',
            'gradingmethod',
            'completionsubmit', 'completionminscore', 'legacyassignid', 'timecreated', 'timemodified',
        ]);

        $topics = new backup_nested_element('topics');
        $topic = new backup_nested_element('topic', ['id'], [
            'title', 'instructions', 'instructionsformat', 'sortorder', 'legacytopicid',
            'timecreated', 'timemodified',
        ]);

        $rubrics = new backup_nested_element('rubrics');
        $rubric = new backup_nested_element('rubric', ['id'], [
            'type', 'title', 'criteria', 'active', 'legacyrubricid', 'timecreated', 'timemodified',
        ]);

        // Every recording column except id, presenteraiid (the parent), the two
        // that belong to an upload page (clienttoken and uploadid), and the raw
        // body language note (visualevidence and visualevidenceat). The note is
        // kept for staff on the visualdatadays clock (D5), and a copy in a
        // backup file would outlive that clock indefinitely, as the gate log
        // would.
        $recordings = new backup_nested_element('recordings');
        $recording = new backup_nested_element('recording', ['id'], [
            'userid', 'topicid', 'attemptnumber', 'mode', 'backend', 'storagekey', 'deckkey', 'frameskey', 'audiokey', 'audiobytes',
            'slidetimeline', 'visualoptout', 'durationseconds', 'sizebytes', 'status',
            'transcript', 'scoreid', 'expiresat', 'mediadeletedat', 'mediagonereason', 'deletewarnedat',
            'legacyrecid', 'legacyscoreid', 'timecreated', 'timemodified',
        ]);

        // Every score column except id and recordingid (the parent).
        $scores = new backup_nested_element('scores');
        $score = new backup_nested_element('score', ['id'], [
            'userid', 'rubricid', 'origin', 'scores', 'rawsum', 'rawmax', 'overallpct', 'scoreprovenance',
            'feedback', 'tips', 'visualsummary', 'visualstatus', 'released', 'legacymeanscore', 'legacymeta', 'graderid',
            'timecreated',
        ]);

        // The applied calibration (the active row only) and the samples it was measured on. Generated samples
        // and the calibration are course material and always travel; attempt samples and every mark come from
        // people, so they travel only with user data. None of the user ids does without it.
        $calibrations = new backup_nested_element('calibrations');
        $calibration = new backup_nested_element('calibration', ['id'], [
            'rubricid', 'rubrichash', 'route', 'model', 'mapping', 'stats', 'active', 'appliedby', 'timeapplied',
        ]);
        $calsamples = new backup_nested_element('calsamples');
        $calsample = new backup_nested_element('calsample', ['id'], [
            'kind', 'recordingid', 'transcript', 'durationseconds', 'aiscores', 'aistatus', 'airoute', 'aimodel',
            'rubrichash', 'audiomodel', 'visualkey', 'createdby', 'timecreated',
        ]);
        $calmarks = new backup_nested_element('calmarks');
        $calmark = new backup_nested_element('calmark', ['id'], ['sampleid', 'userid', 'scores', 'ratercomment', 'timemodified']);

        $presenterai->add_child($topics);
        $topics->add_child($topic);
        $presenterai->add_child($rubrics);
        $rubrics->add_child($rubric);
        $presenterai->add_child($recordings);
        $recordings->add_child($recording);
        $recording->add_child($scores);
        $scores->add_child($score);
        // After the recordings, so an attempt sample finds its recording's new id on restore.
        $presenterai->add_child($calibrations);
        $calibrations->add_child($calibration);
        $presenterai->add_child($calsamples);
        $calsamples->add_child($calsample);
        if ($userinfo) {
            // Without user data there is no calmarks element at all, not even an empty one.
            $calsample->add_child($calmarks);
            $calmarks->add_child($calmark);
        }

        $presenterai->set_source_table('presenterai', ['id' => backup::VAR_ACTIVITYID]);
        // Topics are the teacher's configuration, not user data, so they are
        // backed up whatever the userinfo setting says.
        $topic->set_source_table(
            'presenterai_topic',
            ['presenteraiid' => backup::VAR_PARENTID],
            'sortorder ASC, id ASC'
        );
        // So are the rubrics defined in this activity's own context. A rubric
        // in a course or category context belongs to that context's backup.
        $rubric->set_source_sql(
            'SELECT * FROM {presenterai_rubric} WHERE contextid = ? ORDER BY id',
            [backup::VAR_CONTEXTID]
        );

        if ($userinfo) {
            $recording->set_source_sql(
                "SELECT * FROM {presenterai_recording} WHERE presenteraiid = ? AND status <> 'uploading' ORDER BY id",
                [backup::VAR_PARENTID]
            );
            $score->set_source_table('presenterai_score', ['recordingid' => backup::VAR_PARENTID], 'id ASC');
        }

        if ($userinfo) {
            $calibration->set_source_sql(
                'SELECT * FROM {presenterai_calibration} WHERE presenteraiid = ? AND active = 1 ORDER BY id',
                [backup::VAR_PARENTID]
            );
            $calsample->set_source_sql(
                'SELECT * FROM {presenterai_calsample} WHERE presenteraiid = ? ORDER BY id',
                [backup::VAR_PARENTID]
            );
            $calmark->set_source_table('presenterai_calmark', ['sampleid' => backup::VAR_PARENTID], 'id ASC');
            $calibration->annotate_ids('user', 'appliedby');
            $calsample->annotate_ids('user', 'createdby');
            $calsample->annotate_ids('presenterai_recording', 'recordingid');
            $calmark->annotate_ids('user', 'userid');
        } else {
            // No user ids, and no sample taken from an attempt.
            $calibration->set_source_sql(
                'SELECT id, rubricid, rubrichash, route, model, mapping, stats, active, 0 AS appliedby, timeapplied
                   FROM {presenterai_calibration} WHERE presenteraiid = ? AND active = 1 ORDER BY id',
                [backup::VAR_PARENTID]
            );
            $calsample->set_source_sql(
                "SELECT id, kind, recordingid, transcript, durationseconds, aiscores, aistatus, airoute, aimodel,
                        rubrichash, audiomodel, visualkey, 0 AS createdby, timecreated
                   FROM {presenterai_calsample} WHERE presenteraiid = ? AND kind = 'generated' ORDER BY id",
                [backup::VAR_PARENTID]
            );
        }

        $recording->annotate_ids('user', 'userid');
        $score->annotate_ids('user', 'userid');
        $score->annotate_ids('user', 'graderid');

        $presenterai->annotate_files('mod_presenterai', 'intro', null);
        $topic->annotate_files('mod_presenterai', 'topicfile', 'id');
        // On the File API these carry the bytes; on S3 the areas are empty and
        // the keys in the rows are all there is.
        $recording->annotate_files('mod_presenterai', 'recording', 'id');
        $recording->annotate_files('mod_presenterai', 'deck', 'id');
        $recording->annotate_files('mod_presenterai', 'frames', 'id');
        $recording->annotate_files('mod_presenterai', 'audio', 'id');

        return $this->prepare_activity_structure($presenterai);
    }
}
