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
use mod_presenterai\form\calibration_mark_form;
use mod_presenterai\local\ai\ai_exception;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\output\calibrate_page;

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
 * Each returns [message, notification type] for the redirect back to the page, except that deleting a
 * sample some rater has scored first returns [question, CONFIRM]: calibrate.php then shows the standard
 * confirmation page, whose continue button posts the same action again with confirm=1 and the sesskey.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration_actions {
    /** @var string[] The actions run() accepts, each a POST. */
    public const ACTIONS = ['generate', 'addattempts', 'deletesample', 'rescore', 'apply', 'remove'];

    /** @var string The type delete_sample() returns instead of a notification type when it needs confirming. */
    public const CONFIRM = 'confirm';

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
                return self::delete_sample(
                    $instance,
                    $cm,
                    $ctx,
                    $userid,
                    required_param('sampleid', PARAM_INT),
                    optional_param('confirm', false, PARAM_BOOL)
                );
            case 'rescore':
                return self::rescore($instance, $cm, $ctx, $userid);
            case 'apply':
                return self::apply($instance, $cm, $ctx, $userid, optional_param_array('apply', [], PARAM_ALPHANUM));
            default:
                return self::remove($instance, $cm, $ctx, $userid);
        }
    }

    /**
     * The token a criterion's Apply checkbox posts: a hash of its normalised name and the table shown.
     *
     * A normalised name can hold any character, which no strict PARAM type keeps intact, and an index
     * would point at another criterion if the rubric changed between showing the page and posting it.
     * The table is in the hash so Apply can tell that the marks changed after the page was shown.
     *
     * @param string $key The normalised criterion name.
     * @param array $table The adjustment table shown, AI level => reported level.
     * @return string 40 hex characters.
     */
    public static function key_token(string $key, array $table): string {
        ksort($table);
        return sha1($key . "\n" . json_encode($table));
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
                return [get_string('calibration_ratelimited', 'mod_presenterai', (object) [
                    'max' => rate_limiter::CALGENERATE_MAX,
                    'window' => (int) round(rate_limiter::CALGENERATE_WINDOW / 60),
                    'wait' => max(1, (int) ceil(((int) $e->retryafter) / 60)),
                ]), notification::NOTIFY_ERROR];
            }
            return [get_string('calibration_notconfigured', 'mod_presenterai'), notification::NOTIFY_ERROR];
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'calibration_unavailable_core') {
                return self::unavailable();
            }
            throw $e;
        }
        return [calibration_samples::counted('calibration_generating', $count), notification::NOTIFY_SUCCESS];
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
        $recordingids = array_values(array_unique(array_filter(array_map('intval', $recordingids))));
        if (empty($recordingids)) {
            return [get_string('calibration_attemptsnone', 'mod_presenterai'), notification::NOTIFY_INFO];
        }
        // The same rule as the list, for exactly the ids posted, so an attempt past the list's cap is still allowed.
        $allowed = calibration_samples::pickable_attempts($instance, $cm, $ctx, $userid, $groupid, 0, $recordingids);
        $added = 0;
        foreach ($recordingids as $recordingid) {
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
        return [calibration_samples::counted('calibration_attemptsadded', $added), notification::NOTIFY_SUCCESS];
    }

    /**
     * Delete one of this activity's samples and its marks.
     *
     * A sample that any rater has scored (calibration_samples::valid_levels()) is deleted only when confirmed;
     * unconfirmed, nothing changes and the question comes back with the type CONFIRM.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int $sampleid The sample.
     * @param bool $confirmed Whether the user confirmed deleting raters' scores.
     * @return array [string message, string notification type or CONFIRM].
     */
    public static function delete_sample(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $sampleid,
        bool $confirmed = false
    ): array {
        global $DB;

        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        $ours = $DB->record_exists('presenterai_calsample', ['id' => $sampleid, 'presenteraiid' => (int) $instance->id]);
        if (!$confirmed && $ours) {
            $eligible = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
            $raters = calibration_samples::rater_count($sampleid, $eligible);
            if ($raters > 0) {
                return [calibration_samples::counted('calibration_deleteconfirm', $raters), self::CONFIRM];
            }
        }
        try {
            calibration_samples::delete((int) $instance->id, $sampleid);
        } catch (\invalid_parameter_exception $e) {
            return [get_string('calibration_samplenotfound', 'mod_presenterai'), notification::NOTIFY_ERROR];
        }
        return [get_string('calibration_sampledeleted', 'mod_presenterai'), notification::NOTIFY_SUCCESS];
    }

    /**
     * Score the stale and failed samples again with the current rubric and model, as this user.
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
        $count = calibration_samples::rescore_all((int) $instance->id, $userid);
        return [calibration_samples::counted('calibration_rescorequeued', $count), notification::NOTIFY_SUCCESS];
    }

    /**
     * Apply the ticked criteria's adjustments, from a comparison worked out now.
     *
     * Every ticked token must match a criterion offered now with the same table that was shown;
     * if any doesn't, the scores changed (or the token is forged) and nothing is applied.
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
        $offered = [];
        foreach ($report['criteria'] as $criterion) {
            if (!empty($criterion['offered'])) {
                $offered[self::key_token((string) $criterion['key'], $criterion['table'])] = $criterion;
            }
        }
        $keys = [];
        $stats = [];
        foreach (array_unique(array_map('strval', $tokens)) as $token) {
            if (!isset($offered[$token])) {
                return [get_string('calibration_changed', 'mod_presenterai'), notification::NOTIFY_ERROR];
            }
            $key = (string) $offered[$token]['key'];
            $keys[] = $key;
            $stats[$key] = [
                'n' => (int) $offered[$token]['n'],
                'before' => (float) $offered[$token]['before'],
                'after' => (float) $offered[$token]['after'],
            ];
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
     * Save the viewer's marks from a submitted marking form.
     *
     * The sample is checked again with calibrate_page::markable_sample(), so a real attempt whose learner
     * the user can't see is refused on save as well as on display.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user acting.
     * @param int $sampleid The sample.
     * @param calibration_mark_form $form The form, already submitted and validated.
     * @return array [string message, string notification type].
     * @throws \moodle_exception calibration_samplenotfound when the sample can't be scored by this user.
     */
    public static function save_mark(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $sampleid,
        calibration_mark_form $form
    ): array {
        require_capability('mod/presenterai:calibrate', $ctx, $userid);
        $sample = calibrate_page::markable_sample($instance, $ctx, $userid, $sampleid);
        $levels = $form->get_levels();
        if (empty($levels)) {
            return [get_string('calibration_levelrequired', 'mod_presenterai'), notification::NOTIFY_ERROR];
        }
        calibration_samples::save_mark((int) $instance->id, (int) $sample->id, $userid, $levels, $form->get_comment());
        return [get_string('calibration_marksaved', 'mod_presenterai'), notification::NOTIFY_SUCCESS];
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
     * The notice for an action refused on Moodle core AI.
     *
     * @return array [string message, string notification type].
     */
    private static function unavailable(): array {
        return [get_string('calibration_unavailable_core', 'mod_presenterai'), notification::NOTIFY_ERROR];
    }
}
