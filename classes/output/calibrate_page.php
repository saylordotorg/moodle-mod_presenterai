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

namespace mod_presenterai\output;

use mod_presenterai\local\access;
use mod_presenterai\local\calibration;
use mod_presenterai\local\calibration_actions;
use mod_presenterai\local\calibration_fit;
use mod_presenterai\local\calibration_report;
use mod_presenterai\local\calibration_samples;
use mod_presenterai\local\rubric_manager;

/**
 * The "Calibrate scoring" page on calibrate.php, and its mark screen.
 *
 * Blind marking is enforced here: the AI's level for a criterion on a sample enters the exported
 * context only when the viewer has saved their own level for that criterion on that sample, and the
 * mark screen never carries them. A real
 * attempt's learner is named, and the recording offered, only to a viewer with
 * mod/presenterai:viewallattempts whom group mode lets see that learner; anyone else sees
 * "Real attempt". While scoring runs on Moodle core AI the forms that call the AI, and Apply, are
 * left out; Remove and deleting a sample stay. calibration_actions checks the same rules again on POST.
 *
 * A level counts only when calibration_samples::valid_levels() keeps it (a whole number from 1 to the
 * criterion's maximum, for a criterion eligible now), the same rule the comparison uses, so an empty
 * or stale save unlocks nothing. A real attempt's transcript and mark
 * screen need the same right as its learner's name (may_see_attempt()). While the viewer has samples
 * left to score, the comparison and the Apply form are replaced by a note and a "Show it anyway"
 * link, because the comparison's numbers can reveal the AI's levels on single samples.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibrate_page implements \renderable, \templatable {
    /** @var string The id of the mark screen's root, which mod_presenterai/grading is given for the player. */
    public const MARK_ROOT_ID = 'mod-presenterai-calmark';

    /** @var int The most attempts the "Add real attempts" list shows, newest first. */
    public const PICKER_LIMIT = 100;

    /** @var \stdClass The presenterai row. */
    private \stdClass $instance;

    /** @var \cm_info The course module. */
    private \cm_info $cm;

    /** @var \context_module The activity's context. */
    private \context_module $context;

    /** @var int The user viewing the page. */
    private int $userid;

    /** @var int The active group, 0 for all. */
    private int $groupid;

    /** @var string The rendered group selector, or ''. */
    private string $groupselector;

    /** @var bool Whether the viewer asked to see the comparison before scoring every sample. */
    private bool $showcomparison;

    /** @var array|null normalised name => eligible criterion, read once. */
    private ?array $eligible = null;

    /**
     * Build the page.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \cm_info $cm The course module.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user viewing the page.
     * @param int $groupid The active group, 0 for all.
     * @param string $groupselector The rendered group selector, or ''.
     * @param bool $showcomparison Show the comparison even while the viewer has samples left to score.
     */
    public function __construct(
        \stdClass $instance,
        \cm_info $cm,
        \context_module $ctx,
        int $userid,
        int $groupid = 0,
        string $groupselector = '',
        bool $showcomparison = false
    ) {
        $this->instance = $instance;
        $this->cm = $cm;
        $this->context = $ctx;
        $this->userid = $userid;
        $this->groupid = $groupid;
        $this->groupselector = $groupselector;
        $this->showcomparison = $showcomparison;
    }

    /**
     * Context for templates/calibrate.mustache.
     *
     * @param \renderer_base $output The renderer.
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $available = calibration::available();
        $canuseai = has_capability('mod/presenterai:useai', $this->context, $this->userid);
        $canrescore = $available && $canuseai;
        $report = calibration_report::build($this->instance, $this->context);
        [$samples, $left] = $this->samples();
        $rescorable = $canrescore ? calibration_samples::rescorable($this->instance, $this->context) : [];
        $failed = 0;
        foreach (calibration_samples::list((int) $this->instance->id) as $sample) {
            if (in_array((int) $sample->id, $rescorable, true) && $sample->aistatus === calibration_samples::STATUS_FAILED) {
                $failed++;
            }
        }
        $offerrescore = !empty($rescorable);

        return [
            'cmid' => (int) $this->cm->id,
            'actionurl' => (new \moodle_url('/mod/presenterai/calibrate.php'))->out(false),
            'sesskey' => sesskey(),
            'available' => $available,
            'groupselector' => $this->groupselector,
            'status' => $this->status($offerrescore),
            'pending' => (int) $report['pending'],
            'haspending' => $report['pending'] > 0,
            'pendingtext' => calibration_samples::counted('calibration_pending', (int) $report['pending']),
            'hasstale' => $report['stale'] > 0,
            'staletext' => calibration_samples::counted('calibration_stale', (int) $report['stale']),
            'hasfailed' => $failed > 0,
            'failedtext' => calibration_samples::counted('calibration_rescorefailed', $failed),
            'canrescore' => $offerrescore,
            'hasrescore' => $report['stale'] > 0 || $offerrescore,
            'hassamples' => !empty($samples),
            'samples' => $samples,
            'cangenerate' => $available && $canuseai,
            'generate' => ['default' => calibration_samples::DEFAULT_GENERATED, 'max' => calibration_samples::MAX_GENERATED],
            'attempts' => $this->attempts($available && $canuseai),
            'comparison' => ($left > 0 && !$this->showcomparison) ? $this->hidden_comparison($left) : $this->comparison($report),
        ];
    }

    /**
     * A sample the viewer may mark: this activity's, with text to read, not still being written, and for a
     * real attempt, one whose learner the viewer may see (may_see_attempt()). A failed sample with text is
     * markable, so raters' saved scores aren't stranded while it waits to be scored again.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The viewer.
     * @param int $sampleid The sample id from the request.
     * @return \stdClass The sample row.
     * @throws \moodle_exception calibration_samplenotfound, the same for a missing and a forbidden sample.
     */
    public static function markable_sample(\stdClass $instance, \context_module $ctx, int $userid, int $sampleid): \stdClass {
        global $DB;

        $sample = $DB->get_record('presenterai_calsample', ['id' => $sampleid, 'presenteraiid' => (int) $instance->id]);
        $markable = [calibration_samples::STATUS_PENDING, calibration_samples::STATUS_SCORED, calibration_samples::STATUS_FAILED];
        if (!$sample || !in_array($sample->aistatus, $markable, true) || trim(calibration_samples::transcript($sample)) === '') {
            throw new \moodle_exception('calibration_samplenotfound', 'mod_presenterai');
        }
        if ($sample->kind === calibration_samples::KIND_ATTEMPT) {
            $rec = $DB->get_record('presenterai_recording', ['id' => (int) $sample->recordingid]);
            if (!$rec || !self::may_see_attempt($rec, $instance, $ctx, $userid)) {
                throw new \moodle_exception('calibration_samplenotfound', 'mod_presenterai');
            }
        }
        return $sample;
    }

    /**
     * Whether a user may see a real attempt's learner, transcript and recording: viewallattempts, and
     * group mode letting them view that recording.
     *
     * @param \stdClass $rec The recording row, with userid and presenteraiid.
     * @param \stdClass $instance The presenterai row.
     * @param \context_module $ctx The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function may_see_attempt(\stdClass $rec, \stdClass $instance, \context_module $ctx, int $userid): bool {
        return (int) $rec->presenteraiid === (int) $instance->id
            && has_capability('mod/presenterai:viewallattempts', $ctx, $userid)
            && access::may_view($rec, $ctx, $userid);
    }

    /**
     * The calibratable criteria in rubric order, for the mark form.
     *
     * @param \stdClass|null $sample The sample being marked: a criterion judged from video is left out when
     *     it has no still frames (calibration_samples::markable_criteria()). Null for every eligible criterion.
     * @return array[] A list of resolved criteria.
     */
    public function criteria(?\stdClass $sample = null): array {
        if ($sample === null) {
            return array_values($this->eligible());
        }
        return array_values(calibration_samples::markable_criteria($this->eligible(), $sample));
    }

    /**
     * Context for templates/calibrate_mark.mustache. It never holds the AI's scores.
     *
     * @param \stdClass $sample A sample from markable_sample().
     * @param string $formhtml The rendered calibration_mark_form.
     * @return array
     */
    public function mark_context(\stdClass $sample, string $formhtml): array {
        global $DB;

        $number = $DB->count_records_select(
            'presenterai_calsample',
            'presenteraiid = ? AND id <= ?',
            [(int) $this->instance->id, (int) $sample->id]
        );
        $label = get_string('calibration_samplenumber', 'mod_presenterai', $number);
        $learner = '';
        $canplay = false;
        $watcharia = '';
        if ($sample->kind === calibration_samples::KIND_ATTEMPT) {
            $rec = $DB->get_record('presenterai_recording', ['id' => (int) $sample->recordingid]);
            $user = $rec ? $DB->get_record('user', ['id' => (int) $rec->userid]) : false;
            if ($rec && $user && $this->may_see($rec)) {
                $canplay = true;
                $learner = $this->attempt_label($rec, $user);
                $watcharia = get_string('grade_watch_aria', 'mod_presenterai', (object) [
                    'name' => fullname($user),
                    'date' => userdate((int) $rec->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                ]);
            }
        }
        $fromvideo = false;
        foreach ($this->criteria($sample) as $criterion) {
            $fromvideo = $fromvideo || !empty($criterion['visual']);
        }
        return [
            'rootid' => self::MARK_ROOT_ID,
            'heading' => $label,
            'learner' => $learner,
            'fromvideo' => $fromvideo,
            'canplay' => $canplay,
            'recordingid' => $canplay ? (int) $sample->recordingid : 0,
            'watcharia' => $watcharia,
            'transcript' => nl2br(s(trim(calibration_samples::transcript($sample)))),
            'form' => $formhtml,
            'backurl' => (new \moodle_url('/mod/presenterai/calibrate.php', ['id' => (int) $this->cm->id]))->out(false),
        ];
    }

    /**
     * The status box: the active calibration, or why it stopped applying, or that there is none.
     *
     * @param bool $offerrescore Whether "Score the samples again" is offered to the viewer now.
     * @return array
     */
    private function status(bool $offerrescore): array {
        global $DB;

        $state = calibration::state($this->instance, $this->context);
        $row = $state['row'];
        if ($row === null) {
            return ['hasrow' => false, 'applies' => false, 'stopped' => false, 'reason' => '', 'offerrescore' => false,
                'audiostopped' => false, 'audiotext' => '', 'visualstopped' => false, 'visualtext' => '', 'summary' => '',
                'tables' => []];
        }
        $reason = '';
        if (!$state['applies']) {
            $reasonkey = $state['reason'] !== '' ? $state['reason'] : 'unreadable';
            $reason = get_string('calibration_reason_' . $reasonkey, 'mod_presenterai');
        }
        $user = $DB->get_record('user', ['id' => (int) $row->appliedby]);
        $summary = get_string('calibration_status_summary', 'mod_presenterai', (object) [
            'name' => $user ? fullname($user) : get_string('unknownuser'),
            'date' => userdate((int) $row->timeapplied, get_string('strftimedatetimeshort', 'langconfig')),
        ]);
        $tables = [];
        foreach ($row->tables as $key => $table) {
            $tables[] = ['name' => $this->criterion_name((string) $key), 'changes' => self::changes($table)];
        }
        return [
            'hasrow' => true,
            'applies' => (bool) $state['applies'],
            'stopped' => !$state['applies'],
            'reason' => $reason,
            'offerrescore' => in_array($state['reason'], [calibration::REASON_MODEL, calibration::REASON_RUBRIC], true)
                && $offerrescore,
            'audiostopped' => !empty($state['audiostopped']),
            'audiotext' => !empty($state['audiostopped']) ? get_string('calibration_reason_audio', 'mod_presenterai') : '',
            'visualstopped' => !empty($state['visualstopped']),
            'visualtext' => !empty($state['visualstopped']) ? get_string('calibration_reason_visual', 'mod_presenterai') : '',
            'summary' => $summary,
            'tables' => $tables,
        ];
    }

    /**
     * The samples table's rows, and how many samples the viewer has left to score.
     *
     * A sample is left to score when it's usable, scored under the current rubric and model, one the
     * viewer may score, and the viewer has no mark on it with a level that counts.
     *
     * @return array [array[] rows, int left].
     */
    private function samples(): array {
        global $DB;

        $list = calibration_samples::list((int) $this->instance->id);
        $marks = calibration_samples::marks(array_keys($list));
        $recids = [];
        foreach ($list as $sample) {
            if ($sample->kind === calibration_samples::KIND_ATTEMPT && !empty($sample->recordingid)) {
                $recids[] = (int) $sample->recordingid;
            }
        }
        $recs = $recids
            ? $DB->get_records_list(
                'presenterai_recording',
                'id',
                $recids,
                '',
                'id, presenteraiid, userid, attemptnumber, timecreated'
            )
            : [];
        $users = $this->users(array_map(fn(\stdClass $rec): int => (int) $rec->userid, $recs));
        $base = new \moodle_url('/mod/presenterai/calibrate.php', ['id' => (int) $this->cm->id]);
        $eligible = $this->eligible();
        $model = calibration::current_model();
        $hash = calibration::rubric_hash($eligible, $this->instance);
        $audio = calibration::audio_model_key(calibration::current_audio_model());
        $visual = calibration::visual_key($eligible, $this->instance);

        $rows = [];
        $number = 0;
        $left = 0;
        foreach ($list as $sample) {
            $number++;
            $mine = null;
            $raters = 0;
            foreach ($marks[(int) $sample->id] ?? [] as $mark) {
                $levels = calibration_samples::valid_levels($mark->levels, $eligible);
                if ($levels === []) {
                    continue;
                }
                $raters++;
                if ((int) $mark->userid === $this->userid) {
                    $mine = $levels;
                }
            }
            $rec = $recs[(int) $sample->recordingid] ?? null;
            $label = get_string('calibration_samplenumber', 'mod_presenterai', $number);
            $learner = '';
            $mayscore = true;
            if ($sample->kind === calibration_samples::KIND_ATTEMPT) {
                $user = $rec ? ($users[(int) $rec->userid] ?? null) : null;
                $mayscore = $rec && $user && $this->may_see($rec);
                $learner = $mayscore ? $this->attempt_label($rec, $user) : '';
            }
            $readable = $sample->usable
                && $sample->aistatus !== calibration_samples::STATUS_GENERATING
                && ($sample->kind === calibration_samples::KIND_ATTEMPT || trim((string) $sample->transcript) !== '');
            $canmark = $readable && $mayscore;
            $scored = $sample->aistatus === calibration_samples::STATUS_SCORED;
            $current = $scored && calibration_samples::is_current($sample, $model, $hash, $audio, $visual);
            if ($canmark && $mine === null && $current) {
                $left++;
            }
            $showai = $mine !== null && $scored;
            $ailevels = $showai ? $this->ai_levels((string) $sample->aiscores, $mine) : [];
            $rows[] = [
                'id' => (int) $sample->id,
                'number' => $number,
                'label' => $label,
                'learner' => $learner,
                'kind' => get_string('calibration_kind_' . $sample->kind, 'mod_presenterai'),
                'length' => self::length($sample),
                'status' => self::status_text($sample),
                'canmark' => $canmark,
                'cantscore' => $readable && !$mayscore,
                'markurl' => (new \moodle_url($base, ['action' => 'mark', 'sampleid' => (int) $sample->id]))->out(false),
                'marklabel' => get_string($mine ? 'calibration_editmarks' : 'calibration_score', 'mod_presenterai'),
                'markaria' => get_string(
                    $mine ? 'calibration_editmarks_aria' : 'calibration_score_aria',
                    'mod_presenterai',
                    $label
                ),
                'raters' => $raters,
                'showai' => $showai && !empty($ailevels),
                'ailevels' => $ailevels,
                'deletearia' => get_string('calibration_delete_aria', 'mod_presenterai', $label),
            ];
        }
        return [$rows, $left];
    }

    /**
     * The comparison's place while the viewer has samples left to score: a note and a link, no numbers.
     *
     * @param int $left How many samples the viewer has left to score.
     * @return array As comparison() returns, with 'hidden', 'hiddentext' and 'showurl'.
     */
    private function hidden_comparison(int $left): array {
        $url = new \moodle_url('/mod/presenterai/calibrate.php', ['id' => (int) $this->cm->id, 'showcomparison' => 1]);
        return [
            'hidden' => true,
            'hiddentext' => calibration_samples::counted('calibration_comparisonhidden', $left),
            'showurl' => $url->out(false),
            'hascriteria' => false,
            'canapply' => false,
            'samples' => 0,
            'criteria' => [],
        ];
    }

    /**
     * The "Add real attempts" form's context.
     *
     * At most PICKER_LIMIT attempts are listed, the newest, with a note when there are more.
     *
     * @param bool $mayuseai Whether calibration is available and the viewer may use the AI.
     * @return array ['canadd' => bool, 'hasattempts' => bool, 'list' => array[], 'capped' => bool, 'cappedtext' => string].
     */
    private function attempts(bool $mayuseai): array {
        $canadd = $mayuseai && has_capability('mod/presenterai:viewallattempts', $this->context, $this->userid);
        if (!$canadd) {
            return ['canadd' => false, 'hasattempts' => false, 'list' => [], 'capped' => false, 'cappedtext' => ''];
        }
        $recs = calibration_samples::pickable_attempts(
            $this->instance,
            $this->cm,
            $this->context,
            $this->userid,
            $this->groupid,
            self::PICKER_LIMIT + 1
        );
        $capped = count($recs) > self::PICKER_LIMIT;
        $recs = array_slice($recs, 0, self::PICKER_LIMIT, true);
        $users = $this->users(array_map(fn(\stdClass $rec): int => (int) $rec->userid, $recs));
        $list = [];
        foreach ($recs as $rec) {
            if (!isset($users[(int) $rec->userid])) {
                continue;
            }
            $list[] = [
                'id' => (int) $rec->id,
                'inputid' => 'mod-presenterai-calattempt-' . (int) $rec->id,
                'label' => $this->attempt_label($rec, $users[(int) $rec->userid]),
            ];
        }
        return [
            'canadd' => true,
            'hasattempts' => !empty($list),
            'list' => $list,
            'capped' => $capped,
            'cappedtext' => $capped ? get_string('calibration_attemptscapped', 'mod_presenterai', self::PICKER_LIMIT) : '',
        ];
    }

    /**
     * The comparison table and the Apply form.
     *
     * @param array $report As calibration_report::build() returns it.
     * @return array ['hascriteria' => bool, 'canapply' => bool, 'samples' => int, 'criteria' => array[]], plus
     *     'dropped' => ['names' => string[]] when Apply would stop adjusting criteria the calibration in use
     *     adjusts now but the comparison no longer offers.
     */
    private function comparison(array $report): array {
        $rows = [];
        $anyoffered = false;
        foreach ($report['criteria'] as $criterion) {
            $offered = !empty($criterion['offered']);
            $anyoffered = $anyoffered || $offered;
            $levels = [];
            foreach ($criterion['raterlevels'] as $level => $count) {
                $levels[] = get_string('calibration_levelcount', 'mod_presenterai', (object) [
                    'level' => $level,
                    'count' => $count,
                ]);
            }
            $rows[] = [
                'name' => $this->criterion_name((string) $criterion['key'], (string) $criterion['name']),
                'n' => (int) $criterion['n'],
                'gap' => format_float((float) $criterion['gap'], 2),
                'exact' => get_string('calibration_exactof', 'mod_presenterai', (object) [
                    'exact' => (int) $criterion['exact'],
                    'n' => (int) $criterion['n'],
                ]),
                'raterlevels' => implode(', ', $levels),
                'offered' => $offered,
                'changes' => $offered ? self::changes($criterion['table']) : [],
                'before' => format_float((float) $criterion['before'], 2),
                'after' => format_float((float) $criterion['after'], 2),
                'warnings' => $this->warnings($criterion),
                'token' => $offered ? calibration_actions::key_token((string) $criterion['key'], $criterion['table']) : '',
                'inputid' => 'mod-presenterai-calapply-' . count($rows),
                'applyaria' => get_string('calibration_apply_aria', 'mod_presenterai', $this->criterion_name(
                    (string) $criterion['key'],
                    (string) $criterion['name']
                )),
            ];
        }
        $out = [
            'hidden' => false,
            'hiddentext' => '',
            'showurl' => '',
            'hascriteria' => !empty($rows) && $report['samples'] > 0,
            'canapply' => !empty($report['available']) && $anyoffered,
            'samples' => (int) $report['samples'],
            'criteria' => $rows,
        ];
        if ($out['canapply']) {
            $offered = [];
            foreach ($report['criteria'] as $criterion) {
                if (!empty($criterion['offered'])) {
                    $offered[] = (string) $criterion['key'];
                }
            }
            $state = calibration::state($this->instance, $this->context);
            $names = [];
            if ($state['applies'] && $state['row'] !== null) {
                foreach (array_keys($state['row']->tables) as $key) {
                    if (!in_array((string) $key, $offered, true)) {
                        $names[] = $this->criterion_name((string) $key);
                    }
                }
            }
            if ($names) {
                $out['dropped'] = ['names' => $names];
            }
        }
        return $out;
    }

    /**
     * The warnings and notes shown beside one criterion of the comparison.
     *
     * @param array $criterion One entry of the report's criteria.
     * @return string[]
     */
    private function warnings(array $criterion): array {
        $out = [];
        if ($criterion['n'] < calibration_fit::MIN_PER_CRITERION) {
            $out[] = get_string('calibration_warn_few', 'mod_presenterai', (object) [
                'n' => (int) $criterion['n'],
                'min' => calibration_fit::MIN_PER_CRITERION,
            ]);
        }
        if (!empty($criterion['fewtop'])) {
            $out[] = get_string('calibration_warn_fewtop', 'mod_presenterai', (int) $criterion['max']);
        }
        foreach ($criterion['mixed'] as $mixed) {
            $parts = [];
            foreach ($mixed['levels'] as $level => $count) {
                $parts[] = get_string('calibration_mixedcount', 'mod_presenterai', (object) ['level' => $level, 'count' => $count]);
            }
            $out[] = get_string('calibration_warn_mixed', 'mod_presenterai', (object) [
                'ai' => (int) $mixed['ai'],
                'levels' => implode(', ', $parts),
            ]);
        }
        if (!empty($criterion['audio'])) {
            $out[] = get_string('calibration_warn_audio', 'mod_presenterai');
        }
        if (!empty($criterion['visual'])) {
            $out[] = get_string('calibration_warn_visual', 'mod_presenterai');
        }
        if ($criterion['raterspread'] !== null) {
            $out[] = get_string('calibration_raterspread', 'mod_presenterai', format_float((float) $criterion['raterspread'], 2));
        }
        return $out;
    }

    /**
     * A sample's AI levels for the eligible criteria the AI assessed, in the order the AI listed them.
     *
     * A level is given only for a criterion the viewer has a level that counts for on this sample; any
     * other criterion is listed as hidden, with no level in the context at all.
     *
     * @param string $json The stored aiscores.
     * @param int[] $mine The viewer's levels that count on this sample, normalised name => level.
     * @return array[] A list of ['name' => string, 'hidden' => bool], with 'level' => int when not hidden.
     */
    private function ai_levels(string $json, array $mine): array {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $eligible = $this->eligible();
        $out = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_string($entry['name']) || empty($entry['assessed'])) {
                continue;
            }
            $key = rubric_manager::normalise_name($entry['name']);
            if (!isset($eligible[$key]) || !is_numeric($entry['score'] ?? null)) {
                continue;
            }
            if (!isset($mine[$key])) {
                $out[] = ['name' => $this->criterion_name($key), 'hidden' => true];
                continue;
            }
            $out[] = ['name' => $this->criterion_name($key), 'hidden' => false, 'level' => (int) $entry['score']];
        }
        return $out;
    }

    /**
     * Whether the viewer may see a real attempt's learner and recording.
     *
     * @param \stdClass $rec The recording row, with userid and presenteraiid.
     * @return bool
     */
    private function may_see(\stdClass $rec): bool {
        return self::may_see_attempt($rec, $this->instance, $this->context, $this->userid);
    }

    /**
     * "Name, attempt N, date" for a real attempt.
     *
     * @param \stdClass $rec The recording row.
     * @param \stdClass $user The learner, with name fields.
     * @return string Plain text.
     */
    private function attempt_label(\stdClass $rec, \stdClass $user): string {
        return get_string('calibration_attemptlabel', 'mod_presenterai', (object) [
            'name' => fullname($user),
            'attempt' => (int) $rec->attemptnumber,
            'date' => userdate((int) $rec->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
        ]);
    }

    /**
     * Users with their name fields, by id.
     *
     * @param int[] $ids User ids.
     * @return \stdClass[]
     */
    private function users(array $ids): array {
        global $DB;

        $ids = array_values(array_unique($ids));
        if (empty($ids)) {
            return [];
        }
        $fields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        return $DB->get_records_list('user', 'id', $ids, '', 'id, ' . $fields);
    }

    /**
     * The eligible criteria by normalised name, read once.
     *
     * @return array[]
     */
    private function eligible(): array {
        if ($this->eligible === null) {
            $this->eligible = calibration::eligible(
                rubric_manager::resolve($this->instance, $this->context)['criteria'],
                $this->instance
            );
        }
        return $this->eligible;
    }

    /**
     * A criterion's name as plain text for the template to escape.
     *
     * @param string $key The normalised name.
     * @param string $fallback The name to use when the rubric no longer has it; the key when ''.
     * @return string
     */
    private function criterion_name(string $key, string $fallback = ''): string {
        $eligible = $this->eligible();
        $name = isset($eligible[$key]) ? (string) $eligible[$key]['name'] : ($fallback !== '' ? $fallback : $key);
        return format_string($name, true, ['context' => $this->context, 'escape' => false]);
    }

    /**
     * An adjustment table in words: "AI 5 becomes 4" for each level that moves.
     *
     * @param array $table AI level => reported level.
     * @return string[]
     */
    private static function changes(array $table): array {
        $out = [];
        foreach ($table as $from => $to) {
            if ((int) $from !== (int) $to) {
                $out[] = get_string('calibration_change', 'mod_presenterai', (object) ['from' => (int) $from, 'to' => (int) $to]);
            }
        }
        return $out;
    }

    /**
     * A sample's length: its duration, or for a written one with none, its word count.
     *
     * @param \stdClass $sample The sample row.
     * @return string
     */
    private static function length(\stdClass $sample): string {
        if ((int) $sample->durationseconds > 0) {
            return attempt_row::duration((int) $sample->durationseconds);
        }
        $text = trim((string) ($sample->transcript ?? ''));
        if ($text === '') {
            return '';
        }
        return get_string('calibration_words', 'mod_presenterai', count(preg_split('/\s+/u', $text)));
    }

    /**
     * The AI status cell. Writing and waiting samples say for how long, so a stuck one shows.
     *
     * @param \stdClass $sample The sample row, with 'usable'.
     * @return string
     */
    private static function status_text(\stdClass $sample): string {
        if (!$sample->usable) {
            return get_string('calibration_status_gone', 'mod_presenterai');
        }
        switch ($sample->aistatus) {
            case calibration_samples::STATUS_GENERATING:
            case calibration_samples::STATUS_PENDING:
                return get_string('calibration_status_' . $sample->aistatus, 'mod_presenterai', format_time(
                    max(0, time() - (int) $sample->timecreated)
                ));
            case calibration_samples::STATUS_SCORED:
                return get_string('calibration_status_scored', 'mod_presenterai');
            default:
                return get_string('calibration_status_failed', 'mod_presenterai');
        }
    }
}
