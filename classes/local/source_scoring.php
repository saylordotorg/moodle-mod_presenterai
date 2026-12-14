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
 * Scores a "sources" criterion in code, not by the model (0.9.1).
 *
 * When an activity gives learners a list of sources to cite, whether a learner
 * cited one is a matter of counting, and a model counts differently from one
 * run to the next. This reads the transcript against the list: which of the
 * assigned sources the speech names (by its author or organization, its
 * acronym, or its web address's name), and whether the sentence that names it
 * also gives a year. The count then maps to the five levels of the rubric the
 * same way every time.
 *
 * What it can't judge, it leaves alone: the top level also asks that the
 * sources support every main point, and this does not check that. A source
 * mentioned without its year counts as mentioned, not as cited with a year,
 * as the prompt's own sources rule has always said.
 *
 * Pure: no database, no globals. The learner-facing feedback is built in
 * feedback(), which is the only method that reads a language string.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class source_scoring {
    /** @var int The number of levels this scoring maps onto (a five level rubric). */
    public const LEVELS = 5;

    /** @var int How many sources count when the activity sets no minimum. */
    public const DEFAULT_REQUIRED = 3;

    /** @var string Words that don't count when an author's initials are made into an acronym. */
    private const SMALL_WORDS = 'of|for|and|the|in|on|at|to|a|an';

    /** @var string A year as a learner would say it, in digits. */
    private const YEAR_DIGITS = '/\b(?:19[89]\d|20[0-2]\d)\b/';

    /** @var string A year said in words ("twenty twenty four", "two thousand twenty two"). */
    private const YEAR_WORDS = '/\b(?:(?:nineteen|twenty)\s+(?:(?:ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen'
        . '|eighteen|nineteen)|(?:(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)(?:\s+(?:one|two|three|four|five'
        . '|six|seven|eight|nine))?)|(?:oh|zero)\s+(?:one|two|three|four|five|six|seven|eight|nine))'
        . '|two\s+thousand(?:\s+and)?\s+(?:(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen'
        . '|fifteen|sixteen|seventeen|eighteen|nineteen)|(?:twenty|thirty)(?:\s+(?:one|two|three|four|five|six|seven|eight'
        . '|nine))?))\b/';

    /** @var string A source given only as "studies show": credit is owed, but to no one. */
    private const VAGUE = '/\b(?:studies|research|researchers|experts|scientists|doctors|reports|surveys|statistics)\s+'
        . '(?:have\s+)?(?:show|shows|showed|say|says|said|suggest|suggests|found|find|finds|prove|proves)\b/';

    /**
     * Read a transcript against the assigned sources.
     *
     * @param string $transcript The speech's transcript.
     * @param string[] $sources The activity's sources, one citation per entry (sources::parse()).
     * @return array ['sources' => array[] of ['label' => string, 'cited' => bool, 'year' => bool],
     *     'cited' => int, 'withyear' => int, 'vague' => bool]
     */
    public static function analyse(string $transcript, array $sources): array {
        $sentences = self::sentences($transcript);
        $spaced = array_map([self::class, 'normalise'], $sentences);
        $joined = ' ' . implode(' | ', $spaced) . ' ';

        $out = [];
        $cited = 0;
        $withyear = 0;
        foreach (array_values($sources) as $source) {
            $keys = self::keys((string) $source);
            $entry = ['label' => self::label((string) $source), 'cited' => false, 'year' => false];
            foreach ($spaced as $i => $sentence) {
                if (!self::mentions(' ' . $sentence . ' ', $keys)) {
                    continue;
                }
                $entry['cited'] = true;
                if (self::has_year($sentences[$i])) {
                    $entry['year'] = true;
                    break;
                }
            }
            if ($entry['cited']) {
                $cited++;
                $withyear += $entry['year'] ? 1 : 0;
            }
            $out[] = $entry;
        }
        return [
            'sources' => $out,
            'cited' => $cited,
            'withyear' => $withyear,
            'vague' => preg_match(self::VAGUE, self::normalise($transcript)) === 1,
        ];
    }

    /**
     * The level a count of citations reaches, on the five level rubric.
     *
     * - Fewer than the required number cited: 2 (1 for none at all, unless the speech leans on a vague "studies show", which is 2).
     * - The required number cited, every one with its year: 5.
     * - The required number cited, one short of a year: 4. Two or more short: 3.
     *
     * Sources cited beyond the number required can stand in for ones given without a year.
     *
     * @param int $cited How many different assigned sources the speech names.
     * @param int $withyear How many of those it gives a year for.
     * @param int $required How many it must cite.
     * @param bool $vague Whether the speech makes a vague "studies show" kind of claim.
     * @return int 1 to 5.
     */
    public static function level(int $cited, int $withyear, int $required, bool $vague = false): int {
        $required = max(1, $required);
        if ($cited < $required) {
            return ($cited === 0 && !$vague) ? 1 : 2;
        }
        $short = max(0, $required - min($withyear, $cited));
        if ($short === 0) {
            return 5;
        }
        return $short === 1 ? 4 : 3;
    }

    /**
     * Whether a criterion flagged for code scoring can be scored in code for this activity.
     *
     * It needs the activity's sources and a five level criterion: the mapping
     * above only means something against five levels.
     *
     * @param array $criterion The resolved rubric criterion.
     * @param string[] $sources The assigned sources.
     * @return bool
     */
    public static function applies(array $criterion, array $sources): bool {
        return !empty($criterion['sources']) && empty($criterion['visual']) && !empty($sources)
            && (int) ($criterion['max_score'] ?? 0) === self::LEVELS;
    }

    /**
     * The scored criterion for a speech, or null when it can't be scored in code.
     *
     * Null when applies() is false.
     *
     * @param array $criterion The resolved rubric criterion.
     * @param string $transcript The transcript.
     * @param string[] $sources The assigned sources.
     * @param int $required How many the learner must cite, 0 for the default.
     * @return array|null ['name', 'score', 'feedback', 'assessed', 'level' => int, 'analysis' => array]
     */
    public static function score(array $criterion, string $transcript, array $sources, int $required): ?array {
        if (!self::applies($criterion + ['sources' => true], $sources)) {
            return null;
        }
        $required = $required > 0 ? $required : min(self::DEFAULT_REQUIRED, count($sources));
        $required = min($required, count($sources));
        $analysis = self::analyse($transcript, $sources);
        $level = self::level($analysis['cited'], $analysis['withyear'], $required, $analysis['vague']);
        return [
            'name' => (string) $criterion['name'],
            'score' => $level,
            'feedback' => self::feedback($analysis, $required, $level),
            'assessed' => true,
            'analysis' => $analysis,
        ];
    }

    /**
     * What the learner is told, from the count.
     *
     * @param array $analysis analyse()'s result.
     * @param int $required How many sources the learner had to cite.
     * @param int $level The level reached.
     * @return string
     */
    public static function feedback(array $analysis, int $required, int $level): string {
        $cited = [];
        $noyear = [];
        $missing = [];
        foreach ($analysis['sources'] as $entry) {
            if ($entry['cited']) {
                $cited[] = $entry['label'];
                if (!$entry['year']) {
                    $noyear[] = $entry['label'];
                }
            } else {
                $missing[] = $entry['label'];
            }
        }
        $a = (object) [
            'cited' => $analysis['cited'],
            'required' => $required,
            'names' => implode('; ', $cited),
            'noyear' => implode('; ', $noyear),
            'missing' => implode('; ', $missing),
            'level' => $level,
        ];
        if ($analysis['cited'] === 0) {
            return get_string($analysis['vague'] ? 'sources_fb_vague' : 'sources_fb_none', 'mod_presenterai', $a);
        }
        $text = get_string(
            $analysis['cited'] >= $required ? 'sources_fb_enough' : 'sources_fb_short',
            'mod_presenterai',
            $a
        );
        if (!empty($noyear)) {
            $text .= ' ' . get_string('sources_fb_noyear', 'mod_presenterai', $a);
        }
        if ($analysis['cited'] < $required && !empty($missing)) {
            $text .= ' ' . get_string('sources_fb_more', 'mod_presenterai', $a);
        }
        return $text;
    }

    /**
     * A short name for a source: its author or organization.
     *
     * @param string $source One citation, such as "Centers for Disease Control and Prevention. (2024). Sleep ... https://...".
     * @return string
     */
    public static function label(string $source): string {
        $author = self::author($source);
        return $author !== '' ? $author : trim(mb_substr($source, 0, 60));
    }

    /**
     * The phrases that mean this source when a learner says them aloud.
     *
     * The author or organization, the author with a trailing "and ..." dropped
     * ("Centers for Disease Control"), its initials when they make three or more
     * letters ("CDC"), and the names in its web address ("cdc", "medlineplus").
     * Each is normalised; a key made of one word has to be five or more letters
     * or be an acronym of three or more.
     *
     * @param string $source One citation.
     * @return string[] Normalised keys.
     */
    public static function keys(string $source): array {
        $keys = [];
        $author = self::author($source);
        if ($author !== '') {
            $phrase = self::normalise($author);
            $phrase = trim((string) preg_replace('/^the\s+/', '', $phrase));
            $keys[] = $phrase;
            // For example, "Centers for Disease Control and Prevention" is often said as "Centers for Disease Control".
            $pos = strrpos($phrase, ' and ');
            $short = ($pos !== false && substr_count($phrase, ' ') >= 4) ? substr($phrase, 0, $pos) : $phrase;
            if ($short !== $phrase) {
                $keys[] = $short;
            }
            foreach (array_unique([$phrase, $short]) as $name) {
                $letters = '';
                foreach (preg_split('/\s+/', $name) as $word) {
                    if ($word !== '' && !preg_match('/^(?:' . self::SMALL_WORDS . ')$/', $word)) {
                        $letters .= $word[0];
                    }
                }
                if (strlen($letters) >= 3) {
                    $keys[] = $letters;
                }
            }
        }
        if (preg_match_all('~https?://([^/\s]+)~i', $source, $m)) {
            foreach ($m[1] as $host) {
                $labels = explode('.', strtolower($host));
                array_pop($labels);
                foreach ($labels as $label) {
                    if (
                        !in_array($label, ['www', 'gov', 'org', 'com', 'edu', 'net', 'co', 'uk', 'health'], true)
                            && strlen($label) >= 3
                    ) {
                        $keys[] = $label;
                    }
                }
            }
        }
        $keys = array_values(array_unique(array_filter($keys, static function (string $key): bool {
            $key = trim($key);
            return strpos($key, ' ') !== false || strlen($key) >= 3;
        })));
        return $keys;
    }

    /**
     * The author or organization of a citation: the text before its "(year)".
     *
     * @param string $source One citation.
     * @return string '' when the citation has no recognisable author part.
     */
    private static function author(string $source): string {
        $source = trim($source);
        if (preg_match('/^(.+?)[.,]?\s*\((?:\d{4}[a-z]?|n\.d\.)\b/u', $source, $m)) {
            return trim($m[1], " .,;");
        }
        if (preg_match('/^(.+?)\.\s/u', $source, $m) && mb_strlen($m[1]) <= 120) {
            return trim($m[1], " .,;");
        }
        return '';
    }

    /**
     * Whether a normalised sentence names the source.
     *
     * @param string $padded The sentence, normalised and padded with a space each side.
     * @param string[] $keys keys()'s result.
     * @return bool
     */
    private static function mentions(string $padded, array $keys): bool {
        $condensed = str_replace(' ', '', $padded);
        foreach ($keys as $key) {
            if (strpos($padded, ' ' . $key . ' ') !== false) {
                return true;
            }
            // For example, "Medline Plus" for MedlinePlus: a long key may be heard as two words.
            if (strpos($key, ' ') === false && strlen($key) >= 8 && strpos($condensed, $key) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a sentence gives a year, in digits or in words.
     *
     * @param string $sentence One sentence of the transcript, as spoken.
     * @return bool
     */
    private static function has_year(string $sentence): bool {
        return preg_match(self::YEAR_DIGITS, $sentence) === 1
            || preg_match(self::YEAR_WORDS, self::normalise($sentence)) === 1;
    }

    /**
     * The transcript as sentences, keeping initials and "U.S." in one piece.
     *
     * @param string $text The transcript.
     * @return string[]
     */
    private static function sentences(string $text): array {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        // Dotted initials ("U.S.", "C.D.C.") keep their full stops out of the sentence splitting.
        $text = (string) preg_replace_callback('/(?<![\p{L}\p{N}])(?:\p{L}\.){2,}/u', static function (array $m): string {
            return str_replace('.', "\x01", $m[0]);
        }, $text);
        $parts = preg_split('/(?<=[.!?])\s+(?=[\p{Lu}\p{N}"“\'])|\s*\n+\s*/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim(str_replace("\x01", '.', $part));
            if ($part !== '') {
                $out[] = $part;
            }
        }
        return $out;
    }

    /**
     * Lower case, letters and digits only, single spaces; runs of three or more spoken letters joined ("n i h" to "nih").
     *
     * @param string $text Any text.
     * @return string
     */
    private static function normalise(string $text): string {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        $pattern = '/(?<![\p{L}\p{N}])(?:\p{L} ){2,}\p{L}(?![\p{L}\p{N}])/u';
        return (string) preg_replace_callback($pattern, static function (array $m): string {
            return str_replace(' ', '', $m[0]);
        }, $text);
    }
}
