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

use core\output\notification;
use mod_presenterai\local\ai\ai_exception;

/**
 * The state-changing actions of the "Calibrate scoring" page.
 *
 * run() is the only way in from calibrate.php: it refuses anything but a POST carrying the sesskey,
 * so a GET with an action name changes nothing. Each action then checks its own capabilities, so a
 * caller that skipped the page still can't act without them. Every action needs
 * mod/presenterai:calibrate; generate, add_attempts and rescore also need mod/presenterai:useai,
 * because each costs AI calls; add_attempts also needs mod/presenterai:viewallattempts. Actions that
 * call the AI, and Apply, are refused while scoring runs on Moodle core AI; delete_sample and remove
 * are not, so a calibration and a stuck sample can always be taken away.
 *
 * Each returns [message, notification type] for the redirect back to the page.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration_actions {
    /** @var string[] The actions run() accepts, each a POST. */
    public const ACTIONS = ['generate', 'addattempts', 'deletesample', 'rescore', 'apply', 'remove'];

    /**
     * Run one action from a POST, with the sesskey, reading its own parameters.
     *
     * @param string $action One of ACTIONS.
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int $groupid The page's active group, for the attempt list.
     * @return array [string message, string notification type].
     * @throws \moodle_exception invalidrequest for a GET or an unknown action; invalidsesskey without the sesskey.
     */
    public static function run(
        string $action,
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $groupid
    ): array {
        if (!data_submitted() || !in_array($action, self::ACTIONS, true)) {
            throw new \moodle_exception('invalidrequest');
        }
        require_sesskey();
        switch ($action) {
            case 'generate':
                $count = optional_param('count', calibration_samples::DEFAULT_GENERATED, PARAM_INT);
                return self::generate($instance, $cm, $ctx, $userid, $count);
            case 'addattempts':
                $ids = optional_param_array('recordingids', [], PARAM_INT);
                return self::add_attempts($instance, $cm, $ctx, $userid, $ids, $groupid);
            case 'deletesample':
                return self::delete_sample($instance, $cm, $ctx, $userid, required_param('sampleid', PARAM_INT));
            case 'rescore':
                return self::rescore($instance, $cm, $ctx, $userid);
            case 'apply':
                return self::apply($instance, $cm, $ctx, $userid, optional_param_array('apply', [], PARAM_ALPHANUM));
            default:
                return self::remove($instance, $cm, $ctx, $userid);
        }
    }

    /**
     * The token a criterion's Apply checkbox posts: a hash of its normalised name.
     *
     * A normalised name can hold any character, which no strict PARAM type keeps intact, and an index
     * would point at another criterion if the rubric changed between showing the page and posting it.
     *
     * @param string $key The normalised criterion name.
     * @return string 40 hex characters.
     */
    public static function key_token(string $key): string {
        return sha1($key);
    }

    /**
     * Ask the AI to write sample speeches.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int $count How many, clamped to 1 to calibration_samples::MAX_GENERATED.
     * @return array [string message, string notification type].
     */
    public static function generate(\stdClass $instance, \cm_info $cm, \context_module $ctx, int $userid, int $count): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        require_capability('mod/presenterai:useai', $ctx, $userid);
        if (!calibration::available()) {
            return self::unavailable();
        }
        $count = max(1, min(calibration_samples::MAX_GENERATED, $count));
        try {
            $count = calibration_generator::start($instance, $count, $userid);
        } catch (ai_exception $e) {
            if ($e->reason === ai_exception::RATE_LIMITED) {
                $minutes = max(1, (int) ceil(((int) $e->retryafter) / 60));
                return [get_string('calibration_ratelimited', 'mod_presenterai', $minutes), notification::NOTIFY_ERROR];
            }
            return [get_string('calibration_notconfigured', 'mod_presenterai'), notification::NOTIFY_ERROR];
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'calibration_unavailable_core') {
                return self::unavailable();
            }
            throw $e;
        }
        return [self::counted('calibration_generating', $count), notification::NOTIFY_SUCCESS];
    }

    /**
     * Take real attempts as samples. Ids that aren't in pickable_attempts() for this user are ignored.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int[] $recordingids The ticked attempts.
     * @param int $groupid The page's active group.
     * @return array [string message, string notification type].
     */
    public static function add_attempts(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        array $recordingids,
        int $groupid
    ): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        require_capability('mod/presenterai:viewallattempts', $ctx, $userid);
        require_capability('mod/presenterai:useai', $ctx, $userid);
        if (!calibration::available()) {
            return self::unavailable();
        }
        $allowed = self::pickable_attempts($instance, $cm, $ctx, $userid, $groupid);
        $added = 0;
        foreach (array_unique(array_map('intval', $recordingids)) as $recordingid) {
            if (!isset($allowed[$recordingid])) {
                continue;
            }
            try {
                calibration_samples::add_attempt($instance, $recordingid, $userid);
                $added++;
            } catch (\invalid_parameter_exception $e) {
                // Taken or emptied since the list was read: skip it.
                continue;
            }
        }
        if ($added === 0) {
            return [get_string('calibration_attemptsnone', 'mod_presenterai'), notification::NOTIFY_INFO];
        }
        return [self::counted('calibration_attemptsadded', $added), notification::NOTIFY_SUCCESS];
    }

    /**
     * Delete one of this activity's samples and its marks.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int $sampleid The sample.
     * @return array [string message, string notification type].
     */
    public static function delete_sample(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $sampleid
    ): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        try {
            calibration_samples::delete((int) $instance->id, $sampleid);
        } catch (\invalid_parameter_exception $e) {
            return [get_string('calibration_samplenotfound', 'mod_presenterai'), notification::NOTIFY_ERROR];
        }
        return [get_string('calibration_sampledeleted', 'mod_presenterai'), notification::NOTIFY_SUCCESS];
    }

    /**
     * Score every usable sample again with the current model.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @return array [string message, string notification type].
     */
    public static function rescore(\stdClass $instance, \cm_info $cm, \context_module $ctx, int $userid): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        require_capability('mod/presenterai:useai', $ctx, $userid);
        if (!calibration::available()) {
            return self::unavailable();
        }
        $count = calibration_samples::rescore_all((int) $instance->id);
        return [self::counted('calibration_rescorequeued', $count), notification::NOTIFY_SUCCESS];
    }

    /**
     * Apply the ticked criteria's adjustments, from a comparison worked out now.
     *
     * Only criteria the comparison offers at this moment are taken; any other token is ignored.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param string[] $tokens key_token() of each ticked criterion.
     * @return array [string message, string notification type].
     */
    public static function apply(\stdClass $instance, \cm_info $cm, \context_module $ctx, int $userid, array $tokens): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        if (!calibration::available()) {
            return self::unavailable();
        }
        $report = calibration_report::build($instance, $ctx);
        $tokens = array_map('strval', $tokens);
        $keys = [];
        $stats = [];
        foreach ($report['criteria'] as $criterion) {
            $key = (string) $criterion['key'];
            if (!empty($criterion['offered']) && in_array(self::key_token($key), $tokens, true)) {
                $keys[] = $key;
                $stats[$key] = [
                    'n' => (int) $criterion['n'],
                    'before' => (float) $criterion['before'],
                    'after' => (float) $criterion['after'],
                ];
            }
        }
        $tables = calibration_report::tables_to_apply($report, $keys);
        if (empty($tables)) {
            return [get_string('calibration_nothingtoapply', 'mod_presenterai'), notification::NOTIFY_INFO];
        }
        try {
            calibration::save($instance, $ctx, $tables, array_intersect_key($stats, $tables), $userid);
        } catch (\invalid_parameter_exception $e) {
            return [get_string('calibration_nothingtoapply', 'mod_presenterai'), notification::NOTIFY_INFO];
        }
        return [get_string('calibration_applied', 'mod_presenterai'), notification::NOTIFY_SUCCESS];
    }

    /**
     * Stop applying the activity's calibration.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @return array [string message, string notification type].
     */
    public static function remove(\stdClass $instance, \cm_info $cm, \context_module $ctx, int $userid): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        calibration::remove((int) $instance->id);
        return [get_string('calibration_removed', 'mod_presenterai'), notification::NOTIFY_SUCCESS];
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
    private static function counted(string $key, int $count): string {
        return get_string($count === 1 ? $key . '_one' : $key, 'mod_presenterai', $count);
    }

    /**
     * The notice for an action refused on Moodle core AI.
     *
     * @return array [string message, string notification type].
     */
    private static function unavailable(): array {
        return [get_string('calibration_unavailable_core', 'mod_presenterai'), notification::NOTIFY_ERROR];
    }
}
