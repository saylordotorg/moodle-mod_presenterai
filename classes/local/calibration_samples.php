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
use mod_presenterai\local\vision\visual_pipeline;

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

    /** @var int The most generated samples one run asks for. */
    public const MAX_GENERATED = 20;

    /** @var int How many generated samples are asked for by default. */
    public const DEFAULT_GENERATED = 8;

    /** @var string The sample's text is still being written. */
    public const STATUS_GENERATING = 'generating';

    /** @var string Waiting for the scoring model. */
    public const STATUS_PENDING = 'pending';

    /** @var string The AI's scores are stored. */
    public const STATUS_SCORED = 'scored';

    /** @var string Writing or scoring failed. */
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
        self::queue_scoring($id, $userid);
        return $id;
    }

    /**
     * The activity's samples, by id.
     *
     * @param int $presenteraiid The activity.
     * @return \stdClass[] Sample rows keyed by id, each with 'usable': false when an attempt sample's
     *     recording is gone or has no transcript; and 'hasframes': true for an attempt sample whose recording
     *     exists and has still frames to judge the visual criteria from (has_frames()).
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
        $recs = [];
        if (!empty($recids)) {
            $recs = $DB->get_records_list(
                'presenterai_recording',
                'id',
                $recids,
                '',
                'id, transcript, mode, frameskey, visualoptout'
            );
        }
        foreach ($samples as $sample) {
            $sample->usable = true;
            $sample->hasframes = false;
            if ($sample->kind === self::KIND_ATTEMPT) {
                $rec = $recs[$sample->recordingid] ?? null;
                $sample->usable = $rec !== null && trim((string) $rec->transcript) !== '';
                $sample->hasframes = self::has_frames($rec);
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
     * @param array $scores Normalised criterion name => level. Names that can't be calibrated, a criterion
     *     judged from video on a sample without still frames, and levels outside 1 to the criterion's
     *     maximum, are dropped.
     * @param string $comment An optional note, stored as ratercomment.
     * @return void
     * @throws \invalid_parameter_exception When the sample is not this activity's.
     */
    public static function save_mark(int $presenteraiid, int $sampleid, int $userid, array $scores, string $comment): void {
        global $DB;

        $sample = self::owned($presenteraiid, $sampleid);
        $instance = $DB->get_record('presenterai', ['id' => $sample->presenteraiid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('presenterai', $instance->id, 0, false, MUST_EXIST);
        $ctx = \context_module::instance($cm->id);
        $eligible = self::markable_criteria(
            calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance),
            $sample
        );

        $kept = self::valid_levels($scores, $eligible);

        $row = $DB->get_record('presenterai_calmark', ['sampleid' => $sampleid, 'userid' => $userid]);
        if ($row) {
            $row->scores = json_encode($kept);
            $row->ratercomment = $comment === '' ? null : $comment;
            $row->timemodified = time();
            $DB->update_record('presenterai_calmark', $row);
            return;
        }
        $DB->insert_record('presenterai_calmark', (object) [
            'sampleid' => $sampleid,
            'userid' => $userid,
            'scores' => json_encode($kept),
            'ratercomment' => $comment === '' ? null : $comment,
            'timemodified' => time(),
        ]);
    }

    /**
     * The eligible criteria a rater may score on this sample: all of them, less the criteria judged from
     * video when the sample has no still frames (has_frames()).
     *
     * @param array $eligible normalised name => eligible criterion, as calibration::eligible() returns.
     * @param \stdClass $sample The sample row.
     * @return array normalised name => criterion, in the same order.
     */
    public static function markable_criteria(array $eligible, \stdClass $sample): array {
        global $DB;

        $hasframes = $sample->hasframes ?? null;
        if ($hasframes === null) {
            $rec = null;
            if ((string) $sample->kind === self::KIND_ATTEMPT && !empty($sample->recordingid)) {
                $rec = $DB->get_record(
                    'presenterai_recording',
                    ['id' => (int) $sample->recordingid],
                    'id, mode, frameskey, visualoptout'
                ) ?: null;
            }
            $hasframes = self::has_frames($rec);
        }
        if ($hasframes) {
            return $eligible;
        }
        return array_filter($eligible, fn(array $criterion): bool => empty($criterion['visual']));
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
     * Whether a value is a whole level from 1 to the maximum.
     *
     * @param mixed $value The value.
     * @param int $max The criterion's top level.
     * @return bool
     */
    public static function is_level(mixed $value, int $max): bool {
        return is_numeric($value) && (int) $value == $value && $value >= 1 && $value <= $max;
    }

    /**
     * The levels in a mark that count: whole numbers from 1 to the maximum, for criteria eligible now.
     *
     * The one rule for "this rater scored this criterion on this sample": the comparison counts these
     * levels, the page shows the AI's level for exactly these criteria, and a mark with none of them
     * doesn't count as having scored the sample.
     *
     * @param array $levels Normalised criterion name => level, as a mark stores them.
     * @param array $eligible normalised name => eligible criterion, as calibration::eligible() returns.
     * @return int[] normalised name => level.
     */
    public static function valid_levels(array $levels, array $eligible): array {
        $out = [];
        foreach ($levels as $name => $level) {
            $name = (string) $name;
            if (isset($eligible[$name]) && self::is_level($level, max(1, (int) ($eligible[$name]['max_score'] ?? 0)))) {
                $out[$name] = (int) $level;
            }
        }
        return $out;
    }

    /**
     * How many raters have a level that counts on a sample.
     *
     * @param int $sampleid The sample.
     * @param array $eligible normalised name => eligible criterion.
     * @return int
     */
    public static function rater_count(int $sampleid, array $eligible): int {
        $count = 0;
        foreach (self::marks([$sampleid])[$sampleid] ?? [] as $mark) {
            if (self::valid_levels($mark->levels, $eligible) !== []) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Whether a scored sample was scored under the current scoring prompt and model.
     *
     * A sample scored before the rubric, the activity's scoring settings or the model changed is stale.
     * A sample with no hash (scored before hashes were kept) is stale too. So is an attempt sample with
     * a score that came from the audio, when the audio model that scored it isn't the one now or wasn't
     * recorded. A sample with no audio-based score doesn't depend on the audio model. A sample with still
     * frames ('hasframes', from list()) is stale while a visual criterion is eligible and the visual key it
     * was scored under isn't the one now: a visual criterion was added or changed, or the vision model
     * changed. A sample without frames never goes stale for a visual reason.
     *
     * @param \stdClass $sample The sample row, as list() returns it.
     * @param string[] $model calibration::current_model().
     * @param string $hash calibration::rubric_hash() now.
     * @param string $audio calibration::audio_model_key() of the audio model now; '' when audio scoring is off.
     * @param string $visual calibration::visual_key() now; '' when no visual criterion is eligible or there is
     *     no vision model.
     * @return bool
     */
    public static function is_current(\stdClass $sample, array $model, string $hash, string $audio, string $visual): bool {
        if (self::audio_scored($sample) && ($audio === '' || (string) ($sample->audiomodel ?? '') !== $audio)) {
            return false;
        }
        if (!empty($sample->hasframes) && $visual !== '' && (string) ($sample->visualkey ?? '') !== $visual) {
            return false;
        }
        return (string) $sample->airoute === $model['route']
            && (string) $sample->aimodel === $model['model']
            && !empty($sample->rubrichash)
            && hash_equals((string) $sample->rubrichash, $hash);
    }

    /**
     * Whether a sample holds a score that came from the audio: an attempt sample with an entry whose basis
     * is audio_criteria::BASIS_AUDIO. A generated sample has no audio, whatever its entries say.
     *
     * @param \stdClass $sample The sample row.
     * @return bool
     */
    public static function audio_scored(\stdClass $sample): bool {
        if ((string) $sample->kind !== self::KIND_ATTEMPT) {
            return false;
        }
        $entries = json_decode((string) ($sample->aiscores ?? ''), true);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['basis'] ?? null) === audio_criteria::BASIS_AUDIO) {
                return true;
            }
        }
        return false;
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
     * @param int $userid The user whose action queued it, whom the scoring runs as; 0 for the sample's creator.
     * @param int $runat When to run, a timestamp; 0 for as soon as possible.
     * @param int $deferrals How many times a rate limit has already deferred this sample.
     * @return void
     */
    public static function queue_scoring(int $sampleid, int $userid = 0, int $runat = 0, int $deferrals = 0): void {
        \mod_presenterai\task\score_calibration_sample::queue($sampleid, $userid, $runat, $deferrals);
    }

    /**
     * The samples "Score the samples again" would queue.
     *
     * A usable sample that is scored but stale (is_current()), or that failed and has text to score. Not a
     * sample scored under the current rubric and model (and audio model, for its audio-based scores), one
     * still being written or waiting for its task,
     * a real attempt whose recording or transcript is gone, or a written sample that failed before it had
     * any text (it can only be deleted).
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return int[] Sample ids.
     */
    public static function rescorable(\stdClass $instance, \context $ctx): array {
        $model = calibration::current_model();
        $eligible = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
        $hash = calibration::rubric_hash($eligible, $instance);
        $audio = calibration::audio_model_key(calibration::current_audio_model());
        $visual = calibration::visual_key($eligible, $instance);
        $out = [];
        foreach (self::list((int) $instance->id) as $sample) {
            if (!$sample->usable) {
                continue;
            }
            $stale = $sample->aistatus === self::STATUS_SCORED
                && !self::is_current($sample, $model, $hash, $audio, $visual);
            $failed = $sample->aistatus === self::STATUS_FAILED
                && ($sample->kind === self::KIND_ATTEMPT || trim((string) $sample->transcript) !== '');
            if ($stale || $failed) {
                $out[] = (int) $sample->id;
            }
        }
        return $out;
    }

    /**
     * Score the stale and failed samples again (rescorable()), for example after the rubric or the model changed.
     *
     * @param int $presenteraiid The activity.
     * @param int $userid The user asking, whom the scoring runs as.
     * @return int How many samples were queued.
     */
    public static function rescore_all(int $presenteraiid, int $userid): int {
        global $DB;

        $instance = $DB->get_record('presenterai', ['id' => $presenteraiid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('presenterai', $instance->id, 0, false, MUST_EXIST);
        $ids = self::rescorable($instance, \context_module::instance($cm->id));
        foreach ($ids as $id) {
            $DB->set_field('presenterai_calsample', 'aistatus', self::STATUS_PENDING, ['id' => $id]);
            self::queue_scoring($id, $userid);
        }
        return count($ids);
    }

    /**
     * Score one sample with the production scoring path and store the AI's criteria on it.
     *
     * Quiet when the sample, its activity or its module is gone. It never writes a score row and
     * never applies the active calibration. It runs as the acting user: their right to use the AI,
     * their rate limit and their usage row; the sample's creator when no acting user is given or the
     * acting user may not use the AI. It fails only when neither may.
     *
     * @param int $sampleid The sample.
     * @param bool $mayretry Whether a transient failure is thrown for the task to retry; false fails the sample.
     * @param int $deferrals How many times a rate limit has already deferred this sample.
     * @param int $userid The user whose action queued the scoring; 0 for none.
     * @return void
     * @throws ai_exception A transient failure while retries remain.
     */
    public static function score(int $sampleid, bool $mayretry = true, int $deferrals = 0, int $userid = 0): void {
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

        $runas = 0;
        foreach (array_unique(array_filter([$userid, (int) $sample->createdby])) as $candidate) {
            if (has_capability('mod/presenterai:useai', $ctx, $candidate)) {
                $runas = (int) $candidate;
                break;
            }
        }
        if ($runas === 0 || !route_resolver::ai_ready() || !calibration::available()) {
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
            $visual = self::visual_part($prompted, $rec, $instance, $ctx, $runas);
            $prompted = $visual['prompted'];
            if (empty($prompted)) {
                throw new ai_exception('bad_response', false, 'No criterion left to score.');
            }
            $result = scorer::model_criteria([
                'instance' => $instance,
                'ctx' => $ctx,
                'prompted' => $prompted,
                'transcript' => $transcript,
                'prompt' => [
                    'topictitle' => $rec ? scorer::topic_title($rec) : calibration_generator::sample_topic($instance),
                    'durationseconds' => (int) $sample->durationseconds,
                    'slides' => '',
                    'visualblock' => $visual['block'],
                    // As an attempt is scored; the summary is never shown to anyone, so it is dropped.
                    'wantsummary' => $visual['block'] !== '',
                    'previous' => null,
                ],
                'userid' => $runas,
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
                    $runas,
                    (string) ($visual['note'] ?? '')
                );
            }
            $model = calibration::current_model();
            $row = (object) [
                'id' => $sample->id,
                'kind' => $sample->kind,
                'aiscores' => json_encode(array_values($criteria)),
                'airoute' => $model['route'],
                'aimodel' => $model['model'],
                'rubrichash' => calibration::rubric_hash($prompted, $instance),
                'aistatus' => self::STATUS_SCORED,
            ];
            // The audio model, only when the audio actually scored something on this sample.
            $row->audiomodel = self::audio_scored($row)
                ? calibration::audio_model_key(calibration::current_audio_model())
                : null;
            $row->visualkey = $visual['key'];
            unset($row->kind);
            $DB->update_record('presenterai_calsample', $row);
        } catch (ai_exception $e) {
            if ($e->reason === ai_exception::RATE_LIMITED && $deferrals < scorer::MAX_DEFERRALS) {
                // The running task's own row would suppress an identical one, so the deferral count
                // goes into the new task's data, and it caps how often this repeats.
                self::queue_scoring($sampleid, $userid, time() + max(60, (int) $e->retryafter), $deferrals + 1);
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
     * Whether a sample's recording has still frames to judge the visual criteria from: a video recording
     * with a frame sheet that the learner did not opt out of.
     *
     * @param \stdClass|null $rec The attempt's recording row (with mode, frameskey and visualoptout), or null
     *     for a generated sample or a recording that is gone.
     * @return bool
     */
    public static function has_frames(?\stdClass $rec): bool {
        return $rec !== null
            && (string) ($rec->mode ?? 'video') === 'video'
            && !empty($rec->frameskey)
            && empty($rec->visualoptout);
    }

    /**
     * The visual part of scoring a sample: the still frames pass, and what it leaves in the prompt.
     *
     * Runs only for an attempt sample with frames (has_frames()) when a visual criterion is eligible. With
     * usable evidence the visual criteria stay in the prompt with the evidence block, as an attempt is scored;
     * otherwise they are left out. Nothing is stored on the recording (visual_pipeline::calibration_evidence()).
     *
     * @param array $prompted The eligible criteria, normalised name => criterion.
     * @param \stdClass|null $rec The attempt's recording, or null for a generated sample.
     * @param \stdClass $instance The presenterai row.
     * @param \context_module $ctx The activity's context.
     * @param int $runas The user the sample is scored as.
     * @return array ['prompted' => array, 'block' => string, 'key' => ?string, 'note' => string (only with a block)].
     *     'key' is calibration::visual_key() when the pass was tried and answered, null when it wasn't tried.
     *     'note' is the vision note, for the Delivery pass (1.0.1).
     * @throws ai_exception RATE_LIMITED when the user is over the limit; a transient one when the frames could
     *     not be analyzed.
     */
    private static function visual_part(
        array $prompted,
        ?\stdClass $rec,
        \stdClass $instance,
        \context_module $ctx,
        int $runas
    ): array {
        $visual = array_filter($prompted, fn(array $criterion): bool => !empty($criterion['visual']));
        $spoken = array_diff_key($prompted, $visual);
        if (empty($visual) || !self::has_frames($rec)) {
            return ['prompted' => $spoken, 'block' => '', 'key' => null];
        }
        $evidence = visual_pipeline::calibration_evidence($rec, $instance, $ctx, route_resolver::scoring_route(), $runas);
        $state = (string) ($evidence['state'] ?? '');
        if ($state === visual_pipeline::EVIDENCE_UNAVAILABLE) {
            throw new ai_exception('vision_unavailable', true, 'The still frames could not be analyzed.');
        }
        $key = calibration::visual_key($prompted, $instance);
        $block = '';
        if ($state === visual_pipeline::EVIDENCE_OK) {
            $names = array_values(array_map(fn(array $criterion): string => (string) $criterion['name'], $visual));
            $block = visual_pipeline::prompt_block(
                $evidence,
                true,
                visual_pipeline::language_name((int) $rec->userid),
                $names
            );
        }
        if ($block === '') {
            // Unusable frames, or anything else: scored without the visual criteria, as an attempt would be.
            return ['prompted' => $spoken, 'block' => '', 'key' => $key];
        }
        return ['prompted' => $prompted, 'block' => $block, 'key' => $key, 'note' => (string) ($evidence['note'] ?? '')];
    }

    /**
     * The attempts this user may take as samples: this activity's, scored, with a transcript, not yet
     * a sample, and made by a learner the user sees in the active group.
     *
     * "Sees" is the submissions report's rule (access::visible_learner_ids()), applied in SQL: the active,
     * enrolled users who may submit, in the active group, joined to the recordings, so no list of every
     * learner is built however large the course. A viewer in separate groups who is in no group, without
     * moodle/site:accessallgroups, sees nobody.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user.
     * @param int $groupid The active group, 0 for all.
     * @param int $limit The most to return, newest first; 0 for all.
     * @param int[] $onlyids When not empty, only these recordings are considered (to check submitted ids).
     * @return \stdClass[] Recording rows (id, userid, attemptnumber, timecreated) keyed by id, newest first;
     *     empty without mod/presenterai:viewallattempts.
     */
    public static function pickable_attempts(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $groupid,
        int $limit = 0,
        array $onlyids = []
    ): array {
        global $DB;

        if (!has_capability('mod/presenterai:viewallattempts', $ctx, $userid)) {
            return [];
        }
        if (
            $groupid <= 0
            && (int) groups_get_activity_groupmode($cm) === SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $ctx, $userid)
        ) {
            return [];
        }
        [$enrolsql, $params] = get_enrolled_sql($ctx, 'mod/presenterai:submit', max(0, $groupid), true);
        $params['p'] = (int) $instance->id;
        $params['ps'] = (int) $instance->id;
        $idsql = '';
        if (!empty($onlyids)) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_map('intval', $onlyids), SQL_PARAMS_NAMED, 'pick');
            $idsql = "AND r.id {$insql}";
            $params += $inparams;
        }
        $notempty = $DB->sql_isnotempty('presenterai_recording', 'r.transcript', true, true);
        $sql = "SELECT r.id, r.userid, r.attemptnumber, r.timecreated
                  FROM {presenterai_recording} r
                  JOIN ({$enrolsql}) eu ON eu.id = r.userid
                 WHERE r.presenteraiid = :p
                       {$idsql}
                   AND r.transcript IS NOT NULL AND $notempty
                   AND EXISTS (SELECT 1 FROM {presenterai_score} s WHERE s.recordingid = r.id)
                   AND NOT EXISTS (
                       SELECT 1 FROM {presenterai_calsample} c WHERE c.presenteraiid = :ps AND c.recordingid = r.id
                   )
              ORDER BY r.timecreated DESC, r.id DESC";
        $out = [];
        foreach ($DB->get_records_sql($sql, $params, 0, max(0, $limit)) as $rec) {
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
