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

use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\vision\visual_pipeline;

/**
 * An activity's active calibration, and how the scorer applies it.
 *
 * A calibration is a table per criterion that says, for each level the AI
 * gives, the level to report instead. It was measured against one scoring
 * prompt and one scoring model, so it applies only while both are unchanged:
 * a changed criterion (name, maximum, description, level text or audio flag),
 * a changed scoring setting of the activity (rubric_hash()), or a different
 * route or model switches it off until someone calibrates again. A criterion
 * judged from audio is also tied to the audio scoring model recorded when it
 * was applied, and a criterion judged from video to the vision model and the
 * visual criteria recorded then (visual_key()). Rows are never deleted, so a
 * score that was adjusted can still say when.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration {
    /** @var string The reason a calibration is not applied: the rubric changed. */
    public const REASON_RUBRIC = 'rubric';

    /** @var string The reason a calibration is not applied: the scoring model changed. */
    public const REASON_MODEL = 'model';

    /** @var string The reason a calibration is not applied: scoring runs on Moodle core AI. */
    public const REASON_CORE = 'core';

    /** @var string The route of Moodle core AI, which doesn't say which model answered. */
    private const ROUTE_CORE = 'core';

    /** @var string The reserved key in a calibration's stats that records the audio scoring route and model. */
    public const STATS_AUDIO = '_audio';

    /** @var string The reserved key in a calibration's stats that records visual_key() when it was applied. */
    public const STATS_VISUAL = '_visual';

    /**
     * The criteria that can be calibrated: scored by the model, and either spoken or judged from video
     * on an activity that counts the visual criteria and takes still frames.
     *
     * @param array[] $criteria The resolved rubric criteria.
     * @param \stdClass $instance The presenterai row.
     * @return array[] normalised name => resolved criterion, in rubric order.
     */
    public static function eligible(array $criteria, \stdClass $instance): array {
        $sourcelist = sources::parse($instance->sources ?? null);
        $visualok = null;
        $out = [];
        foreach ($criteria as $criterion) {
            if (!is_array($criterion) || !isset($criterion['name'])) {
                continue;
            }
            if (source_scoring::applies($criterion, $sourcelist)) {
                continue;
            }
            if (!empty($criterion['visual'])) {
                $visualok ??= rubric_manager::counts(true, $instance) && visual_pipeline::takes_frames($instance);
                if (!$visualok) {
                    continue;
                }
            }
            $out[rubric_manager::normalise_name((string) $criterion['name'])] = $criterion;
        }
        return $out;
    }

    /**
     * A fingerprint of everything the scoring prompt is built from that a calibration depends on.
     *
     * For each eligible criterion: its normalised name, maximum, description, written levels (score,
     * label and text, as the prompt gets them) and "judged from audio" flag. For the activity: the
     * scoring fields scorer::model_criteria() passes to scoring_prompt::build(), which are the scoring
     * guidance, speaking level, presentation type, the time limits and the assigned sources with how
     * many must be cited. Criteria order is ignored, and so is any difference in whitespace alone.
     * Inputs that vary per attempt (topic, transcript, length, slides, visual evidence, previous score)
     * are left out, and so are code-scored criteria. Criteria judged from video are skipped too, even
     * when $eligible holds them: they have their own fingerprint (visual_hash()), so the value for an
     * activity's spoken criteria is the one 0.10.1 returned, and editing a visual criterion stops only
     * the visual tables.
     *
     * @param array $eligible As eligible() returns them.
     * @param \stdClass $instance The presenterai row.
     * @return string A sha1 hash.
     */
    public static function rubric_hash(array $eligible, \stdClass $instance): string {
        $criteria = [];
        foreach ($eligible as $name => $criterion) {
            if (!empty($criterion['visual'])) {
                continue;
            }
            $criteria[self::squash((string) $name)] = self::hash_entry($criterion);
        }
        ksort($criteria, SORT_STRING);
        $settings = [
            'guidance' => self::squash((string) ($instance->scoringguidance ?? '')),
            'level' => self::squash((string) ($instance->speakinglevel ?? '')),
            'ptype' => self::squash((string) ($instance->ptype ?? '')),
            'minseconds' => (int) ($instance->minseconds ?? 0),
            'maxseconds' => (int) ($instance->maxseconds ?? 0),
            'sources' => sources::parse($instance->sources ?? null),
            'minsources' => sources::required($instance),
        ];
        return sha1((string) json_encode(['criteria' => $criteria, 'settings' => $settings]));
    }

    /**
     * A fingerprint of the criteria judged from video in $eligible, built as rubric_hash() builds each
     * criterion's part: normalised name, maximum, description and written levels.
     *
     * @param array $eligible As eligible() returns them.
     * @param \stdClass $instance The presenterai row. Its scoring settings are in rubric_hash() already.
     * @return string A sha1 hash; '' when $eligible holds no visual criterion.
     */
    public static function visual_hash(array $eligible, \stdClass $instance): string {
        $criteria = [];
        foreach ($eligible as $name => $criterion) {
            if (!empty($criterion['visual'])) {
                $criteria[self::squash((string) $name)] = self::hash_entry($criterion);
            }
        }
        if (empty($criteria)) {
            return '';
        }
        ksort($criteria, SORT_STRING);
        return sha1((string) json_encode(['visual' => $criteria]));
    }

    /**
     * The vision route and model now, both '' when there is no vision client.
     *
     * @return string[] ['route' => string, 'model' => string].
     */
    public static function current_vision_model(): array {
        $client = route_resolver::client_for(route_resolver::PURPOSE_VISION);
        if ($client === null) {
            return ['route' => '', 'model' => ''];
        }
        // Shortened as current_model() is, so a key always fits a sample's visualkey column.
        return [
            'route' => \core_text::substr((string) $client->route(), 0, 20),
            'model' => \core_text::substr((string) $client->model(), 0, 100),
        ];
    }

    /**
     * What a score of a criterion judged from video depends on: "route:model:" and visual_hash().
     *
     * @param array $eligible As eligible() returns them.
     * @param \stdClass $instance The presenterai row.
     * @return string '' when $eligible holds no visual criterion or there is no vision model.
     */
    public static function visual_key(array $eligible, \stdClass $instance): string {
        $hash = self::visual_hash($eligible, $instance);
        if ($hash === '') {
            return '';
        }
        $vision = self::current_vision_model();
        if ($vision['model'] === '') {
            return '';
        }
        return $vision['route'] . ':' . $vision['model'] . ':' . $hash;
    }

    /**
     * The audio scoring route and model now, both '' when audio scoring is off.
     *
     * @return string[] ['route' => string, 'model' => string].
     */
    public static function current_audio_model(): array {
        $client = route_resolver::audio_client();
        if ($client === null) {
            return ['route' => '', 'model' => ''];
        }
        return ['route' => (string) $client->route(), 'model' => (string) $client->model()];
    }

    /**
     * The audio model as one string, "route:model", for a sample's audiomodel column.
     *
     * @param string[] $audio As current_audio_model() returns it.
     * @return string '' when audio scoring is off.
     */
    public static function audio_model_key(array $audio): string {
        $model = (string) ($audio['model'] ?? '');
        return $model === '' ? '' : (string) ($audio['route'] ?? '') . ':' . $model;
    }

    /**
     * The route and model the scoring client reports, both '' when there is none.
     *
     * @return string[] ['route' => string, 'model' => string].
     */
    public static function current_model(): array {
        $client = route_resolver::client_for(route_resolver::PURPOSE_SCORE);
        if ($client === null) {
            return ['route' => '', 'model' => ''];
        }
        // Shortened to what the table stores, so the stored and the current values compare equal.
        return [
            'route' => \core_text::substr((string) $client->route(), 0, 20),
            'model' => \core_text::substr((string) $client->model(), 0, 100),
        ];
    }

    /**
     * Whether calibration can be used: not while scoring runs on Moodle core AI.
     *
     * Core reports the same route and model whatever provider it is set to, so a calibration
     * could never tell that the model had changed.
     *
     * @return bool
     */
    public static function available(): bool {
        return self::current_model()['route'] !== self::ROUTE_CORE;
    }

    /**
     * The activity's active calibration.
     *
     * @param int $presenteraiid The activity.
     * @return \stdClass|null The row, with 'tables' as normalised name => [level => level]; null when none.
     *     A mapping that can't be read leaves 'tables' empty, and a criterion's table that breaks the fit's
     *     rules (valid_table()) is left out.
     */
    public static function active(int $presenteraiid): ?\stdClass {
        global $DB;

        $rows = $DB->get_records(
            'presenterai_calibration',
            ['presenteraiid' => $presenteraiid, 'active' => 1],
            'id DESC',
            '*',
            0,
            1
        );
        if (empty($rows)) {
            return null;
        }
        $row = reset($rows);
        $row->tables = [];
        $decoded = json_decode((string) $row->mapping, true);
        if (is_array($decoded)) {
            foreach ($decoded as $name => $table) {
                if (!is_array($table)) {
                    continue;
                }
                $clean = [];
                foreach ($table as $from => $to) {
                    if (!is_int($to) || (string) (int) $from !== (string) $from) {
                        // One unreadable entry and the whole table is suspect.
                        $clean = [];
                        break;
                    }
                    $clean[(int) $from] = $to;
                }
                if (!empty($clean) && self::valid_table($clean, null)) {
                    $row->tables[rubric_manager::normalise_name((string) $name)] = $clean;
                }
            }
        }
        return $row;
    }

    /**
     * Whether the active calibration still applies, and why not when it doesn't.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return array ['row' => ?\stdClass, 'applies' => bool, 'reason' => '' | 'core' | 'rubric' | 'model',
     *     'audiostopped' => bool, 'visualstopped' => bool]. 'core': scoring runs on Moodle core AI; 'rubric':
     *     rubric_hash() changed, so a
     *     calibratable criterion or one of the activity's scoring settings changed; 'model': the scoring route or
     *     model differs from the one measured. Checked in that order. 'audiostopped': the calibration applies,
     *     but its tables for criteria judged from audio don't, because the audio scoring model now isn't the
     *     one recorded when it was applied (or none was). 'visualstopped': the calibration applies, but its tables
     *     for criteria judged from video don't, because visual_key() now isn't the one recorded when it was
     *     applied (a visual criterion or the vision model changed, or none was recorded).
     */
    public static function state(\stdClass $instance, \context $ctx): array {
        return self::evaluate($instance, $ctx)['state'];
    }

    /**
     * Adjust the AI's scores with the active calibration, when it applies.
     *
     * Never throws for bad stored data: a calibration that can't be read doesn't apply.
     *
     * @param array[] $criteria The scorer's criteria.
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return array[] The criteria; an adjusted entry keeps the AI's score as 'ai_score' and gets
     *     'calibrated' => true and 'calibrationid'.
     */
    public static function apply_to_criteria(array $criteria, \stdClass $instance, \context $ctx): array {
        $evaluated = self::evaluate($instance, $ctx);
        $state = $evaluated['state'];
        if (!$state['applies']) {
            return $criteria;
        }
        $row = $state['row'];
        foreach ($criteria as $i => $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_scalar($entry['name'])) {
                continue;
            }
            $key = rubric_manager::normalise_name((string) $entry['name']);
            if (!isset($evaluated['tables'][$key]) || empty($entry['assessed'])) {
                continue;
            }
            $def = $evaluated['eligible'][$key];
            $score = (int) ($entry['score'] ?? 0);
            $max = max(1, (int) $def['max_score']);
            $to = $evaluated['tables'][$key][$score] ?? null;
            if ($to === null || $to === $score || $to < 1 || $to > $max) {
                continue;
            }
            // An audio criterion is only calibrated when the audio scored it, with the audio model the
            // table was measured on: not the transcript fallback, and not another audio model.
            $fromaudio = ($entry['basis'] ?? null) === audio_criteria::BASIS_AUDIO;
            if (!empty($def['audio']) && (!$fromaudio || !$evaluated['audiomatch'])) {
                continue;
            }
            // A criterion judged from video is only in the prompt when the attempt had usable visual evidence,
            // so an assessed entry came from it. Its table needs the vision model and the visual criteria it was
            // measured on.
            if (!empty($def['visual']) && !$evaluated['visualmatch']) {
                continue;
            }
            $criteria[$i]['ai_score'] = $score;
            $criteria[$i]['score'] = $to;
            $criteria[$i]['calibrated'] = true;
            $criteria[$i]['calibrationid'] = (int) $row->id;
        }
        return $criteria;
    }

    /**
     * Make a new calibration the active one.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @param array $tables normalised name => [AI level => level]; a level a table doesn't name is filled in
     *     as itself. Names that aren't calibratable, and tables that then break the fit's rules
     *     (valid_table()), are dropped.
     * @param array $stats How the fit was measured, kept as JSON. The audio scoring route and model now are
     *     added under STATS_AUDIO, and visual_key() now under STATS_VISUAL.
     * @param int $userid Who applied it.
     * @return int The new row's id.
     * @throws \invalid_parameter_exception When nothing is left to save.
     * @throws \moodle_exception When scoring runs on Moodle core AI.
     */
    public static function save(\stdClass $instance, \context $ctx, array $tables, array $stats, int $userid): int {
        global $DB;

        if (!self::available()) {
            throw new \moodle_exception('calibration_unavailable_core', 'mod_presenterai');
        }
        $resolved = rubric_manager::resolve($instance, $ctx);
        $eligible = self::eligible($resolved['criteria'], $instance);
        $mapping = [];
        foreach ($tables as $name => $table) {
            $key = rubric_manager::normalise_name((string) $name);
            if (!isset($eligible[$key]) || !is_array($table)) {
                continue;
            }
            $max = max(1, (int) $eligible[$key]['max_score']);
            $clean = [];
            foreach ($table as $from => $to) {
                $clean[(int) $from] = (int) $to;
            }
            // A level the table doesn't name keeps the AI's level, so it is written down as itself.
            if (!empty($clean)) {
                for ($level = 1; $level <= $max; $level++) {
                    $clean[$level] ??= $level;
                }
                ksort($clean);
            }
            if (!empty($clean) && self::valid_table($clean, $max)) {
                $mapping[$key] = [];
                foreach ($clean as $from => $to) {
                    $mapping[$key][(string) $from] = $to;
                }
            }
        }
        if (empty($mapping)) {
            throw new \invalid_parameter_exception('A calibration needs at least one criterion to adjust.');
        }

        $model = self::current_model();
        $stats[self::STATS_AUDIO] = self::current_audio_model();
        $stats[self::STATS_VISUAL] = self::visual_key($eligible, $instance);
        $transaction = $DB->start_delegated_transaction();
        $DB->set_field('presenterai_calibration', 'active', 0, ['presenteraiid' => (int) $instance->id, 'active' => 1]);
        $id = $DB->insert_record('presenterai_calibration', (object) [
            'presenteraiid' => (int) $instance->id,
            'rubricid' => (int) $resolved['rubricid'],
            'rubrichash' => self::rubric_hash($eligible, $instance),
            'route' => $model['route'],
            'model' => $model['model'],
            'mapping' => json_encode($mapping, JSON_FORCE_OBJECT),
            'stats' => json_encode($stats),
            'active' => 1,
            'appliedby' => $userid,
            'timeapplied' => time(),
        ]);
        $transaction->allow_commit();
        return (int) $id;
    }

    /**
     * Stop applying the activity's calibration. The rows are kept.
     *
     * @param int $presenteraiid The activity.
     * @return void
     */
    public static function remove(int $presenteraiid): void {
        global $DB;

        $DB->set_field('presenterai_calibration', 'active', 0, ['presenteraiid' => $presenteraiid, 'active' => 1]);
    }

    /**
     * What a stored, decoded criterion says about its calibration.
     *
     * @param array $criterion A criterion as score_manager::decode_criteria() returns it.
     * @return array|null ['ai' => int, 'adjusted' => int, 'time' => int], null when it wasn't adjusted.
     *     'time' is when that calibration was applied, 0 when its row is gone.
     */
    public static function describe(array $criterion): ?array {
        global $DB;

        if (empty($criterion['calibrated']) || !isset($criterion['ai_score'])) {
            return null;
        }
        $time = 0;
        if (!empty($criterion['calibrationid'])) {
            $time = (int) $DB->get_field('presenterai_calibration', 'timeapplied', ['id' => (int) $criterion['calibrationid']]);
        }
        return [
            'ai' => (int) $criterion['ai_score'],
            'adjusted' => (int) ($criterion['score'] ?? 0),
            'time' => $time,
        ];
    }

    /**
     * The state, with the eligible criteria it was worked out from.
     *
     * 'tables' are the row's tables narrowed to the eligible criteria whose levels they keep within 1 to
     * the criterion's maximum now; the row itself is left as stored, for the page to describe.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return array ['state' => as state() returns, 'eligible' => array[], 'tables' => array, 'audiomatch' => bool,
     *     'visualmatch' => bool].
     */
    private static function evaluate(\stdClass $instance, \context $ctx): array {
        $row = self::active((int) $instance->id);
        if ($row === null) {
            return [
                'state' => [
                    'row' => null, 'applies' => false, 'reason' => '', 'audiostopped' => false, 'visualstopped' => false,
                ],
                'eligible' => [],
                'tables' => [],
                'audiomatch' => false,
                'visualmatch' => false,
            ];
        }
        $eligible = self::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
        $tables = [];
        foreach ($row->tables as $key => $table) {
            if (isset($eligible[$key]) && self::valid_table($table, max(1, (int) $eligible[$key]['max_score']))) {
                $tables[$key] = $table;
            }
        }
        $reason = '';
        if (!self::available()) {
            $reason = self::REASON_CORE;
        } else if (!hash_equals((string) $row->rubrichash, self::rubric_hash($eligible, $instance))) {
            $reason = self::REASON_RUBRIC;
        } else {
            $model = self::current_model();
            if ((string) $row->route !== $model['route'] || (string) $row->model !== $model['model']) {
                $reason = self::REASON_MODEL;
            }
        }
        $audiomatch = self::audio_matches($row);
        $visualmatch = self::visual_matches($row, $eligible, $instance);
        $applies = $reason === '' && !empty($tables);
        $audiostopped = false;
        $visualstopped = false;
        if ($applies) {
            foreach (array_keys($tables) as $key) {
                $audiostopped = $audiostopped || (!$audiomatch && !empty($eligible[$key]['audio']));
                $visualstopped = $visualstopped || (!$visualmatch && !empty($eligible[$key]['visual']));
            }
        }
        // A mapping that can't be read doesn't apply, and isn't a rubric or model change: the reason stays ''.
        return [
            'state' => [
                'row' => $row,
                'applies' => $applies,
                'reason' => $reason,
                'audiostopped' => $audiostopped,
                'visualstopped' => $visualstopped,
            ],
            'eligible' => $eligible,
            'tables' => $tables,
            'audiomatch' => $audiomatch,
            'visualmatch' => $visualmatch,
        ];
    }

    /**
     * Whether visual_key() now is the one recorded when the calibration was applied.
     *
     * @param \stdClass $row A calibration row.
     * @param array $eligible The eligible criteria now.
     * @param \stdClass $instance The presenterai row.
     * @return bool False when none was recorded (a calibration from before 0.11.0, or one applied with no
     *     visual criterion or no vision model).
     */
    private static function visual_matches(\stdClass $row, array $eligible, \stdClass $instance): bool {
        $stats = json_decode((string) ($row->stats ?? ''), true);
        $recorded = is_array($stats) ? ($stats[self::STATS_VISUAL] ?? null) : null;
        if (!is_string($recorded) || $recorded === '') {
            return false;
        }
        return hash_equals($recorded, self::visual_key($eligible, $instance));
    }

    /**
     * Whether the audio scoring model now is the one recorded when the calibration was applied.
     *
     * @param \stdClass $row A calibration row.
     * @return bool False when none was recorded, or audio scoring was off then or is off now.
     */
    private static function audio_matches(\stdClass $row): bool {
        $stats = json_decode((string) ($row->stats ?? ''), true);
        $recorded = is_array($stats) ? ($stats[self::STATS_AUDIO] ?? null) : null;
        if (!is_array($recorded) || !is_string($recorded['model'] ?? null) || $recorded['model'] === '') {
            return false;
        }
        $now = self::current_audio_model();
        return (string) ($recorded['route'] ?? '') === $now['route'] && $recorded['model'] === $now['model'];
    }

    /**
     * Whether an adjustment table keeps the fit's rules: its levels are exactly 1 to n with no gap (n is
     * the maximum when one is given, else the highest level it names), every reported level is at least 1
     * (and at most the maximum, when one is given), no level moved more than calibration_fit::MAX_SHIFT,
     * and a higher AI level never reported lower than a lower one.
     *
     * @param int[] $table AI level => reported level.
     * @param int|null $max The criterion's maximum, or null when it isn't known here.
     * @return bool
     */
    private static function valid_table(array $table, ?int $max): bool {
        if (empty($table)) {
            return false;
        }
        ksort($table);
        $top = $max ?? (int) max(array_keys($table));
        if (array_map('intval', array_keys($table)) !== range(1, max(1, $top))) {
            return false;
        }
        $previous = null;
        foreach ($table as $from => $to) {
            $from = (int) $from;
            if ($from < 1 || $to < 1 || ($max !== null && ($from > $max || $to > $max))) {
                return false;
            }
            if (abs($to - $from) > calibration_fit::MAX_SHIFT || ($previous !== null && $to < $previous)) {
                return false;
            }
            $previous = $to;
        }
        return true;
    }

    /**
     * One criterion's part of rubric_hash() and visual_hash(): maximum, description, written levels (score,
     * label and text, as the prompt gets them) and the "judged from audio" flag.
     *
     * @param array $criterion A resolved criterion.
     * @return array
     */
    private static function hash_entry(array $criterion): array {
        $levels = [];
        foreach (rubric_manager::normalise_levels($criterion['levels'] ?? null) ?? [] as $level) {
            $levels[] = [(int) $level['score'], self::squash($level['label']), self::squash($level['description'])];
        }
        return [
            'max' => max(1, (int) ($criterion['max_score'] ?? 0)),
            'description' => self::squash((string) ($criterion['description'] ?? '')),
            'levels' => $levels,
            'audio' => !empty($criterion['audio']),
        ];
    }

    /**
     * Text trimmed, with each run of whitespace made one space.
     *
     * @param string $text The text.
     * @return string
     */
    private static function squash(string $text): string {
        return (string) preg_replace('/\s+/u', ' ', trim($text));
    }
}
