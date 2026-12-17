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
 * Rendered slide pages, kept on the server so a deck runs through Ghostscript once.
 *
 * Rendering runs inside a web request and can hold a PHP worker and a CPU for
 * up to deck_renderer::TIMEOUT seconds, and the recorder and the playback page
 * both ask for the same deck again and again. So the pages are cached in
 * Moodle's local cache, keyed by the PDF's content and the render settings,
 * and kept for MAX_AGE. A user renders one deck at a time: a second request
 * from the same user while one is rendering waits LOCK_WAIT seconds and then
 * reports busy rather than start another Ghostscript. A deck that renders to
 * nothing is remembered for FAILED_TTL, so a broken PDF isn't run again on
 * every request.
 *
 * The cache is keyed by content, not by recording, so two attempts with the
 * same PDF share their pages. Callers check access before asking.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class deck_cache {
    /** @var string Lock type for the per-user render lock. */
    public const LOCK_TYPE = 'mod_presenterai_deck';

    /** @var int Seconds a request waits for the user's render lock before it reports busy. */
    public const LOCK_WAIT = 10;

    /** @var int Seconds a cache entry is kept. */
    public const MAX_AGE = DAYSECS;

    /** @var int Seconds a deck that rendered to nothing isn't tried again. */
    public const FAILED_TTL = 600;

    /** @var string Part of the key; change it when the way pages are rendered changes. */
    public const RENDER_VERSION = 'v1';

    /** @var string The local cache directory, under localcachedir. */
    public const DIR = 'mod_presenterai/deckpages';

    /** @var string The marker written last, once every page is in place; it holds the page count. */
    public const COMPLETE = 'complete';

    /** @var string The marker for a deck that rendered to nothing. */
    public const FAILED = 'failed';

    /** @var \core\lock\lock_factory|null The lock factory, made on first use. */
    private static ?\core\lock\lock_factory $locks = null;

    /**
     * The pages of a PDF as data URIs, from the cache or rendered once.
     *
     * @param string $pdfpath Local path to the PDF. Read, never written.
     * @param int $userid The user asking, whose render lock is taken.
     * @param int $wait Seconds to wait for the lock.
     * @return string[]|null One data URI per page, in order; [] when the deck can't be rendered;
     *     null when the user's render lock is held elsewhere, so nothing was rendered.
     */
    public static function pages(string $pdfpath, int $userid, int $wait = self::LOCK_WAIT): ?array {
        $key = self::key($pdfpath);
        if ($key === null) {
            return [];
        }
        $dir = make_localcache_directory(self::DIR . '/' . $key);
        $cached = self::read($dir);
        if ($cached !== null) {
            return $cached;
        }

        $lock = self::lock_factory()->get_lock('user_' . $userid, $wait, deck_renderer::TIMEOUT + 30);
        if (!$lock) {
            return null;
        }
        try {
            // Another request may have rendered it while this one waited.
            $cached = self::read($dir);
            if ($cached !== null) {
                return $cached;
            }
            $files = deck_renderer::render($pdfpath);
            if (empty($files)) {
                file_put_contents($dir . '/' . self::FAILED, (string) time());
                return [];
            }
            foreach ($files as $i => $file) {
                // Copied under a temporary name and renamed, so a reader never
                // sees half a page, even when two users render the same deck.
                $target = $dir . '/page-' . ($i + 1) . '.png';
                $temp = $target . '.' . random_string(8);
                if (!copy($file, $temp) || !rename($temp, $target)) {
                    // Served without caching; the next request tries again.
                    self::unlink_if_there($temp);
                    return deck_renderer::encode_datauris($files);
                }
            }
            self::unlink_if_there($dir . '/' . self::FAILED);
            file_put_contents($dir . '/' . self::COMPLETE, (string) count($files));
            return deck_renderer::encode_datauris($files);
        } finally {
            $lock->release();
        }
    }

    /**
     * Remove cache entries older than MAX_AGE.
     *
     * @param int $now The time to measure age from.
     * @return int How many entries were removed.
     */
    public static function prune(int $now): int {
        global $CFG;

        $root = $CFG->localcachedir . '/' . self::DIR;
        if (!is_dir($root)) {
            return 0;
        }
        $removed = 0;
        foreach (scandir($root) ?: [] as $name) {
            if (!preg_match('/^[0-9a-f]{40}$/', $name)) {
                continue;
            }
            $dir = $root . '/' . $name;
            $stamp = self::written_at($dir);
            if ($stamp !== null && $stamp < $now - self::MAX_AGE) {
                remove_dir($dir);
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * The cache key: the PDF's content hash and the render settings, so a release that renders differently starts afresh.
     *
     * @param string $pdfpath Local path to the PDF.
     * @return string|null 40 hex characters, or null when the file can't be read.
     */
    public static function key(string $pdfpath): ?string {
        if (!is_file($pdfpath) || !is_readable($pdfpath)) {
            return null;
        }
        $content = sha1_file($pdfpath);
        if ($content === false) {
            return null;
        }
        $params = implode('|', [
            self::RENDER_VERSION,
            deck_renderer::DPI,
            deck_renderer::PAGE_WIDTH_PT . 'x' . deck_renderer::PAGE_HEIGHT_PT,
            deck_renderer::MAX_PAGES,
        ]);

        return sha1($content . '|' . $params);
    }

    /**
     * The lock factory for the render lock, one per request so a held lock is seen as held.
     *
     * @return \core\lock\lock_factory
     */
    public static function lock_factory(): \core\lock\lock_factory {
        if (self::$locks === null) {
            self::$locks = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        }
        return self::$locks;
    }

    /**
     * A cached deck's pages, [] for a recent failure, or null for a miss.
     *
     * @param string $dir The entry's directory.
     * @return string[]|null
     */
    private static function read(string $dir): ?array {
        $complete = $dir . '/' . self::COMPLETE;
        if (is_file($complete)) {
            $count = (int) file_get_contents($complete);
            $files = [];
            for ($i = 1; $i <= $count; $i++) {
                $file = $dir . '/page-' . $i . '.png';
                if (!is_file($file)) {
                    // Pruned part way through, or tampered with: render it again.
                    return null;
                }
                $files[] = $file;
            }
            if (!empty($files)) {
                return deck_renderer::encode_datauris($files);
            }
        }
        $failed = $dir . '/' . self::FAILED;
        if (is_file($failed) && (int) filemtime($failed) > time() - self::FAILED_TTL) {
            return [];
        }
        return null;
    }

    /**
     * When an entry was written: its complete or failed marker, else the directory itself.
     *
     * @param string $dir The entry's directory.
     * @return int|null
     */
    private static function written_at(string $dir): ?int {
        foreach ([self::COMPLETE, self::FAILED] as $marker) {
            if (is_file($dir . '/' . $marker)) {
                return (int) filemtime($dir . '/' . $marker);
            }
        }
        return is_dir($dir) ? (int) filemtime($dir) : null;
    }

    /**
     * Delete a file if it exists.
     *
     * @param string $path The file.
     * @return void
     */
    private static function unlink_if_there(string $path): void {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
