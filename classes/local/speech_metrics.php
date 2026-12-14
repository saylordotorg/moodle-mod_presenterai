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
 * Pace, pauses and fillers, counted by software from a recording (0.9.1, D41).
 *
 * The audio Delivery call (D36) asks a model to listen for pace, pauses and
 * fillers, and on fluent voices it gave 4 or 5 nearly always, with nothing a
 * teacher could check. This class counts those three things the same way
 * every time, so the model is handed the numbers instead of estimating them,
 * and the score row keeps them.
 *
 * What is measured, exactly:
 *
 * - Speaking time: from the end of any silence at the very start of the audio
 *   to the start of any silence at the very end, as ffmpeg's silencedetect
 *   finds them (SILENCE_DB, MIN_PAUSE_SECONDS). The pauses inside are
 *   counted in it, as words per minute usually is. A leading or trailing
 *   silence shorter than MIN_PAUSE_SECONDS isn't detected, so isn't trimmed.
 *   The audio's length is the last time= ffmpeg reports while decoding, or
 *   the recording's durationseconds when it reports none.
 * - Pace: words in the transcript, not counting the filler sounds (um, uh,
 *   er, ah, hmm), per minute of speaking time.
 * - Pauses: every silence of at least MIN_PAUSE_SECONDS below SILENCE_DB
 *   inside the speaking time: how many, how many of them were at least
 *   LONG_PAUSE_SECONDS, their total and the longest.
 * - Fillers, from the transcript: the sounds um, uh, er, ah and hmm (and their
 *   spellings in FILLER_SOUNDS) wherever they appear, and the phrases "you
 *   know", "I mean" and "like" only where punctuation sets them off on both
 *   sides, as a filler is ("it was, like, late"; "You know, we"; ", I mean,").
 *   A "like" that compares or likes something, "do you know" and "what I
 *   mean is" are not counted, and neither is a filler phrase the transcript
 *   gave no commas. Transcription can
 *   miss a filler or a comma, so the count is a floor.
 *
 * Nothing here fails an attempt: without ffmpeg, a readable file or a
 * transcript, measure() returns null and the audio criteria are scored as
 * they were before 0.9.1.
 *
 * parse_silencedetect(), compute(), count_words() and count_fillers() are
 * pure, so the rules can be tested without ffmpeg.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speech_metrics {
    /** @var int The level, in dB below full scale, under which audio counts as silence. */
    public const SILENCE_DB = -35;

    /** @var float The shortest silence, in seconds, that counts as a pause. */
    public const MIN_PAUSE_SECONDS = 0.7;

    /** @var float A pause at least this long, in seconds, is also counted as a long one. */
    public const LONG_PAUSE_SECONDS = 2.0;

    /** @var float How close to the start or end of the audio, in seconds, a silence must touch to be leading or trailing. */
    public const EDGE_SECONDS = 0.05;

    /** @var int The shortest speaking time, in seconds, worth measuring. */
    public const MIN_SPEAKING_SECONDS = 10;

    /** @var string[] Filler sounds counted wherever they appear, as the transcript spells them. */
    public const FILLER_SOUNDS = ['um', 'umm', 'uhm', 'uh', 'uhh', 'er', 'erm', 'ah', 'hmm', 'hm'];

    /**
     * Measure a recording, or null when it can't be measured.
     *
     * @param string $path A readable local audio file.
     * @param string $transcript The recording's transcript.
     * @param int $durationseconds The recording's stored length, used when ffmpeg reports none.
     * @return array|null The metrics, as compute() returns them.
     */
    public static function measure(string $path, string $transcript, int $durationseconds): ?array {
        if (trim($transcript) === '' || transcription_source::ffmpeg_path() === '' || !is_readable($path)) {
            return null;
        }
        $filter = 'silencedetect=noise=' . self::SILENCE_DB . 'dB:d=' . self::MIN_PAUSE_SECONDS;
        $stderr = '';
        $code = transcription_source::run_ffmpeg(
            ['-nostdin', '-hide_banner', '-loglevel', 'info', '-i', $path, '-vn', '-af', $filter, '-f', 'null', '-'],
            $stderr
        );
        if ($code !== 0) {
            return null;
        }
        $parsed = self::parse_silencedetect($stderr);
        $total = $parsed['total'] > 0 ? $parsed['total'] : (float) $durationseconds;
        return self::compute($parsed['silences'], $total, $transcript);
    }

    /**
     * The silences and the audio's length from ffmpeg's silencedetect output. Pure.
     *
     * @param string $stderr What ffmpeg wrote to stderr.
     * @return array ['silences' => list of [start, end|null], 'total' => seconds, 0 when it reported none]
     */
    public static function parse_silencedetect(string $stderr): array {
        $silences = [];
        preg_match_all('~silence_(start|end): (-?[0-9.]+)~', $stderr, $matches, PREG_SET_ORDER);
        $open = null;
        foreach ($matches as $match) {
            $time = max(0.0, (float) $match[2]);
            if ($match[1] === 'start') {
                $open = $time;
            } else if ($open !== null) {
                $silences[] = [$open, $time];
                $open = null;
            }
        }
        if ($open !== null) {
            // A silence still open at the end of the file runs to the end.
            $silences[] = [$open, null];
        }
        $total = 0.0;
        if (preg_match_all('~time=(\d+):(\d+):(\d+(?:\.\d+)?)~', $stderr, $times, PREG_SET_ORDER)) {
            $last = end($times);
            $total = (int) $last[1] * 3600 + (int) $last[2] * 60 + (float) $last[3];
        }
        return ['silences' => $silences, 'total' => $total];
    }

    /**
     * The metrics from the silences, the audio's length and the transcript. Pure.
     *
     * @param array $silences List of [start, end|null] in seconds, in order.
     * @param float $total The audio's length in seconds.
     * @param string $transcript The transcript.
     * @return array|null ['words', 'speakingseconds', 'wpm', 'pauses', 'longpauses', 'pausetotal',
     *     'pauselongest', 'fillers', 'fillersperminute', 'fillerwords', 'minpause', 'longpause', 'silencedb'],
     *     or null when there's too little speech to measure.
     */
    public static function compute(array $silences, float $total, string $transcript): ?array {
        $start = 0.0;
        $end = $total;
        $inside = [];
        foreach ($silences as [$from, $to]) {
            $to = $to === null ? $total : min((float) $to, $total);
            $from = (float) $from;
            if ($from <= self::EDGE_SECONDS) {
                $start = max($start, $to);
            } else if ($to >= $total - self::EDGE_SECONDS) {
                $end = min($end, $from);
            } else if ($to > $from) {
                $inside[] = $to - $from;
            }
        }
        $speaking = $end - $start;
        $words = self::count_words($transcript);
        if ($speaking < self::MIN_SPEAKING_SECONDS || $words === 0) {
            return null;
        }
        $fillerwords = self::count_fillers($transcript);
        $fillers = array_sum($fillerwords);
        $minutes = $speaking / 60;
        $long = count(array_filter($inside, fn(float $p): bool => $p >= self::LONG_PAUSE_SECONDS));
        return [
            'words' => $words,
            'speakingseconds' => round($speaking, 1),
            'wpm' => (int) round($words / $minutes),
            'pauses' => count($inside),
            'longpauses' => $long,
            'pausetotal' => round(array_sum($inside), 1),
            'pauselongest' => round(empty($inside) ? 0.0 : max($inside), 1),
            'fillers' => $fillers,
            'fillersperminute' => round($fillers / $minutes, 1),
            'fillerwords' => $fillerwords,
            'minpause' => self::MIN_PAUSE_SECONDS,
            'longpause' => self::LONG_PAUSE_SECONDS,
            'silencedb' => self::SILENCE_DB,
        ];
    }

    /**
     * Words in a transcript, not counting the filler sounds. Pure.
     *
     * A word is a run of letters, digits, apostrophes or hyphens with at
     * least one letter or digit in it, so "2:00" and "twenty-one" are one
     * each and a lone dash is none.
     *
     * @param string $transcript The transcript.
     * @return int
     */
    public static function count_words(string $transcript): int {
        $count = 0;
        foreach (self::tokens($transcript) as $token) {
            if (!in_array($token, self::FILLER_SOUNDS, true)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * The fillers in a transcript, by the word or phrase counted. Pure.
     *
     * @param string $transcript The transcript.
     * @return array<string, int> Only the ones found, in the order of FILLER_SOUNDS then the phrases; the
     *     spellings of one sound (umm, uhm) are counted under its first spelling (um).
     */
    public static function count_fillers(string $transcript): array {
        $counts = [];
        $canonical = ['umm' => 'um', 'uhm' => 'um', 'uhh' => 'uh', 'erm' => 'er', 'hm' => 'hmm'];
        foreach (self::tokens($transcript) as $token) {
            if (in_array($token, self::FILLER_SOUNDS, true)) {
                $key = $canonical[$token] ?? $token;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $text = trim(\core_text::strtolower(str_replace(["\r\n", "\n", '’'], [' ', ' ', "'"], $transcript)));
        // Set off on both sides: a break (the start, a comma, a sentence end or a dash) before, and
        // punctuation after. So "it was, like, late", "you know, we" and ", I mean," count, and
        // "do you know", "now you know." without a break before, "what I mean is" and "I like it" don't.
        $before = '(?:^|[,.;:!?\x{2014}])\s*';
        $after = '\s*(?=[,.;:!?\x{2014}])';
        $phrases = [
            'you know' => '~' . $before . 'you know' . $after . '~u',
            'i mean' => '~' . $before . 'i mean' . $after . '~u',
            'like' => '~' . $before . 'like' . $after . '~u',
        ];
        foreach ($phrases as $key => $pattern) {
            $found = preg_match_all($pattern, $text);
            if ($found) {
                $counts[$key] = $found;
            }
        }
        return $counts;
    }

    /**
     * A stored metrics array, cleaned to its known numeric keys, or null when it isn't one.
     *
     * The score row keeps what compute() returned; this is what reads it back,
     * so nothing but numbers and filler words from the fixed list ever reach
     * a page.
     *
     * @param mixed $raw The 'metrics' value of a criterion.
     * @return array|null
     */
    public static function clean($raw): ?array {
        if (!is_array($raw) || !isset($raw['wpm']) || !is_numeric($raw['wpm'])) {
            return null;
        }
        $out = [];
        foreach (['words', 'wpm', 'pauses', 'longpauses', 'fillers', 'silencedb'] as $key) {
            $out[$key] = isset($raw[$key]) && is_numeric($raw[$key]) ? (int) $raw[$key] : 0;
        }
        foreach (['speakingseconds', 'pausetotal', 'pauselongest', 'fillersperminute', 'minpause', 'longpause'] as $key) {
            $out[$key] = isset($raw[$key]) && is_numeric($raw[$key]) ? round((float) $raw[$key], 1) : 0.0;
        }
        $words = [];
        $known = array_merge(self::FILLER_SOUNDS, ['you know', 'i mean', 'like']);
        foreach ((array) ($raw['fillerwords'] ?? []) as $word => $n) {
            if (in_array($word, $known, true) && is_numeric($n)) {
                $words[$word] = (int) $n;
            }
        }
        $out['fillerwords'] = $words;
        return $out;
    }

    /**
     * Lowercased word tokens. Pure.
     *
     * @param string $transcript The transcript.
     * @return string[]
     */
    private static function tokens(string $transcript): array {
        $text = \core_text::strtolower(str_replace('’', "'", $transcript));
        preg_match_all("~[\\p{L}\\p{N}'\\-:]*[\\p{L}\\p{N}][\\p{L}\\p{N}'\\-:]*~u", $text, $matches);
        return array_map(fn(string $t): string => trim($t, "'-:"), $matches[0]);
    }
}
