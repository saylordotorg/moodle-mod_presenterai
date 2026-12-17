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

/**
 * The fitting maths behind "Calibrate scoring".
 *
 * Given pairs of the level the AI gave and the level a human rater gave the
 * same speech, this builds a table that says, for each AI level, which level
 * to report instead. A level moves at most one step, only when it has enough
 * samples, and the finished table never gives a higher AI level a lower
 * result. Whether the table is reliable enough to offer is decided by
 * leave-one-out: fit on all samples but one, test on that one, and compare the
 * error with the error of not adjusting at all.
 *
 * Pure: no database, no globals.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration_fit {
    /** @var int Fewest samples at one AI level before that level is adjusted. */
    public const MIN_PER_LEVEL = 3;

    /**
     * @var int Fewest samples for a criterion before an adjustment is offered.
     *
     * 7 from 0.10.1, down from 10: an SME's first round of blind scoring is often 7 or 8 speeches,
     * and the per level minimum and the leave-one-out test still have to pass (DECISIONS.md D42).
     */
    public const MIN_PER_CRITERION = 7;

    /** @var int Most levels a result may move from the AI level. */
    public const MAX_SHIFT = 1;

    /**
     * The median of a list of numbers.
     *
     * @param array $values A list of numbers, at least one.
     * @return float The median.
     */
    public static function median(array $values): float {
        $values = array_values($values);
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);
        if ($count % 2 === 1) {
            return (float) $values[$middle];
        }
        return ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * The nearest whole level; an exact half goes to the side nearer the AI level.
     *
     * @param float $value The value to round.
     * @param int $ailevel The level the AI gave.
     * @return int The whole level.
     */
    public static function round_toward(float $value, int $ailevel): int {
        $floor = (int) floor($value);
        $fraction = $value - $floor;
        if ($fraction < 0.5) {
            return $floor;
        }
        if ($fraction > 0.5) {
            return $floor + 1;
        }
        return $ailevel > $value ? $floor + 1 : $floor;
    }

    /**
     * Fit an adjustment table.
     *
     * @param array $pairs A list of ['ai' => int, 'human' => float]; pairs outside 1..$max are ignored.
     * @param int $max The top level of the rubric.
     * @return int[] The table, keyed 1..$max, from AI level to reported level.
     */
    public static function fit(array $pairs, int $max): array {
        $bylevel = [];
        foreach ($pairs as $pair) {
            if ($pair['ai'] >= 1 && $pair['ai'] <= $max) {
                $bylevel[$pair['ai']][] = $pair['human'];
            }
        }
        $table = [];
        for ($level = 1; $level <= $max; $level++) {
            $table[$level] = $level;
            if (count($bylevel[$level] ?? []) >= self::MIN_PER_LEVEL) {
                $value = self::round_toward(self::median($bylevel[$level]), $level);
                $value = max($level - self::MAX_SHIFT, min($level + self::MAX_SHIFT, $value));
                $table[$level] = max(1, min($max, $value));
            }
        }
        for ($level = 2; $level <= $max; $level++) {
            $table[$level] = max($table[$level], $table[$level - 1]);
        }
        return $table;
    }

    /**
     * The mean absolute error between the adjusted AI level and the human level.
     *
     * @param array $pairs A list of ['ai' => int, 'human' => float].
     * @param array|null $table An adjustment table, or null for the AI levels as given.
     * @return float The mean absolute error, 0.0 for no pairs.
     */
    public static function mae(array $pairs, ?array $table = null): float {
        if (!$pairs) {
            return 0.0;
        }
        $total = 0.0;
        foreach ($pairs as $pair) {
            $adjusted = $table[$pair['ai']] ?? $pair['ai'];
            $total += abs($adjusted - $pair['human']);
        }
        return $total / count($pairs);
    }

    /**
     * The error before adjusting, and the error after, each adjusted sample judged by a table that never saw it.
     *
     * @param array $pairs A list of ['ai' => int, 'human' => float].
     * @param int $max The top level of the rubric.
     * @return float[] ['before' => float, 'after' => float]; with fewer than two pairs both are the same.
     */
    public static function leave_one_out(array $pairs, int $max): array {
        $pairs = array_values($pairs);
        $before = self::mae($pairs);
        if (count($pairs) < 2) {
            return ['before' => $before, 'after' => $before];
        }
        $total = 0.0;
        foreach ($pairs as $index => $pair) {
            $others = $pairs;
            unset($others[$index]);
            $table = self::fit($others, $max);
            $total += abs(($table[$pair['ai']] ?? $pair['ai']) - $pair['human']);
        }
        return ['before' => $before, 'after' => $total / count($pairs)];
    }

    /**
     * Whether an adjustment is reliable enough to offer.
     *
     * @param array $pairs A list of ['ai' => int, 'human' => float].
     * @param int $max The top level of the rubric.
     * @return bool True with enough samples, a table that changes a level, and a better held-out error.
     */
    public static function offered(array $pairs, int $max): bool {
        if (count($pairs) < self::MIN_PER_CRITERION) {
            return false;
        }
        if (self::fit($pairs, $max) === array_combine(range(1, $max), range(1, $max))) {
            return false;
        }
        $loo = self::leave_one_out($pairs, $max);
        return $loo['after'] < $loo['before'];
    }
}
