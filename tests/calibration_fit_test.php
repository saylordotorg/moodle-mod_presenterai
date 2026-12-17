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

namespace mod_presenterai;

use mod_presenterai\local\calibration_fit;

/**
 * The fitting maths behind "Calibrate scoring".
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\calibration_fit
 */
final class calibration_fit_test extends \basic_testcase {
    /**
     * A level with too few samples is left alone.
     *
     * @return void
     */
    public function test_levels_with_fewer_than_three_samples_keep_the_ai_level(): void {
        $pairs = [['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 3.0]];
        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5], calibration_fit::fit($pairs, 5));
    }

    /**
     * A level never moves more than one.
     *
     * @return void
     */
    public function test_moves_at_most_one_level(): void {
        $pairs = array_fill(0, 4, ['ai' => 5, 'human' => 2.0]);
        $this->assertSame(4, calibration_fit::fit($pairs, 5)[5]);
    }

    /**
     * A table that would cross itself is repaired upward.
     *
     * @return void
     */
    public function test_monotone_repair_is_a_running_maximum(): void {
        // AI 3 would go up to 4, AI 4 would go down to 3: 4 is raised to match.
        $pairs = array_merge(
            array_fill(0, 3, ['ai' => 3, 'human' => 4.0]),
            array_fill(0, 3, ['ai' => 4, 'human' => 3.0])
        );
        $table = calibration_fit::fit($pairs, 5);
        $this->assertSame(4, $table[3]);
        $this->assertSame(4, $table[4]);
    }

    /**
     * An exact half goes to the side nearer the AI level.
     *
     * @return void
     */
    public function test_half_way_median_rounds_toward_the_ai_level(): void {
        $this->assertSame(5, calibration_fit::round_toward(4.5, 5));
        $this->assertSame(4, calibration_fit::round_toward(4.5, 3));
        $this->assertSame(4, calibration_fit::round_toward(4.5, 4));
        $this->assertSame(5, calibration_fit::round_toward(4.6, 3));
    }

    /**
     * The median of odd and even lists.
     *
     * @return void
     */
    public function test_median(): void {
        $this->assertSame(4.0, calibration_fit::median([5, 4, 3]));
        $this->assertSame(4.5, calibration_fit::median([4, 5]));
    }

    /**
     * A consistent bias with enough samples is offered.
     *
     * @return void
     */
    public function test_leave_one_out_and_offered(): void {
        // Twelve speeches the AI gave 5 and the rater gave 4: a consistent bias.
        $pairs = array_fill(0, 12, ['ai' => 5, 'human' => 4.0]);
        $loo = calibration_fit::leave_one_out($pairs, 5);
        $this->assertSame(1.0, $loo['before']);
        $this->assertSame(0.0, $loo['after']);
        $this->assertTrue(calibration_fit::offered($pairs, 5));
        // Seven is the criterion minimum; six is under it.
        $this->assertTrue(calibration_fit::offered(array_slice($pairs, 0, 7), 5));
        $this->assertFalse(calibration_fit::offered(array_slice($pairs, 0, 6), 5));
    }

    /**
     * Nothing to adjust, nothing offered.
     *
     * @return void
     */
    public function test_not_offered_when_the_ai_already_agrees(): void {
        $pairs = array_fill(0, 12, ['ai' => 4, 'human' => 4.0]);
        $this->assertFalse(calibration_fit::offered($pairs, 5));
    }

    /**
     * An adjustment that fails on held-out samples is not offered.
     *
     * @return void
     */
    public function test_not_offered_when_the_table_makes_held_out_samples_worse(): void {
        // AI 5 split evenly between rater 5 and rater 3: no table helps.
        $pairs = [];
        for ($i = 0; $i < 6; $i++) {
            $pairs[] = ['ai' => 5, 'human' => 5.0];
            $pairs[] = ['ai' => 5, 'human' => 3.0];
        }
        $this->assertFalse(calibration_fit::offered($pairs, 5));
    }

    /**
     * Eight samples fit and are offered; six of them are under the minimum.
     *
     * @return void
     */
    public function test_eight_mostly_middling_samples_fit_and_are_offered(): void {
        // Shaped like the 2026-12-15 SME check: the AI gave 5, the SME mostly 4.
        $pairs = [
            ['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 4.0],
            ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 4.0],
            ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 5.0],
        ];
        $this->assertSame(4, calibration_fit::fit($pairs, 5)[5]);
        $this->assertTrue(calibration_fit::offered($pairs, 5), 'Eight samples is over the minimum of seven.');
        $this->assertFalse(calibration_fit::offered(array_slice($pairs, 0, 6), 5), 'Six samples is under the minimum of seven.');
    }
}
