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

use mod_presenterai\local\deck_cache;
use mod_presenterai\local\deck_renderer;

/**
 * Rendered slide pages are cached, and one user renders one deck at a time (0.10.1).
 *
 * Ghostscript is replaced by a runner that writes the pages it would have and
 * counts its runs.
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\deck_cache
 * @covers     \mod_presenterai\task\cleanup
 */
final class deck_cache_test extends \advanced_testcase {
    /** @var int Ghostscript runs so far. */
    private int $runs = 0;

    /**
     * A clean cache and a counting Ghostscript.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        remove_dir($CFG->localcachedir . '/' . deck_cache::DIR);
        $this->runs = 0;
        deck_renderer::set_test_runner($this->runner(2));
    }

    /**
     * Never leave the runner behind.
     *
     * @return void
     */
    protected function tearDown(): void {
        deck_renderer::set_test_runner(null);
        parent::tearDown();
    }

    /**
     * A Ghostscript stand in that writes this many pages, or fails with none.
     *
     * @param int $pages Pages to write; 0 fails.
     * @return callable
     */
    private function runner(int $pages): callable {
        return function (array $argv) use ($pages): bool {
            $this->runs++;
            if ($pages === 0) {
                return false;
            }
            $pattern = '';
            foreach ($argv as $arg) {
                if (str_starts_with($arg, '-sOutputFile=')) {
                    $pattern = substr($arg, strlen('-sOutputFile='));
                }
            }
            for ($i = 1; $i <= $pages; $i++) {
                file_put_contents(str_replace('%d', (string) $i, $pattern), 'png page ' . $i);
            }
            return true;
        };
    }

    /**
     * A PDF file with these bytes after the magic.
     *
     * @param string $body Anything, to tell decks apart.
     * @return string The path.
     */
    private function pdf(string $body): string {
        $path = make_request_directory() . '/deck.pdf';
        file_put_contents($path, '%PDF-1.4 ' . $body);
        return $path;
    }

    /**
     * The second request for a deck reads the cache; another deck renders.
     *
     * @return void
     */
    public function test_a_deck_renders_once(): void {
        $first = deck_cache::pages($this->pdf('one'), 7);
        $this->assertSame(1, $this->runs);
        $this->assertCount(2, $first);
        $this->assertSame('data:image/png;base64,' . base64_encode('png page 1'), $first[0]);

        // Same bytes at another path, asked for by another user.
        $again = deck_cache::pages($this->pdf('one'), 8);
        $this->assertSame(1, $this->runs, 'Ghostscript ran again for a deck already rendered.');
        $this->assertSame($first, $again);

        deck_cache::pages($this->pdf('two'), 7);
        $this->assertSame(2, $this->runs);
    }

    /**
     * While another request holds the user's render lock, nothing renders and busy (null) comes back.
     *
     * @return void
     */
    public function test_busy_when_the_users_lock_is_held(): void {
        $lock = deck_cache::lock_factory()->get_lock('user_7', 0);
        $this->assertNotFalse($lock);
        try {
            $this->assertNull(deck_cache::pages($this->pdf('one'), 7, 0));
            $this->assertSame(0, $this->runs);
            // Another user isn't held up.
            $this->assertCount(2, deck_cache::pages($this->pdf('one'), 8, 0));
            // And a deck already cached needs no lock at all.
            $this->assertCount(2, deck_cache::pages($this->pdf('one'), 7, 0));
        } finally {
            $lock->release();
        }
        $this->assertSame(1, $this->runs);
    }

    /**
     * A deck that renders to nothing isn't run again for FAILED_TTL.
     *
     * @return void
     */
    public function test_a_failed_render_is_remembered(): void {
        global $CFG;

        deck_renderer::set_test_runner($this->runner(0));
        $path = $this->pdf('broken');
        $this->assertSame([], deck_cache::pages($path, 7));
        $this->assertSame([], deck_cache::pages($path, 7));
        $this->assertSame(1, $this->runs, 'Ghostscript ran again on a deck that just failed.');

        $marker = $CFG->localcachedir . '/' . deck_cache::DIR . '/' . deck_cache::key($path) . '/' . deck_cache::FAILED;
        $this->assertFileExists($marker);
        touch($marker, time() - deck_cache::FAILED_TTL - 1);
        deck_renderer::set_test_runner($this->runner(1));
        $this->assertCount(1, deck_cache::pages($path, 7));
        $this->assertSame(2, $this->runs);
        $this->assertFileDoesNotExist($marker);
    }

    /**
     * Pruning removes entries older than a day and keeps fresh ones, also from the cleanup task.
     *
     * @return void
     */
    public function test_prune(): void {
        global $CFG;

        $old = $this->pdf('old');
        $fresh = $this->pdf('fresh');
        deck_cache::pages($old, 7);
        deck_cache::pages($fresh, 7);
        $root = $CFG->localcachedir . '/' . deck_cache::DIR;
        touch($root . '/' . deck_cache::key($old) . '/' . deck_cache::COMPLETE, time() - DAYSECS - 60);

        $this->assertSame(1, deck_cache::prune(time()));
        $this->assertDirectoryDoesNotExist($root . '/' . deck_cache::key($old));
        $this->assertDirectoryExists($root . '/' . deck_cache::key($fresh));

        // The hourly task does the same.
        touch($root . '/' . deck_cache::key($fresh) . '/' . deck_cache::COMPLETE, time() - DAYSECS - 60);
        ob_start();
        (new \mod_presenterai\task\cleanup())->execute();
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('1 cached slide decks removed', $out);
        $this->assertDirectoryDoesNotExist($root . '/' . deck_cache::key($fresh));

        // A cached deck that has been pruned renders again.
        $this->assertCount(2, deck_cache::pages($fresh, 7));
        $this->assertSame(3, $this->runs);
    }

    /**
     * The key follows the content and the render settings, not the path.
     *
     * @return void
     */
    public function test_key(): void {
        $this->assertSame(deck_cache::key($this->pdf('a')), deck_cache::key($this->pdf('a')));
        $this->assertNotSame(deck_cache::key($this->pdf('a')), deck_cache::key($this->pdf('b')));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) deck_cache::key($this->pdf('a')));
        $this->assertNull(deck_cache::key('/nonexistent/presenterai/deck.pdf'));
        $this->assertSame([], deck_cache::pages('/nonexistent/presenterai/deck.pdf', 7));
    }
}
