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

use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\json_parser;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\ai\usage;

/**
 * Scores the criteria marked "judged from the audio" by listening to the recording (0.9.0, D36).
 *
 * The main scoring call still scores every spoken criterion from the
 * transcript. Afterwards, when the site scores audio and the rubric marks a
 * criterion 'audio', this sends the recording's audio track to a Gemini model
 * with a prompt about those criteria only, and the score, feedback and
 * assessed flag it returns replace the transcript's for them. Each such
 * criterion then carries 'basis': 'audio' when the audio answer was used,
 * 'transcript' when it wasn't (no audio track, a file too large, a failed or
 * unusable reply), plus 'provisional' while the site marks audio scores so.
 *
 * Nothing here fails an attempt. The transcript's score is already there, so
 * any failure, transient or not, keeps it and says so; a retry would cost the
 * learner a wait for the same transcript score. The audio call is one per
 * scoring call, which the score limiter already counts, so it has no limiter
 * bucket of its own.
 *
 * Only audio is sent: the separate audio track, an audio only recording, or
 * audio extracted with ffmpeg. A video sent whole would be billed as video,
 * so without one of those the criterion stays on the transcript.
 *
 * 0.9.1 (D41): when the site measures audio (audiometrics, on by default) and
 * ffmpeg is set, the file sent is first measured by speech_metrics, the
 * numbers go into the audio prompt as MEASURED FACTS, and every marked
 * criterion stores them as 'metrics'. Without ffmpeg or a transcript the
 * call is made exactly as before, and the cron log says so.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class audio_criteria {
    /** @var string Scored from the audio. */
    public const BASIS_AUDIO = 'audio';

    /** @var string Marked for audio, but scored from the transcript. */
    public const BASIS_TRANSCRIPT = 'transcript';

    /** @var int Output tokens for the audio call. */
    public const MAX_TOKENS = 2048;

    /**
     * Whether audio scores are marked provisional. On unless an admin turned it off.
     *
     * @return bool
     */
    public static function provisional(): bool {
        $value = get_config('mod_presenterai', 'audioprovisional');
        return $value === false || (int) $value === 1;
    }

    /**
     * Whether the site measures pace, pauses and fillers for the audio call. On unless an admin turned it off.
     *
     * @return bool
     */
    public static function measures(): bool {
        $value = get_config('mod_presenterai', 'audiometrics');
        return $value === false || (int) $value === 1;
    }

    /**
     * The prompted criteria marked for audio, keyed as $prompted is. Pure.
     *
     * @param array $prompted normalized name => resolved rubric criterion.
     * @return array The subset with 'audio' set and 'visual' not.
     */
    public static function marked(array $prompted): array {
        return array_filter($prompted, fn(array $c): bool => !empty($c['audio']) && empty($c['visual']));
    }

    /**
     * Score the marked criteria from the audio, and put the result into the transcript's criteria.
     *
     * With audio scoring off for the site, or no criterion marked, the
     * criteria come back unchanged, with no basis, exactly as before 0.9.0.
     *
     * @param array $criteria The allowlisted criteria, as scorer::allowlist() and fill_missing() return them.
     * @param array $prompted normalized name => resolved rubric criterion.
     * @param \stdClass $rec The recording row.
     * @param \stdClass $instance The presenterai row.
     * @param string $transcript The transcript, for the model to name moments by.
     * @return array The criteria, the marked ones with 'basis' and 'provisional'.
     */
    public static function apply(array $criteria, array $prompted, \stdClass $rec, \stdClass $instance, string $transcript): array {
        $marked = self::marked($prompted);
        if (empty($marked) || (int) get_config('mod_presenterai', 'audioscoring') !== 1) {
            return $criteria;
        }
        $results = null;
        $metrics = null;
        try {
            $results = self::score_from_audio($marked, $rec, $instance, $transcript, $metrics);
        } catch (\Throwable $e) {
            $reason = $e instanceof \mod_presenterai\local\ai\ai_exception ? $e->reason : 'error';
            mtrace('PresenterAI scoring: recording ' . (int) $rec->id . ' audio criteria fell back to the transcript ('
                . clean_param($reason, PARAM_ALPHANUMEXT) . ').');
        }
        return self::merge($criteria, $marked, $results, self::provisional(), $metrics);
    }

    /**
     * Put the audio results into the criteria. Pure.
     *
     * @param array $criteria The allowlisted criteria.
     * @param array $marked normalized name => resolved rubric criterion, the ones marked for audio.
     * @param array|null $results normalized name => ['score', 'feedback', 'assessed'], or null when the audio wasn't used.
     * @param bool $provisional Whether to mark them provisional.
     * @param array|null $metrics speech_metrics' numbers for the recording (0.9.1), or null for none.
     * @return array
     */
    public static function merge(
        array $criteria,
        array $marked,
        ?array $results,
        bool $provisional,
        ?array $metrics = null
    ): array {
        $metrics = speech_metrics::clean($metrics);
        foreach ($criteria as $i => $criterion) {
            $key = rubric_manager::normalise_name((string) $criterion['name']);
            if (!isset($marked[$key])) {
                continue;
            }
            $result = $results[$key] ?? null;
            if ($result !== null) {
                $max = max(1, (int) ($criterion['max_score'] ?? $marked[$key]['max_score'] ?? 1));
                $criteria[$i]['score'] = max(0, min($max, (int) $result['score']));
                $criteria[$i]['assessed'] = (bool) $result['assessed'];
                if ($result['feedback'] !== '') {
                    $criteria[$i]['feedback'] = $result['feedback'];
                }
                if (!$criteria[$i]['assessed']) {
                    $criteria[$i]['score'] = 0;
                }
                $criteria[$i]['basis'] = self::BASIS_AUDIO;
            } else {
                $criteria[$i]['basis'] = self::BASIS_TRANSCRIPT;
            }
            $criteria[$i]['provisional'] = $provisional;
            if ($metrics !== null) {
                $criteria[$i]['metrics'] = $metrics;
            }
        }
        return $criteria;
    }

    /**
     * The model's answer, read into normalized name => ['score', 'feedback', 'assessed'], for the marked names only. Pure.
     *
     * @param string $raw The model's reply.
     * @param array $marked normalized name => resolved rubric criterion.
     * @return array|null Null when the reply isn't the expected JSON or names none of them.
     */
    public static function parse(string $raw, array $marked): ?array {
        $decoded = json_parser::decode_object($raw, ['criteria']);
        if ($decoded === null || !is_array($decoded['criteria'])) {
            return null;
        }
        $out = [];
        foreach ($decoded['criteria'] as $entry) {
            if (is_object($entry)) {
                $entry = (array) $entry;
            }
            if (!is_array($entry) || !isset($entry['name']) || !is_scalar($entry['name'])) {
                continue;
            }
            $key = rubric_manager::normalise_name((string) $entry['name']);
            if (!isset($marked[$key]) || isset($out[$key]) || !isset($entry['score']) || !is_numeric($entry['score'])) {
                continue;
            }
            $assessed = $entry['assessed'] ?? true;
            if (is_string($assessed)) {
                $assessed = in_array(strtolower(trim($assessed)), ['true', '1', 'yes'], true);
            }
            $out[$key] = [
                'score' => (int) round((float) $entry['score']),
                'feedback' => is_scalar($entry['feedback'] ?? null) ? scorer::model_text($entry['feedback']) : '',
                'assessed' => (bool) $assessed,
            ];
        }
        return empty($out) ? null : $out;
    }

    /**
     * The audio call itself.
     *
     * @param array $marked normalized name => resolved rubric criterion, the ones marked for audio.
     * @param \stdClass $rec The recording row.
     * @param \stdClass $instance The presenterai row.
     * @param string $transcript The transcript.
     * @param array|null $metrics Set to speech_metrics' numbers when they were measured (0.9.1), null otherwise.
     * @return array|null The parsed results, or null when there's no client or no audio to send.
     */
    private static function score_from_audio(
        array $marked,
        \stdClass $rec,
        \stdClass $instance,
        string $transcript,
        ?array &$metrics
    ): ?array {
        $client = route_resolver::audio_client();
        if ($client === null || empty($rec->storagekey) && empty($rec->audiokey)) {
            return null;
        }
        $prepared = transcription_source::prepare($rec, gemini_audio_client::MAX_INLINE_BYTES);
        try {
            $isaudio = $prepared['source'] !== transcription_source::SOURCE_RECORDING || (string) ($rec->mode ?? '') === 'audio';
            if (!$isaudio || count($prepared['files']) !== 1) {
                return null;
            }
            $file = $prepared['files'][0];
            if (self::measures()) {
                $metrics = speech_metrics::measure($file['path'], $transcript, (int) ($rec->durationseconds ?? 0));
                if ($metrics === null) {
                    $why = transcription_source::ffmpeg_path() === '' ? 'no ffmpeg' : 'not measurable';
                    mtrace('PresenterAI scoring: recording ' . (int) $rec->id . ' audio criteria scored without measured '
                        . 'pace, pauses and fillers (' . $why . ').');
                }
            }
            $prompt = scoring_prompt::build_audio([
                'criteria' => array_values($marked),
                'level' => (string) ($instance->speakinglevel ?? ''),
                'transcript' => $transcript,
                'guidance' => (string) ($instance->scoringguidance ?? ''),
                'metrics' => $metrics,
            ]);
            try {
                $raw = $client->generate(
                    $prompt['system'],
                    $prompt['user'],
                    $file['path'],
                    gemini_audio_client::audio_mime($file['mime']),
                    ['max_tokens' => self::MAX_TOKENS, 'schema' => $prompt['schema']]
                );
            } finally {
                usage::record($client, usage::ACTION_AUDIO_SCORE, (int) $instance->id, (int) $rec->id, (int) $rec->userid, [
                    'audioseconds' => (int) ($rec->durationseconds ?? 0),
                ]);
            }
            return self::parse($raw, $marked);
        } finally {
            if ($prepared['workdir'] !== '') {
                remove_dir($prepared['workdir']);
            }
        }
    }
}
