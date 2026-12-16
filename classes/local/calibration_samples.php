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

namespace mod_presenterai\local;

use mod_presenterai\local\ai\ai_exception;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;

/**
 * Calibration samples: speeches an instructor scores to compare against the AI.
 *
 * A sample is scored by scorer::model_criteria(), the same path as an attempt, but it never
 * touches a learner's score row and never applies the active calibration.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calibration_samples {
    /** @var string A sample the AI wrote. */
    public const KIND_GENERATED = 'generated';

    /** @var string A sample taken from a real attempt. */
    public const KIND_ATTEMPT = 'attempt';

    /** @var int The most generated samples an activity can hold at once. */
    public const MAX_GENERATED = 20;

    /** @var int How many generated samples are asked for by default. */
    public const DEFAULT_GENERATED = 8;

    /** @var string The sample's text is still being written. */
    public const STATUS_GENERATING = 'generating';

    /** @var string Waiting for the scoring model. */
    public const STATUS_PENDING = 'pending';

    /** @var string The AI's scores are stored. */
    public const STATUS_SCORED = 'scored';

    /** @var string Scoring failed. */
    public const STATUS_FAILED = 'failed';

    /**
     * Add empty generated samples that a later step fills in.
     *
     * @param int $presenteraiid The activity.
     * @param int $count How many.
     * @param int $userid The instructor asking.
     * @return int[] The new sample ids, in order, with status 'generating'.
     */
    public static function add_generated_placeholders(int $presenteraiid, int $count, int $userid): array {
        global $DB;

        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int) $DB->insert_record('presenterai_calsample', (object) [
                'presenteraiid' => $presenteraiid,
                'kind' => self::KIND_GENERATED,
                'recordingid' => null,
                'transcript' => null,
                'durationseconds' => 0,
                'aiscores' => null,
                'aistatus' => self::STATUS_GENERATING,
                'airoute' => '',
                'aimodel' => '',
                'createdby' => $userid,
                'timecreated' => time(),
            ]);
        }
        return $ids;
    }

    /**
     * Take a real attempt as a sample, and queue its scoring.
     *
     * @param \stdClass $instance The presenterai row.
     * @param int $recordingid The attempt.
     * @param int $userid The instructor asking.
     * @return int The sample id.
     * @throws \invalid_parameter_exception When the attempt isn't this activity's, has no transcript, or is already a sample.
     */
    public static function add_attempt(\stdClass $instance, int $recordingid, int $userid): int {
        global $DB;

        $rec = $DB->get_record('presenterai_recording', ['id' => $recordingid]);
        if (!$rec || (int) $rec->presenteraiid !== (int) $instance->id) {
            throw new \invalid_parameter_exception('The recording is not one of this activity\'s.');
        }
        if (trim((string) $rec->transcript) === '') {
            throw new \invalid_parameter_exception('The recording has no transcript.');
        }
        if ($DB->record_exists('presenterai_calsample', ['presenteraiid' => $instance->id, 'recordingid' => $recordingid])) {
            throw new \invalid_parameter_exception('The recording is already a sample.');
        }
        $id = (int) $DB->insert_record('presenterai_calsample', (object) [
            'presenteraiid' => (int) $instance->id,
            'kind' => self::KIND_ATTEMPT,
            'recordingid' => $recordingid,
            'transcript' => null,
            'durationseconds' => (int) $rec->durationseconds,
            'aiscores' => null,
            'aistatus' => self::STATUS_PENDING,
            'airoute' => '',
            'aimodel' => '',
            'createdby' => $userid,
            'timecreated' => time(),
        ]);
        self::queue_scoring($id);
        return $id;
    }

    /**
     * The activity's samples, by id.
     *
     * @param int $presenteraiid The activity.
     * @return \stdClass[] Sample rows keyed by id, each with 'usable': false when an attempt sample's
     *     recording is gone or has no transcript.
     */
    public static function list(int $presenteraiid): array {
        global $DB;

        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $presenteraiid], 'id ASC');
        $recids = [];
        foreach ($samples as $sample) {
            if ($sample->kind === self::KIND_ATTEMPT && !empty($sample->recordingid)) {
                $recids[] = (int) $sample->recordingid;
            }
        }
        $texts = [];
        if (!empty($recids)) {
            $texts = $DB->get_records_list('presenterai_recording', 'id', $recids, '', 'id, transcript');
        }
        foreach ($samples as $sample) {
            $sample->usable = true;
            if ($sample->kind === self::KIND_ATTEMPT) {
                $sample->usable = isset($texts[$sample->recordingid])
                    && trim((string) $texts[$sample->recordingid]->transcript) !== '';
            }
        }
        return $samples;
    }

    /**
     * The sample's transcript: its own for a generated one, the attempt's for an attempt.
     *
     * @param \stdClass $sample The sample row.
     * @return string '' when the attempt is gone.
     */
    public static function transcript(\stdClass $sample): string {
        global $DB;

        if ($sample->kind !== self::KIND_ATTEMPT) {
            return (string) $sample->transcript;
        }
        $text = $DB->get_field('presenterai_recording', 'transcript', ['id' => (int) $sample->recordingid]);
        return $text === false ? '' : (string) $text;
    }

    /**
     * Save one instructor's scores for a sample, replacing their earlier ones.
     *
     * @param int $presenteraiid The activity the caller is working in.
     * @param int $sampleid The sample.
     * @param int $userid The instructor.
     * @param array $scores Normalised criterion name => level. Names that can't be calibrated, and
     *     levels outside 1 to the criterion's maximum, are dropped.
     * @param string $comment An optional note.
     * @return void
     * @throws \invalid_parameter_exception When the sample is not this activity's.
     */
    public static function save_mark(int $presenteraiid, int $sampleid, int $userid, array $scores, string $comment): void {
        global $DB;

        $sample = self::owned($presenteraiid, $sampleid);
        $instance = $DB->get_record('presenterai', ['id' => $sample->presenteraiid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('presenterai', $instance->id, 0, false, MUST_EXIST);
        $ctx = \context_module::instance($cm->id);
        $eligible = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);

        $kept = [];
        foreach ($scores as $name => $level) {
            $name = (string) $name;
            if (!isset($eligible[$name]) || !is_numeric($level) || (int) $level != $level) {
                continue;
            }
            $level = (int) $level;
            if ($level < 1 || $level > max(1, (int) ($eligible[$name]['max_score'] ?? 0))) {
                continue;
            }
            $kept[$name] = $level;
        }

        $row = $DB->get_record('presenterai_calmark', ['sampleid' => $sampleid, 'userid' => $userid]);
        if ($row) {
            $row->scores = json_encode($kept);
            $row->comment = $comment === '' ? null : $comment;
            $row->timemodified = time();
            $DB->update_record('presenterai_calmark', $row);
            return;
        }
        $DB->insert_record('presenterai_calmark', (object) [
            'sampleid' => $sampleid,
            'userid' => $userid,
            'scores' => json_encode($kept),
            'comment' => $comment === '' ? null : $comment,
            'timemodified' => time(),
        ]);
    }

    /**
     * The instructors' marks for some samples.
     *
     * @param int[] $sampleids The samples.
     * @return array sample id => list of mark rows, each with 'levels' decoded to name => level.
     */
    public static function marks(array $sampleids): array {
        global $DB;

        $out = [];
        if (empty($sampleids)) {
            return $out;
        }
        $rows = $DB->get_records_list('presenterai_calmark', 'sampleid', array_values($sampleids), 'id ASC');
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->scores, true);
            $row->levels = is_array($decoded) ? $decoded : [];
            $out[(int) $row->sampleid][] = $row;
        }
        return $out;
    }

    /**
     * Delete a sample and its marks.
     *
     * @param int $presenteraiid The activity the caller is working in.
     * @param int $sampleid The sample.
     * @return void
     * @throws \invalid_parameter_exception When the sample is not this activity's.
     */
    public static function delete(int $presenteraiid, int $sampleid): void {
        global $DB;

        self::owned($presenteraiid, $sampleid);
        $DB->delete_records('presenterai_calmark', ['sampleid' => $sampleid]);
        $DB->delete_records('presenterai_calsample', ['id' => $sampleid]);
    }

    /**
     * Delete the attempt samples that point at these recordings, and the marks on those samples.
     *
     * Every path that removes a learner's recording, or their right to it, comes through here, so no
     * sample is left holding a learner's words or the AI's scores of their speech.
     *
     * @param int[] $recordingids The recordings.
     * @return void
     */
    public static function delete_for_recordings(array $recordingids): void {
        global $DB;

        $recordingids = array_values(array_filter(array_map('intval', $recordingids)));
        if (empty($recordingids)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($recordingids, SQL_PARAMS_NAMED, 'calrec');
        $sampleids = $DB->get_fieldset_select('presenterai_calsample', 'id', "recordingid {$insql}", $params);
        self::delete_by_ids($sampleids);
    }

    /**
     * Delete every attempt sample of an activity, with its marks. Generated samples stay.
     *
     * @param int $presenteraiid The activity.
     * @return void
     */
    public static function delete_attempt_samples(int $presenteraiid): void {
        global $DB;

        self::delete_by_ids($DB->get_fieldset_select(
            'presenterai_calsample',
            'id',
            'presenteraiid = :id AND kind = :kind',
            ['id' => $presenteraiid, 'kind' => self::KIND_ATTEMPT]
        ));
    }

    /**
     * Delete samples by id, marks first.
     *
     * @param int[] $sampleids The sample ids.
     * @return void
     */
    private static function delete_by_ids(array $sampleids): void {
        global $DB;

        foreach (array_chunk($sampleids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'calsid');
            $DB->delete_records_select('presenterai_calmark', "sampleid {$insql}", $params);
            $DB->delete_records_select('presenterai_calsample', "id {$insql}", $params);
        }
    }

    /**
     * Queue scoring for a sample.
     *
     * @param int $sampleid The sample.
     * @param int $runat When to run, a timestamp; 0 for as soon as possible.
     * @param int $deferrals How many times a rate limit has already deferred this sample.
     * @return void
     */
    public static function queue_scoring(int $sampleid, int $runat = 0, int $deferrals = 0): void {
        \mod_presenterai\task\score_calibration_sample::queue($sampleid, $runat, $deferrals);
    }

    /**
     * Score every usable sample again, for example after the rubric or the model changed.
     *
     * Samples still being written are left alone: they have no text to score yet.
     *
     * @param int $presenteraiid The activity.
     * @return int How many samples were queued.
     */
    public static function rescore_all(int $presenteraiid): int {
        global $DB;

        $count = 0;
        foreach (self::list($presenteraiid) as $sample) {
            if (!$sample->usable || $sample->aistatus === self::STATUS_GENERATING) {
                continue;
            }
            $DB->set_field('presenterai_calsample', 'aistatus', self::STATUS_PENDING, ['id' => $sample->id]);
            self::queue_scoring((int) $sample->id);
            $count++;
        }
        return $count;
    }

    /**
     * Score one sample with the production scoring path and store the AI's criteria on it.
     *
     * Quiet when the sample, its activity or its module is gone. It never writes a score row and
     * never applies the active calibration.
     *
     * @param int $sampleid The sample.
     * @param bool $mayretry Whether a transient failure is thrown for the task to retry; false fails the sample.
     * @param int $deferrals How many times a rate limit has already deferred this sample.
     * @return void
     * @throws ai_exception A transient failure while retries remain.
     */
    public static function score(int $sampleid, bool $mayretry = true, int $deferrals = 0): void {
        global $DB;

        $sample = $DB->get_record('presenterai_calsample', ['id' => $sampleid]);
        if (!$sample || $sample->aistatus !== self::STATUS_PENDING) {
            return;
        }
        $instance = $DB->get_record('presenterai', ['id' => $sample->presenteraiid]);
        $cm = $instance ? get_coursemodule_from_instance('presenterai', $instance->id) : false;
        if (!$instance || !$cm) {
            return;
        }
        $ctx = \context_module::instance($cm->id);

        if (
            !has_capability('mod/presenterai:useai', $ctx, (int) $sample->createdby)
            || !route_resolver::ai_ready()
            || !calibration::available()
        ) {
            self::set_status($sample, self::STATUS_FAILED);
            return;
        }

        $rec = null;
        if ($sample->kind === self::KIND_ATTEMPT) {
            $rec = $DB->get_record('presenterai_recording', ['id' => (int) $sample->recordingid]);
        }
        $transcript = self::transcript($sample);
        if (($sample->kind === self::KIND_ATTEMPT && !$rec) || trim($transcript) === '') {
            self::set_status($sample, self::STATUS_FAILED);
            return;
        }

        try {
            if (\core_text::strlen($transcript) < scorer::MIN_TRANSCRIPT_CHARS) {
                throw new ai_exception('bad_response', false, 'The transcript is too short to score.');
            }
            $prompted = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
            if (empty($prompted)) {
                throw new ai_exception('bad_response', false, 'No criterion left to score.');
            }
            $result = scorer::model_criteria([
                'instance' => $instance,
                'ctx' => $ctx,
                'prompted' => $prompted,
                'transcript' => $transcript,
                'prompt' => [
                    'topictitle' => $rec ? scorer::topic_title($rec) : '',
                    'durationseconds' => (int) $sample->durationseconds,
                    'slides' => '',
                    'visualblock' => '',
                    'wantsummary' => false,
                    'previous' => null,
                ],
                'userid' => (int) $sample->createdby,
                'recordingid' => $rec ? (int) $rec->id : 0,
                'bucket' => 'calscore',
                'bucketmax' => rate_limiter::CALSCORE_MAX,
                'bucketwindow' => rate_limiter::CALSCORE_WINDOW,
            ]);
            $criteria = $result['criteria'];
            if ($rec) {
                $criteria = audio_criteria::apply(
                    $criteria,
                    $prompted,
                    $rec,
                    $instance,
                    $transcript,
                    (int) $sample->createdby
                );
            }
            $model = calibration::current_model();
            $DB->update_record('presenterai_calsample', (object) [
                'id' => $sample->id,
                'aiscores' => json_encode(array_values($criteria)),
                'airoute' => $model['route'],
                'aimodel' => $model['model'],
                'aistatus' => self::STATUS_SCORED,
            ]);
        } catch (ai_exception $e) {
            if ($e->reason === ai_exception::RATE_LIMITED && $deferrals < scorer::MAX_DEFERRALS) {
                // The running task's own row would suppress an identical one, so the deferral count
                // goes into the new task's data, and it caps how often this repeats.
                self::queue_scoring($sampleid, time() + max(60, (int) $e->retryafter), $deferrals + 1);
                mtrace('PresenterAI calibration: sample ' . $sampleid . ' is rate limited; queued again.');
                return;
            }
            if ($e->reason !== ai_exception::RATE_LIMITED && $mayretry && $e->transient) {
                throw $e;
            }
            $reason = clean_param($e->reason, PARAM_ALPHANUMEXT);
            mtrace('PresenterAI calibration: sample ' . $sampleid . ' failed (' . $reason . ').');
            self::set_status($sample, self::STATUS_FAILED);
        } catch (\Throwable $e) {
            $parts = explode('\\', get_class($e));
            $reason = clean_param((string) end($parts), PARAM_ALPHANUMEXT);
            mtrace('PresenterAI calibration: sample ' . $sampleid . ' failed (' . $reason . ').');
            self::set_status($sample, self::STATUS_FAILED);
        }
    }

    /**
     * The attempts this user may take as samples: this activity's, scored, with a transcript, not yet
     * a sample, and made by a learner the user sees in the active group.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user.
     * @param int $groupid The active group, 0 for all.
     * @return \stdClass[] Recording rows (id, userid, attemptnumber, timecreated) keyed by id, newest first;
     *     empty without mod/presenterai:viewallattempts.
     */
    public static function pickable_attempts(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $groupid
    ): array {
        global $DB;

        if (!has_capability('mod/presenterai:viewallattempts', $ctx, $userid)) {
            return [];
        }
        $learners = access::visible_learner_ids($cm, $ctx, $groupid);
        if (empty($learners)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($learners, SQL_PARAMS_NAMED, 'u');
        $params['p'] = (int) $instance->id;
        $params['ps'] = (int) $instance->id;
        $notempty = $DB->sql_isnotempty('presenterai_recording', 'r.transcript', true, true);
        $sql = "SELECT r.id, r.userid, r.attemptnumber, r.timecreated
                  FROM {presenterai_recording} r
                 WHERE r.presenteraiid = :p
                   AND r.userid $insql
                   AND r.transcript IS NOT NULL AND $notempty
                   AND EXISTS (SELECT 1 FROM {presenterai_score} s WHERE s.recordingid = r.id)
                   AND NOT EXISTS (
                       SELECT 1 FROM {presenterai_calsample} c WHERE c.presenteraiid = :ps AND c.recordingid = r.id
                   )
              ORDER BY r.timecreated DESC, r.id DESC";
        $out = [];
        foreach ($DB->get_records_sql($sql, $params) as $rec) {
            $out[(int) $rec->id] = $rec;
        }
        return $out;
    }

    /**
     * A counted sentence, with its own string for exactly one.
     *
     * @param string $key The string for many; key . '_one' is the one for one.
     * @param int $count The count.
     * @return string
     */
    public static function counted(string $key, int $count): string {
        return get_string($count === 1 ? $key . '_one' : $key, 'mod_presenterai', $count);
    }

    /**
     * The sample, once it's known to belong to the activity.
     *
     * @param int $presenteraiid The activity.
     * @param int $sampleid The sample.
     * @return \stdClass The sample row.
     * @throws \invalid_parameter_exception When there is no such sample in that activity.
     */
    private static function owned(int $presenteraiid, int $sampleid): \stdClass {
        global $DB;

        $sample = $DB->get_record('presenterai_calsample', ['id' => $sampleid, 'presenteraiid' => $presenteraiid]);
        if (!$sample) {
            throw new \invalid_parameter_exception('The sample is not one of this activity\'s.');
        }
        return $sample;
    }

    /**
     * Set a sample's status.
     *
     * @param \stdClass $sample The sample row.
     * @param string $status The new status.
     * @return void
     */
    private static function set_status(\stdClass $sample, string $status): void {
        global $DB;

        $DB->set_field('presenterai_calsample', 'aistatus', $status, ['id' => $sample->id]);
    }
}
