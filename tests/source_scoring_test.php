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

use mod_presenterai\local\source_scoring;

/**
 * A sources criterion scored in code (0.9.1).
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\source_scoring
 */
final class source_scoring_test extends \advanced_testcase {
    /** @var string[] The assigned sources. */
    private const SOURCES = [
        'American Academy of Sleep Medicine. (2021). New position statement. https://aasm.org/new-position/',
        'Centers for Disease Control and Prevention. (2024). Sleep data. U.S. Department of Health and Human Services. '
            . 'https://www.cdc.gov/sleep/data_statistics.html',
        'National Institutes of Health. (2022). Good sleep habits. National Institute of Neurological Disorders and Stroke. '
            . 'https://www.ninds.nih.gov/health-information/brain-basics/understanding-sleep',
        'MedlinePlus. (2024). Healthy sleep. U.S. National Library of Medicine. https://medlineplus.gov/healthysleep.html',
    ];

    /**
     * What identifies a source when it is spoken.
     *
     * @return void
     */
    public function test_keys(): void {
        $keys = source_scoring::keys(self::SOURCES[1]);
        $this->assertContains('centers for disease control and prevention', $keys);
        $this->assertContains('centers for disease control', $keys);
        $this->assertContains('cdc', $keys);
        $this->assertNotContains('u s department of health and human services', $keys, 'The publisher is not the source.');
        $this->assertContains('aasm', source_scoring::keys(self::SOURCES[0]));
        $this->assertContains('nih', source_scoring::keys(self::SOURCES[2]));
        $this->assertSame(['medlineplus'], source_scoring::keys(self::SOURCES[3]));
        $this->assertSame('MedlinePlus', source_scoring::label(self::SOURCES[3]));
    }

    /**
     * The count of citations and years.
     *
     * @return void
     */
    public function test_analyse(): void {
        $text = 'In 2024, the C.D.C. reported that a third of adults sleep too little. Medline Plus gives tips. '
            . 'The National Institutes of Health, in twenty twenty-two, explained how the brain uses sleep. '
            . 'Studies show that sleep matters.';
        $a = source_scoring::analyse($text, self::SOURCES);
        $this->assertSame(3, $a['cited']);
        $this->assertSame(2, $a['withyear']);
        $this->assertTrue($a['vague']);
        $this->assertSame([false, true, true, true], array_column($a['sources'], 'cited'));
        $this->assertSame([false, true, true, false], array_column($a['sources'], 'year'));
    }

    /**
     * The year has to be in the sentence that names the source, not in a neighbour's.
     *
     * @return void
     */
    public function test_year_must_be_beside_the_source(): void {
        $a = source_scoring::analyse(
            'The CDC says adults need rest. In 2022 the National Institutes of Health agreed.',
            self::SOURCES
        );
        $this->assertSame([false, true, true, false], array_column($a['sources'], 'cited'));
        $this->assertSame([false, false, true, false], array_column($a['sources'], 'year'));
    }

    /**
     * Nothing named, nothing counted: a publisher, a similar word, or a source described but not named.
     *
     * @return void
     */
    public function test_unnamed_sources_do_not_count(): void {
        $a = source_scoring::analyse(
            'A report in 2021 from the leading sleep medicine body concluded sleep is essential. The U.S. Department of '
            . 'Health and Human Services agrees. I read a nihilistic essay.',
            self::SOURCES
        );
        $this->assertSame(0, $a['cited']);
    }

    /**
     * The five levels.
     *
     * @return void
     */
    public function test_level(): void {
        $this->assertSame(1, source_scoring::level(0, 0, 3));
        $this->assertSame(2, source_scoring::level(0, 0, 3, true), 'Studies show, naming no one, is a 2.');
        $this->assertSame(2, source_scoring::level(1, 1, 3));
        $this->assertSame(2, source_scoring::level(2, 2, 3));
        $this->assertSame(3, source_scoring::level(3, 1, 3));
        $this->assertSame(3, source_scoring::level(3, 0, 3));
        $this->assertSame(4, source_scoring::level(3, 2, 3));
        $this->assertSame(5, source_scoring::level(3, 3, 3));
        $this->assertSame(5, source_scoring::level(4, 3, 3), 'A fourth source can stand in for one given without a year.');
        $this->assertSame(4, source_scoring::level(4, 2, 3));
        $this->assertSame(5, source_scoring::level(2, 2, 2), 'The activity sets the number.');
    }

    /**
     * Only a five level criterion with sources to read is scored in code.
     *
     * @return void
     */
    public function test_applies_and_score(): void {
        $this->resetAfterTest();
        $criterion = ['name' => 'Support and sources', 'max_score' => 5, 'sources' => true];
        $this->assertTrue(source_scoring::applies($criterion, self::SOURCES));
        $this->assertFalse(source_scoring::applies($criterion, []));
        $this->assertFalse(source_scoring::applies(['max_score' => 10] + $criterion, self::SOURCES));
        $this->assertFalse(source_scoring::applies(['sources' => false] + $criterion, self::SOURCES));
        $this->assertFalse(source_scoring::applies(['visual' => true] + $criterion, self::SOURCES));
        $this->assertNull(source_scoring::score(['max_score' => 10] + $criterion, 'text', self::SOURCES, 3));

        $result = source_scoring::score(
            $criterion,
            'In 2024 the CDC reported it. In 2022 the NIH explained it. In 2021 the AASM stated it.',
            self::SOURCES,
            0
        );
        $this->assertSame(5, $result['score']);
        $this->assertTrue($result['assessed']);
        $this->assertStringContainsString('3 of the assigned sources', $result['feedback']);

        $none = source_scoring::score($criterion, 'Sleep is good for you and I like it.', self::SOURCES, 3);
        $this->assertSame(1, $none['score']);
        $this->assertStringContainsString('None of the assigned sources', $none['feedback']);
    }

    /**
     * The same transcript gets the same score every time.
     *
     * @return void
     */
    public function test_repeatable(): void {
        $text = 'In 2024 the CDC reported it, and the NIH explained it.';
        $first = source_scoring::analyse($text, self::SOURCES);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, source_scoring::analyse($text, self::SOURCES));
        }
    }
}
