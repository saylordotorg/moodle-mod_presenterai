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
 * The comparison on the "Calibrate scoring" page: for each criterion, how the AI's levels on the
 * samples compare with the instructors', and which adjustment table, if any, is reliable enough to offer.
 *
 * What build() returns is what the page shows and what Apply saves, so the numbers here decide what
 * changes learners' grades. Two queries' worth of reading however many samples there are.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration_report {
    /** @var int Fewest samples at the top level before the page stops warning that it is thin. */
    private const MIN_AT_TOP = 2;

    /** @var int Fewest samples a rater level needs at one AI level to count as a real disagreement. */
    private const MIN_MIXED = 2;

    /**
     * Compare the AI's scores on the samples with the instructors' scores.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return array ['available' => bool, 'samples' => int, 'stale' => int, 'pending' => int,
     *     'criteria' => array[]]. 'available' is false on Moodle core AI, where nothing is offered.
     *     'samples' counts usable, scored samples from the current model and rubric that have a mark. 'stale'
     *     counts usable, scored samples with a mark that were scored on another route or model, or under
     *     another rubric hash or none (calibration_samples::is_current(); left out). 'pending' counts
     *     usable samples still being written or scored. 'criteria' has one entry per eligible criterion in
     *     rubric order: key, name, max, n (pairs), gap, exact, raterlevels, fewtop, raterspread, table,
     *     before, after, offered, mixed, audio, visual. A visual criterion's pair counts only on a real
     *     attempt scored under the visual key now (calibration::visual_key()). 'raterspread' is taken over
     *     the samples that made a pair, so it matches 'n'. 'offered' needs calibration to be available,
     *     calibration_fit::offered(), and
     *     the rounded 'after' to be lower than the rounded 'before', so the page can't show equal errors
     *     beside an offered table. 'mixed' lists an AI level when at least two rater levels each have two
     *     or more samples there; its 'levels' shows every rater level seen at that AI level.
     */
    public static function build(\stdClass $instance, \context $ctx): array {
        $available = calibration::available();
        $eligible = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
        $model = calibration::current_model();
        $hash = calibration::rubric_hash($eligible, $instance);
        $audio = calibration::audio_model_key(calibration::current_audio_model());
        $visual = calibration::visual_key($eligible, $instance);

        $samples = [];
        $staleids = [];
        $pending = 0;
        foreach (calibration_samples::list((int) $instance->id) as $sample) {
            if (!$sample->usable) {
                continue;
            }
            if (in_array($sample->aistatus, [calibration_samples::STATUS_GENERATING, calibration_samples::STATUS_PENDING], true)) {
                $pending++;
            }
            if ($sample->aistatus !== calibration_samples::STATUS_SCORED) {
                continue;
            }
            if (!calibration_samples::is_current($sample, $model, $hash, $audio, $visual)) {
                $staleids[] = (int) $sample->id;
                continue;
            }
            $entries = self::ai_entries((string) $sample->aiscores);
            if ($entries !== null) {
                $samples[(int) $sample->id] = [
                    'kind' => (string) $sample->kind,
                    'audiomodel' => (string) ($sample->audiomodel ?? ''),
                    'visualkey' => (string) ($sample->visualkey ?? ''),
                    'entries' => $entries,
                ];
            }
        }

        $marks = calibration_samples::marks(array_merge(array_keys($samples), $staleids));
        $samples = array_intersect_key($samples, $marks);
        $stale = count(array_intersect_key(array_flip($staleids), $marks));

        $criteria = [];
        foreach ($eligible as $key => $criterion) {
            $criteria[] = self::criterion((string) $key, $criterion, $samples, $marks, $available, $audio, $visual);
        }
        return [
            'available' => $available,
            'samples' => count($samples),
            'stale' => $stale,
            'pending' => $pending,
            'criteria' => $criteria,
        ];
    }

    /**
     * The adjustment tables to save: those the report offers and the instructor ticked.
     *
     * @param array $report As build() returns it.
     * @param string[] $keys The normalised criterion names that were ticked.
     * @return array normalised name => table (AI level => reported level).
     */
    public static function tables_to_apply(array $report, array $keys): array {
        $out = [];
        $keys = array_map('strval', $keys);
        foreach ($report['criteria'] ?? [] as $criterion) {
            if (!empty($criterion['offered']) && in_array((string) $criterion['key'], $keys, true)) {
                $out[(string) $criterion['key']] = $criterion['table'];
            }
        }
        return $out;
    }

    /**
     * A sample's AI score entries by normalised criterion name.
     *
     * @param string $json The stored aiscores.
     * @return array[]|null normalised name => entry, the first entry for a name; null when it isn't a list.
     */
    private static function ai_entries(string $json): ?array {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }
        $out = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_string($entry['name'])) {
                continue;
            }
            $out[rubric_manager::normalise_name($entry['name'])] ??= $entry;
        }
        return $out;
    }

    /**
     * One criterion's row of the report.
     *
     * @param string $key The normalised name.
     * @param array $criterion The resolved criterion.
     * @param array[] $samples sample id => ['kind' => string, 'audiomodel' => string, 'visualkey' => string,
     *     'entries' => AI entries by normalised name].
     * @param array $marks sample id => mark rows.
     * @param bool $available Whether calibration can be used at all.
     * @param string $audiomodel calibration::audio_model_key() of the audio model now.
     * @param string $visualkey calibration::visual_key() now.
     * @return array The criterion's entry, as build() documents.
     */
    private static function criterion(
        string $key,
        array $criterion,
        array $samples,
        array $marks,
        bool $available,
        string $audiomodel,
        string $visualkey
    ): array {
        $max = max(1, (int) ($criterion['max_score'] ?? 0));
        $audio = !empty($criterion['audio']);
        $visual = !empty($criterion['visual']);
        if ($visual) {
            // Only real attempts whose visual pass ran under the key now.
            $samples = array_filter(
                $samples,
                fn(array $sample): bool => $visualkey !== ''
                    && $sample['kind'] === calibration_samples::KIND_ATTEMPT
                    && $sample['visualkey'] === $visualkey
            );
        }
        [$pairs, $spread] = self::collect($key, $max, $audio ? $audiomodel : null, $samples, $marks);

        $gap = 0.0;
        $exact = 0;
        foreach ($pairs as $pair) {
            $gap += $pair['ai'] - $pair['human'];
            if ($pair['ai'] === calibration_fit::round_toward($pair['human'], $pair['ai'])) {
                $exact++;
            }
        }
        $loo = calibration_fit::leave_one_out($pairs, $max);
        $before = round($loo['before'], 2);
        $after = round($loo['after'], 2);
        $levels = self::level_counts($pairs, $max);

        return [
            'key' => $key,
            'name' => (string) $criterion['name'],
            'max' => $max,
            'n' => count($pairs),
            'gap' => $pairs ? round($gap / count($pairs), 2) : 0.0,
            'exact' => $exact,
            'raterlevels' => $levels,
            'fewtop' => $levels[$max] < self::MIN_AT_TOP,
            'raterspread' => $spread ? round(array_sum($spread) / count($spread), 2) : null,
            'table' => calibration_fit::fit($pairs, $max),
            'before' => $before,
            'after' => $after,
            'offered' => $available && $after < $before && calibration_fit::offered($pairs, $max),
            'mixed' => self::mixed($pairs),
            'audio' => $audio,
            'visual' => $visual,
        ];
    }

    /**
     * The pairs for one criterion, and each multi-rater sample's spread.
     *
     * @param string $key The normalised name.
     * @param int $max The criterion's top level.
     * @param string|null $audio For a criterion judged from audio, calibration::audio_model_key() of the audio
     *     model now: a pair counts only when the audio scored it and that model is the one now. Null otherwise.
     * @param array[] $samples sample id => ['kind' => string, 'audiomodel' => string, 'visualkey' => string,
     *     'entries' => AI entries by normalised name].
     * @param array $marks sample id => mark rows.
     * @return array [list of ['ai' => int, 'human' => float], list of per-sample mean pairwise differences].
     */
    private static function collect(string $key, int $max, ?string $audio, array $samples, array $marks): array {
        $pairs = [];
        $spread = [];
        foreach ($samples as $sampleid => $sample) {
            $entry = $sample['entries'][$key] ?? null;
            if ($entry === null || empty($entry['assessed']) || !calibration_samples::is_level($entry['score'] ?? null, $max)) {
                continue;
            }
            $audiomatch = $audio !== '' && $sample['audiomodel'] === $audio;
            if ($audio !== null && (!self::scored_from_audio($sample, $entry) || !$audiomatch)) {
                continue;
            }
            $raters = [];
            foreach ($marks[$sampleid] as $mark) {
                if (calibration_samples::is_level($mark->levels[$key] ?? null, $max)) {
                    $raters[] = (int) $mark->levels[$key];
                }
            }
            if (!$raters) {
                continue;
            }
            $pairs[] = ['ai' => (int) $entry['score'], 'human' => calibration_fit::median($raters)];
            if (count($raters) >= 2) {
                $spread[] = self::mean_pair_difference($raters);
            }
        }
        return [$pairs, $spread];
    }

    /**
     * Whether an AI entry is a real attempt's score that came from the audio.
     *
     * @param array $sample ['kind' => string, ...].
     * @param array $entry The AI's entry.
     * @return bool
     */
    private static function scored_from_audio(array $sample, array $entry): bool {
        return $sample['kind'] === calibration_samples::KIND_ATTEMPT
            && ($entry['basis'] ?? null) === audio_criteria::BASIS_AUDIO;
    }

    /**
     * The mean absolute difference between each pair of raters.
     *
     * @param int[] $levels Two or more raters' levels.
     * @return float
     */
    private static function mean_pair_difference(array $levels): float {
        $total = 0;
        $count = 0;
        $levels = array_values($levels);
        for ($i = 0; $i < count($levels); $i++) {
            for ($j = $i + 1; $j < count($levels); $j++) {
                $total += abs($levels[$i] - $levels[$j]);
                $count++;
            }
        }
        return $total / $count;
    }

    /**
     * How many samples the raters put at each level, counting every level from 1 to the maximum.
     *
     * @param array $pairs The criterion's pairs.
     * @param int $max The top level.
     * @return int[] level => count.
     */
    private static function level_counts(array $pairs, int $max): array {
        $counts = array_fill(1, $max, 0);
        foreach ($pairs as $pair) {
            $counts[calibration_fit::round_toward($pair['human'], $pair['ai'])]++;
        }
        return $counts;
    }

    /**
     * The AI levels given to speeches the raters scored at different levels: at least two rater levels
     * must each have two or more samples at that AI level, so one stray mark isn't a disagreement.
     *
     * @param array $pairs The criterion's pairs.
     * @return array[] A list of ['ai' => int, 'levels' => [rounded rater level => samples]], lowest AI level first.
     */
    private static function mixed(array $pairs): array {
        $byai = [];
        foreach ($pairs as $pair) {
            $level = calibration_fit::round_toward($pair['human'], $pair['ai']);
            $byai[$pair['ai']][$level] = ($byai[$pair['ai']][$level] ?? 0) + 1;
        }
        ksort($byai);
        $out = [];
        foreach ($byai as $ai => $levels) {
            $repeated = array_filter($levels, fn(int $count): bool => $count >= self::MIN_MIXED);
            if (count($repeated) > 1) {
                ksort($levels);
                $out[] = ['ai' => (int) $ai, 'levels' => $levels];
            }
        }
        return $out;
    }
}
