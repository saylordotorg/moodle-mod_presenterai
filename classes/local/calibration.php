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

/**
 * An activity's active calibration, and how the scorer applies it.
 *
 * A calibration is a table per criterion that says, for each level the AI
 * gives, the level to report instead. It was measured against one rubric and
 * one scoring model, so it applies only while both are unchanged: a changed
 * criterion name or maximum, or a different route or model, switches it off
 * until someone calibrates again. Rows are never deleted, so a score that
 * was adjusted can still say when.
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

    /**
     * The criteria that can be calibrated: spoken, and scored by the model.
     *
     * @param array[] $criteria The resolved rubric criteria.
     * @param \stdClass $instance The presenterai row.
     * @return array[] normalised name => resolved criterion.
     */
    public static function eligible(array $criteria, \stdClass $instance): array {
        $sourcelist = sources::parse($instance->sources ?? null);
        $out = [];
        foreach ($criteria as $criterion) {
            if (!is_array($criterion) || !isset($criterion['name'])) {
                continue;
            }
            if (!empty($criterion['visual']) || source_scoring::applies($criterion, $sourcelist)) {
                continue;
            }
            $out[rubric_manager::normalise_name((string) $criterion['name'])] = $criterion;
        }
        return $out;
    }

    /**
     * A fingerprint of the calibratable criteria: their names and maxima, in no particular order.
     *
     * @param array[] $eligible As eligible() returns them.
     * @return string A sha1 hash.
     */
    public static function rubric_hash(array $eligible): string {
        $map = [];
        foreach ($eligible as $name => $criterion) {
            $map[(string) $name] = max(1, (int) ($criterion['max_score'] ?? 0));
        }
        ksort($map, SORT_STRING);
        return sha1((string) json_encode($map));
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
     *     A mapping that can't be read leaves 'tables' empty.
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
                    if (is_numeric($from) && is_int($to) && (string) (int) $from === (string) $from) {
                        $clean[(int) $from] = $to;
                    }
                }
                if (!empty($clean)) {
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
     * @return array ['row' => ?\stdClass, 'applies' => bool, 'reason' => '' | 'core' | 'rubric' | 'model'].
     *     'core': scoring runs on Moodle core AI; 'rubric': a calibratable criterion's name or maximum changed;
     *     'model': the scoring route or model differs from the one measured. Checked in that order..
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
            if (!isset($row->tables[$key]) || !isset($evaluated['eligible'][$key]) || empty($entry['assessed'])) {
                continue;
            }
            $def = $evaluated['eligible'][$key];
            $score = (int) ($entry['score'] ?? 0);
            $max = max(1, (int) $def['max_score']);
            $to = $row->tables[$key][$score] ?? null;
            if ($to === null || $to === $score || $to < 1 || $to > $max) {
                continue;
            }
            // An audio criterion is only calibrated when the audio scored it: the table was
            // measured on audio scores, not on the transcript fallback.
            if (!empty($def['audio']) && ($entry['basis'] ?? null) !== audio_criteria::BASIS_AUDIO) {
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
     * @param array $tables normalised name => [AI level => level]; names that aren't calibratable are dropped.
     * @param array $stats How the fit was measured, kept as JSON.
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
                $from = (int) $from;
                $to = (int) $to;
                if ($from >= 1 && $from <= $max && $to >= 1 && $to <= $max) {
                    $clean[(string) $from] = $to;
                }
            }
            if (!empty($clean)) {
                $mapping[$key] = $clean;
            }
        }
        if (empty($mapping)) {
            throw new \invalid_parameter_exception('A calibration needs at least one criterion to adjust.');
        }

        $model = self::current_model();
        $transaction = $DB->start_delegated_transaction();
        $DB->set_field('presenterai_calibration', 'active', 0, ['presenteraiid' => (int) $instance->id, 'active' => 1]);
        $id = $DB->insert_record('presenterai_calibration', (object) [
            'presenteraiid' => (int) $instance->id,
            'rubricid' => (int) $resolved['rubricid'],
            'rubrichash' => self::rubric_hash($eligible),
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
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return array ['state' => as state() returns, 'eligible' => array[]].
     */
    private static function evaluate(\stdClass $instance, \context $ctx): array {
        $row = self::active((int) $instance->id);
        if ($row === null) {
            return ['state' => ['row' => null, 'applies' => false, 'reason' => ''], 'eligible' => []];
        }
        $eligible = self::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
        $reason = '';
        if (!self::available()) {
            $reason = self::REASON_CORE;
        } else if (!hash_equals((string) $row->rubrichash, self::rubric_hash($eligible))) {
            $reason = self::REASON_RUBRIC;
        } else {
            $model = self::current_model();
            if ((string) $row->route !== $model['route'] || (string) $row->model !== $model['model']) {
                $reason = self::REASON_MODEL;
            }
        }
        if ($reason === '' && empty($row->tables)) {
            // A mapping that can't be read doesn't apply, and isn't a rubric or model change.
            return ['state' => ['row' => $row, 'applies' => false, 'reason' => ''], 'eligible' => $eligible];
        }
        return ['state' => ['row' => $row, 'applies' => $reason === '', 'reason' => $reason], 'eligible' => $eligible];
    }
}
