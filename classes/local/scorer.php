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

use mod_presenterai\local\ai\ai_exception;
use mod_presenterai\local\ai\client_interface;
use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\gemini_client;
use mod_presenterai\local\ai\gemini_stt_client;
use mod_presenterai\local\ai\json_parser;
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\ai\stt_client;
use mod_presenterai\local\ai\usage;
use mod_presenterai\local\vision\judge_unavailable_exception;
use mod_presenterai\local\vision\visual_pipeline;

/**
 * Turns a finished attempt into an AI score row.
 *
 * A port of SOLA's soapbox_scorer::score_recording() and the scoring half of
 * score_speech (classes/soapbox_scorer.php, classes/external/score_speech.php),
 * run from the score_recording adhoc task and never from a web request (D6).
 *
 * The order: transcribe (or reuse the stored transcript), ask slice 3 for the
 * visual evidence, resolve the rubric, drop the visual criteria unless the
 * evidence is usable, add the slides, call the scoring model, keep only the
 * criteria that were written into the prompt (the allowlist), let the visual
 * pipeline gate the learner facing visual strings, and save through
 * score_manager::save_ai_score(), which owns precedence over a teacher's row.
 *
 * The scoring call asks a Gemini model that takes it for the site's scoring
 * temperature (default 0), so the same transcript gets the same scores. A
 * reply cut off or unreadable at that temperature is tried once more at the
 * same temperature, and, if that fails too, once at the model's default,
 * because a model that is looping at temperature 0 fails the same way each
 * time (D39, D40).
 *
 * Failure has two shapes. A transient one (a 429, a 5xx, a timeout, the
 * plugin's own rate limiter, or the judge being unreachable) is thrown while
 * $mayretry is true, so the task manager runs the task again with backoff and
 * the row stays 'scoring'. Anything else, or a transient failure once the
 * retries are spent, fails the row with one mtrace line naming the recording
 * and the reason, never a key, a URL or the transcript.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scorer {
    /** @var int A transcript shorter than this has nothing to score, as in SOLA. */
    public const MIN_TRANSCRIPT_CHARS = 40;

    /** @var int Output tokens allowed for the scoring call. */
    public const MAX_TOKENS = 4096;

    /** @var int Seconds the scoring call may take. */
    public const TIMEOUT = 120;

    /** @var int Times a rate limited attempt is queued again after its retries run out, before it fails. */
    public const MAX_DEFERRALS = 3;

    /** @var string The scoring temperature used when the setting has never been saved (D39). */
    public const DEFAULT_TEMPERATURE = '0';

    /** @var string A scoringtemperature value, besides blank, that means the model's own default. */
    public const TEMPERATURE_MODEL_DEFAULT = 'default';

    /**
     * @var string The scoringtemperature setting's validation: blank, "default" in any case, or 0 to 2
     * with up to two decimals. No flags after the closing slash: admin_setting_configtext only treats
     * a type that ends in a slash as a pattern.
     */
    public const TEMPERATURE_PATTERN = '/^(?:|(?i:default)|[01](?:\.\d{1,2})?|2(?:\.0{1,2})?)\z/';

    /**
     * Score one recording.
     *
     * Acts only on a row that is 'uploaded' or 'scoring'. A rescore also acts
     * on 'scored' and 'failed', but never on an attempt a teacher has scored.
     * An owner without mod/presenterai:useai, or a site with no AI ready, leaves
     * the row as it is.
     *
     * @param int $recordingid The recording id.
     * @param bool $mayretry Whether a transient failure should be thrown for the task to retry.
     * @param bool $rescore Whether this was asked for from the grading screen.
     * @param int $deferrals How many times a rate limit has already deferred this attempt.
     * @return void
     */
    public static function score(int $recordingid, bool $mayretry, bool $rescore = false, int $deferrals = 0): void {
        try {
            [$rec, $instance, $course, , $ctx] = recording_manager::load($recordingid);
        } catch (\moodle_exception $e) {
            // The attempt or its activity was deleted after the task was queued.
            return;
        }

        $status = (string) $rec->status;
        $acts = [recording_manager::STATUS_UPLOADED, recording_manager::STATUS_SCORING];
        if ($rescore) {
            $acts[] = score_manager::RECORDING_STATUS_SCORED;
            $acts[] = recording_manager::STATUS_FAILED;
        }
        if (!in_array($status, $acts, true)) {
            return;
        }
        if ($rescore && score_manager::has_teacher_score((int) $rec->id)) {
            return;
        }
        if (!has_capability('mod/presenterai:useai', $ctx, (int) $rec->userid)) {
            return;
        }
        if (!route_resolver::ai_ready()) {
            self::settle($rec);
            return;
        }

        self::set_status($rec, recording_manager::STATUS_SCORING);

        try {
            self::run($rec, $instance, $course, $ctx, $mayretry);
        } catch (judge_unavailable_exception $e) {
            // The visual pipeline fails closed by itself on an outage a retry
            // can't fix, so this is a transient one, or a stray throw.
            if ($mayretry && $e->transient) {
                throw $e;
            }
            self::fail($rec, 'judge_unavailable');
        } catch (ai_exception $e) {
            if ($mayretry && $e->transient) {
                throw $e;
            }
            if ($e->reason === ai_exception::RATE_LIMITED && $deferrals < self::MAX_DEFERRALS) {
                // The backoff (about 31 minutes) is shorter than the scoring
                // window (an hour), so failing here would fail an attempt the
                // limiter would have let through later. Queue it again for
                // when the window ends; the row stays 'scoring'.
                \mod_presenterai\task\score_recording::queue(
                    $recordingid,
                    $rescore,
                    time() + max(60, $e->retryafter),
                    $deferrals + 1
                );
                mtrace('PresenterAI scoring: recording ' . (int) $rec->id . ' is rate limited; queued again.');
                return;
            }
            self::fail($rec, $e->reason, (string) $e->debuginfo);
        } catch (\Throwable $e) {
            self::fail($rec, self::short_class($e));
        }
    }

    /**
     * The scoring work, which throws on any failure.
     *
     * @param \stdClass $rec The recording row.
     * @param \stdClass $instance The presenterai row.
     * @param \stdClass $course The course row.
     * @param \context_module $ctx The activity's module context.
     * @param bool $mayretry Passed to the visual pipeline, which throws on a judge outage only while retries remain.
     * @return void
     */
    private static function run(
        \stdClass $rec,
        \stdClass $instance,
        \stdClass $course,
        \context_module $ctx,
        bool $mayretry
    ): void {
        $userid = (int) $rec->userid;

        $transcript = self::transcript($rec, $instance);
        if (\core_text::strlen($transcript) < self::MIN_TRANSCRIPT_CHARS) {
            throw new ai_exception('bad_response', false, 'The transcript is too short to score.');
        }

        $evidence = self::evidence($rec, $instance, $ctx);
        $evidenceok = ($evidence['state'] ?? '') === visual_pipeline::EVIDENCE_OK;

        // The visual criteria are only put in the prompt, and so only allowed
        // into the score, when there's usable evidence for them.
        $rubric = rubric_manager::resolve($instance, $ctx);
        $prompted = [];
        foreach ($rubric['criteria'] as $criterion) {
            if (!empty($criterion['visual']) && !$evidenceok) {
                continue;
            }
            $prompted[rubric_manager::normalise_name((string) $criterion['name'])] = $criterion;
        }
        if (empty($prompted)) {
            throw new ai_exception('bad_response', false, 'No criterion left to score.');
        }

        // Before the slides and the visual block, so an attempt with nothing for the model to score
        // fails without any AI call, as it always has.
        if (empty(self::split_code_scored($prompted, $instance)['asked'])) {
            throw new ai_exception('bad_response', false, 'No criterion left to score.');
        }

        $slides = slide_context::build($rec, $instance, $ctx, $course);
        $visualblock = '';
        if ($evidenceok) {
            $visualscored = (int) ($instance->visualscored ?? 0) === 1;
            $visualnames = [];
            foreach ($prompted as $criterion) {
                if (!empty($criterion['visual'])) {
                    $visualnames[] = (string) $criterion['name'];
                }
            }
            $visualblock = visual_pipeline::prompt_block(
                $evidence,
                $visualscored,
                visual_pipeline::language_name($userid),
                $visualnames
            );
        }

        $result = self::model_criteria([
            'instance' => $instance,
            'ctx' => $ctx,
            'prompted' => $prompted,
            'transcript' => $transcript,
            'prompt' => [
                'topictitle' => self::topic_title($rec),
                'durationseconds' => (int) ($rec->durationseconds ?? 0),
                'slides' => (string) $slides['text'],
                'visualblock' => $visualblock,
                'wantsummary' => $evidenceok && $visualblock !== '',
                'previous' => self::previous($rec, $instance),
            ],
            'userid' => $userid,
            'recordingid' => (int) $rec->id,
            'bucket' => 'score',
            'bucketmax' => rate_limiter::SCORE_MAX,
            'bucketwindow' => rate_limiter::SCORE_WINDOW,
        ]);
        $criteria = $result['criteria'];
        $decoded = $result['decoded'];
        // 0.9.0 (D36): criteria marked "judged from the audio" are scored again
        // from the recording's audio when the site allows it. It never fails
        // the attempt: without the audio they keep the transcript's score.
        // 1.0.1: with usable frames, the note lets Delivery count visible reading from notes.
        $criteria = audio_criteria::apply(
            $criteria,
            $prompted,
            $rec,
            $instance,
            $transcript,
            null,
            $evidenceok ? (string) ($evidence['note'] ?? '') : ''
        );
        // 0.10.0: the activity's active calibration, when it still applies, moves the AI's levels.
        $criteria = calibration::apply_to_criteria($criteria, $instance, $ctx);
        if (!self::enough_spoken_assessed($criteria)) {
            // Most likely the learner's own words told the model to drop their
            // weak criteria from the denominator. A teacher can grade it by hand.
            throw new ai_exception('too_few_assessed', false, 'The scoring response left too few spoken criteria assessed.');
        }

        $summary = isset($decoded['visual_summary']) && is_scalar($decoded['visual_summary'])
            ? self::model_text($decoded['visual_summary'])
            : '';
        $overall = isset($decoded['overall']) && is_scalar($decoded['overall']) ? self::model_text($decoded['overall']) : '';
        $tips = [];
        foreach ((array) ($decoded['tips'] ?? []) as $tip) {
            if (is_scalar($tip) && self::model_text($tip) !== '') {
                $tips[] = self::model_text($tip);
            }
        }
        // The pipeline gates every learner facing string while the prompt
        // carried the raw note, not only the visual ones (D21).
        $out = visual_pipeline::finalise($criteria, $summary, $evidence, $rec, $instance, $ctx, $mayretry, $overall, $tips);
        // The pipeline may rewrite feedback and assessed. The allowlist and the
        // rubric's flags are applied again, so nothing it returns can widen them.
        $criteria = self::reapply_rubric((array) ($out['criteria'] ?? []), $prompted);
        if (empty($criteria)) {
            throw new ai_exception('bad_response', false, 'No criterion survived the visual feedback gate.');
        }

        $feedback = (string) ($out['overall'] ?? '');
        $visionnote = trim((string) $slides['visionnote']);
        if ($visionnote !== '') {
            $feedback = trim($feedback . "\n\n" . get_string('slide_design_note', 'mod_presenterai') . ' ' . $visionnote);
        }
        $tips = array_values(array_map('strval', (array) ($out['tips'] ?? [])));

        $summaryout = $out['visualsummary'] ?? null;
        score_manager::save_ai_score(
            $rec,
            $instance,
            $ctx,
            (int) $rubric['rubricid'],
            $criteria,
            $feedback,
            $tips,
            $summaryout === null ? null : (string) $summaryout,
            (string) ($out['visualstatus'] ?? '')
        );
    }

    /**
     * Split the prompted criteria into the ones scored in code and the ones the model is asked for.
     *
     * 0.9.1: a criterion flagged 'sources' is scored in code from the assigned sources
     * (source_scoring), so the model is not asked for it.
     *
     * @param array $prompted normalized name => resolved rubric criterion.
     * @param \stdClass $instance The presenterai row.
     * @return array ['bycode' => array, 'asked' => array], both normalized name => criterion.
     */
    public static function split_code_scored(array $prompted, \stdClass $instance): array {
        $sourcelist = sources::parse($instance->sources ?? null);
        $bycode = [];
        foreach ($prompted as $key => $criterion) {
            if (source_scoring::applies($criterion, $sourcelist)) {
                $bycode[$key] = $criterion;
            }
        }
        return ['bycode' => $bycode, 'asked' => array_diff_key($prompted, $bycode)];
    }

    /**
     * Ask the scoring model for the prompted criteria, and return them as they stand after the code-scored ones.
     *
     * The part of a scoring run that doesn't depend on a recording, so a calibration sample is
     * scored by the very same path as an attempt. It writes no score row.
     *
     * @param array $in instance (\stdClass), ctx (\context_module), prompted (normalised name => criterion),
     *     transcript (string), prompt (topictitle, durationseconds, slides, visualblock, wantsummary, previous),
     *     userid (int, for the usage row), recordingid (int, 0 for none), bucket (string), bucketmax (int),
     *     bucketwindow (int).
     * @return array ['criteria' => array[], 'decoded' => array]
     * @throws ai_exception
     */
    public static function model_criteria(array $in): array {
        $instance = $in['instance'];
        $ctx = $in['ctx'];
        $prompted = $in['prompted'];
        $transcript = $in['transcript'];
        $userid = (int) $in['userid'];
        $recordingid = (int) $in['recordingid'];

        $sourcelist = sources::parse($instance->sources ?? null);
        ['bycode' => $bycode, 'asked' => $asked] = self::split_code_scored($prompted, $instance);
        if (empty($asked)) {
            throw new ai_exception('bad_response', false, 'No criterion left to score.');
        }

        $prompt = scoring_prompt::build([
            'transcript' => $transcript,
            'criteria' => array_values($asked),
            'level' => (string) ($instance->speakinglevel ?? ''),
            'ptype' => (string) ($instance->ptype ?? ''),
            'topictitle' => $in['prompt']['topictitle'],
            'minseconds' => (int) ($instance->minseconds ?? 0),
            'maxseconds' => (int) ($instance->maxseconds ?? 0),
            'durationseconds' => $in['prompt']['durationseconds'],
            'slides' => $in['prompt']['slides'],
            'visualblock' => $in['prompt']['visualblock'],
            'wantsummary' => $in['prompt']['wantsummary'],
            'sources' => $sourcelist,
            'minsources' => sources::required($instance),
            'previous' => $in['prompt']['previous'],
            'guidance' => (string) ($instance->scoringguidance ?? ''),
        ]);

        $client = route_resolver::client_for(route_resolver::PURPOSE_SCORE);
        if ($client === null) {
            throw new ai_exception('not_configured', false);
        }
        if (rate_limiter::hit($in['bucket'], $userid, $in['bucketmax'], $in['bucketwindow'])) {
            throw self::rate_limited($in['bucket'], $userid, $in['bucketwindow']);
        }

        $opts = [
            'max_tokens' => self::MAX_TOKENS,
            'timeout' => self::TIMEOUT,
            'contextid' => (int) $ctx->id,
            'userid' => $userid,
        ];
        if ($client->supports_json_schema()) {
            $opts['schema'] = $prompt['schema'];
        }
        $temperature = self::temperature_for($client);
        if ($temperature !== null) {
            $opts['temperature'] = $temperature;
        }
        // One rate limiter hit above covers both calls when the fallback runs.
        $decoded = self::generate_scores($client, $prompt, $opts, (int) $instance->id, $recordingid, $userid);

        $criteria = self::allowlist($decoded['criteria'], $asked);
        if (empty($criteria)) {
            throw new ai_exception('bad_response', false, 'The scoring response named no rubric criterion.');
        }
        // A spoken criterion the reply left out is not assessed, so leaving one
        // out shrinks the denominator no more than marking it not assessed does,
        // and the guard below counts it (0.8.3).
        $criteria = self::fill_missing($criteria, $asked);
        $criteria = self::add_code_scored($criteria, $bycode, $prompted, $transcript, $sourcelist, sources::required($instance));

        return ['criteria' => $criteria, 'decoded' => $decoded];
    }

    /**
     * The site's scoring temperature, or null for the model's own default (D39).
     *
     * The setting is blank or "default" for the model's default, or a number
     * from 0 to 2. A value never saved reads as DEFAULT_TEMPERATURE, and
     * anything else stored there is treated as blank, so a bad value can't
     * reach a provider.
     *
     * @return float|null
     */
    public static function configured_temperature(): ?float {
        $value = get_config('mod_presenterai', 'scoringtemperature');
        $value = $value === false ? self::DEFAULT_TEMPERATURE : trim((string) $value);
        if ($value === '' || strcasecmp($value, self::TEMPERATURE_MODEL_DEFAULT) === 0) {
            return null;
        }
        if (preg_match(self::TEMPERATURE_PATTERN, $value) !== 1) {
            return null;
        }
        return (float) $value;
    }

    /**
     * The temperature to ask the scoring client for, or null to send none.
     *
     * Only a Gemini model that takes the option gets one: the consistency test
     * behind D39 was run on Gemini 3.1 Flash-Lite, and the other routes keep
     * their defaults.
     *
     * @param client_interface $client The scoring client.
     * @return float|null
     */
    public static function temperature_for(client_interface $client): ?float {
        if (!$client instanceof gemini_client || !$client->accepts_temperature()) {
            return null;
        }
        return self::configured_temperature();
    }

    /**
     * Whether a scoring failure at a set temperature is worth another call (D39, D40).
     *
     * A reply cut off at the output limit, or one that came back empty or
     * unreadable, may be the model looping, which at temperature 0 happens
     * again on every identical call. So does a 4xx that names temperature,
     * from a model that has stopped taking it. Everything else, a refusal, a
     * rate limit, a 5xx, a timeout, a missing key, is not about the sampling
     * and keeps its usual handling.
     *
     * The test is the reason only. Token counts aren't used: on a cut off
     * Gemini reply the reported output tokens can be far below the limit.
     *
     * @param ai_exception $e The failure.
     * @return bool
     */
    public static function retry_at_default_temperature(ai_exception $e): bool {
        if (in_array($e->reason, [ai_exception::TRUNCATED, ai_exception::BAD_RESPONSE], true)) {
            return true;
        }
        return $e->reason === ai_exception::HTTP_4XX && stripos((string) $e->debuginfo, 'temperature') !== false;
    }

    /**
     * Call the scoring model and decode its answer, with one fallback at the model's default temperature.
     *
     * Each call is a usage row, whether it succeeded or threw. The fallback
     * runs at most once, only when a temperature was set, and only for the
     * failures retry_at_default_temperature() names. If it fails too, its
     * failure is the one handled, as any scoring failure is.
     *
     * @param client_interface $client The scoring client.
     * @param array $prompt scoring_prompt::build()'s result.
     * @param array $opts The client options, perhaps with 'temperature'.
     * @param int $instanceid The presenterai id, for the usage row.
     * @param int $recordingid The recording id, for the usage row and the log.
     * @param int $userid The learner, for the usage row.
     * @return array The decoded answer, with a 'criteria' list.
     * @throws ai_exception
     */
    private static function generate_scores(
        client_interface $client,
        array $prompt,
        array $opts,
        int $instanceid,
        int $recordingid,
        int $userid
    ): array {
        try {
            return self::generate_once($client, $prompt, $opts, $instanceid, $recordingid, $userid);
        } catch (ai_exception $e) {
            if (!array_key_exists('temperature', $opts) || !self::retry_at_default_temperature($e)) {
                throw $e;
            }
            $first = $e;
        }
        // A refusal of the temperature itself can only be answered by dropping it. Any other failure is tried
        // once more at the same temperature first: a one-off failure then still gets a repeatable score (D40).
        if (!self::temperature_refused($first)) {
            mtrace('PresenterAI scoring: recording ' . $recordingid . ' got no usable reply at temperature '
                . (float) $opts['temperature'] . ' (' . clean_param($first->reason, PARAM_ALPHANUMEXT)
                . '); trying once more at the same temperature.');
            try {
                return self::generate_once($client, $prompt, $opts, $instanceid, $recordingid, $userid);
            } catch (ai_exception $e) {
                if (!self::retry_at_default_temperature($e)) {
                    throw $e;
                }
            }
        }
        mtrace('PresenterAI scoring: recording ' . $recordingid . ' got no usable reply at temperature '
            . (float) $opts['temperature'] . '; trying once at the model default.');
        unset($opts['temperature']);
        return self::generate_once($client, $prompt, $opts, $instanceid, $recordingid, $userid);
    }

    /**
     * Whether a failure is the model refusing the temperature parameter itself.
     *
     * @param ai_exception $e The failure.
     * @return bool
     */
    private static function temperature_refused(ai_exception $e): bool {
        return $e->reason === ai_exception::HTTP_4XX && stripos((string) $e->debuginfo, 'temperature') !== false;
    }

    /**
     * One scoring call: generate, record the usage, decode.
     *
     * @param client_interface $client The scoring client.
     * @param array $prompt scoring_prompt::build()'s result.
     * @param array $opts The client options.
     * @param int $instanceid The presenterai id.
     * @param int $recordingid The recording id.
     * @param int $userid The learner.
     * @return array The decoded answer.
     * @throws ai_exception
     */
    private static function generate_once(
        client_interface $client,
        array $prompt,
        array $opts,
        int $instanceid,
        int $recordingid,
        int $userid
    ): array {
        try {
            $raw = $client->generate_text($prompt['system'], $prompt['user'], $opts);
        } finally {
            // A call that threw, or whose answer won't parse, still cost the prompt.
            usage::record($client, usage::ACTION_SCORE, $instanceid, $recordingid, $userid);
        }

        $decoded = json_parser::decode_object((string) $raw, ['criteria']);
        if ($decoded === null || !is_array($decoded['criteria'])) {
            throw new ai_exception('bad_response', false, 'The scoring response was not the expected JSON.');
        }
        return $decoded;
    }

    /**
     * The learner's own previous released score at this activity, for the prompt (0.8.0, D33), or null.
     *
     * Nothing is passed when the gradebook hides the learner's grade from
     * them, for the same reason a held score isn't: the new feedback mustn't
     * tell them a result the course is holding back.
     *
     * @param \stdClass $rec The recording row being scored.
     * @param \stdClass $instance The presenterai row.
     * @return array|null ['pct' => float, 'tips' => string[]], or null.
     */
    public static function previous(\stdClass $rec, \stdClass $instance): ?array {
        $previous = score_manager::previous_released($rec);
        if ($previous === null || gradebook::hidden_from($instance, (int) $rec->userid)) {
            return null;
        }
        return ['pct' => $previous['pct'], 'tips' => $previous['tips']];
    }

    /**
     * Keep only the model's criteria that were written into the prompt, in the stored shape.
     *
     * Names are matched by rubric_manager::normalise_name() and stored as the
     * rubric spells them. max_score, visual and counts come from the rubric,
     * never from the model. A name returned twice keeps its first entry.
     *
     * assessed is coerced once, here, in the learner's favor for the spoken
     * criteria: an absent flag means assessed, so a model that ignores the
     * field marks as it did before the flag existed, and any falsy value means
     * not assessed. A visual criterion is the other way round (D23): an absent
     * flag means not assessed, so the model can't put a body language mark into
     * the record by leaving the flag out.
     *
     * @param array $returned The model's criteria list.
     * @param array $prompted normalized name => resolved rubric criterion, for those in the prompt.
     * @return array[] A list of ['name', 'score', 'max_score', 'feedback', 'assessed', 'visual', 'counts'].
     */
    public static function allowlist(array $returned, array $prompted): array {
        $out = [];
        foreach ($returned as $entry) {
            if (is_object($entry)) {
                $entry = (array) $entry;
            }
            if (!is_array($entry) || !isset($entry['name']) || !is_scalar($entry['name'])) {
                continue;
            }
            $key = rubric_manager::normalise_name((string) $entry['name']);
            if (!isset($prompted[$key]) || isset($out[$key])) {
                continue;
            }
            $def = $prompted[$key];
            $visual = !empty($def['visual']);
            $max = max(1, (int) $def['max_score']);
            $score = isset($entry['score']) && is_numeric($entry['score']) ? (int) round((float) $entry['score']) : 0;

            if (!array_key_exists('assessed', $entry) || $entry['assessed'] === null) {
                $assessed = !$visual;
            } else {
                $assessed = self::truthy($entry['assessed']);
            }

            $out[$key] = [
                'name' => (string) $def['name'],
                'score' => max(0, min($max, $score)),
                'max_score' => $max,
                'feedback' => is_scalar($entry['feedback'] ?? null) ? self::model_text($entry['feedback']) : '',
                'assessed' => $assessed,
                'visual' => $visual,
                'counts' => !empty($def['counts']),
            ];
        }
        return array_values($out);
    }

    /**
     * Put the criteria scored in code among the model's, in rubric order (0.9.1).
     *
     * @param array $criteria The allowlisted criteria for the ones the model scored.
     * @param array $bycode normalized name => resolved rubric criterion, the ones scored in code.
     * @param array $prompted normalized name => resolved rubric criterion, all of them.
     * @param string $transcript The transcript.
     * @param string[] $sourcelist The assigned sources.
     * @param int $required How many of them the learner must cite.
     * @return array[] The criteria, in the order of $prompted.
     */
    private static function add_code_scored(
        array $criteria,
        array $bycode,
        array $prompted,
        string $transcript,
        array $sourcelist,
        int $required
    ): array {
        if (empty($bycode)) {
            return $criteria;
        }
        $bykey = [];
        foreach ($criteria as $criterion) {
            $bykey[rubric_manager::normalise_name((string) $criterion['name'])] = $criterion;
        }
        foreach ($bycode as $key => $def) {
            $result = source_scoring::score($def, $transcript, $sourcelist, $required);
            $bykey[$key] = [
                'name' => (string) $def['name'],
                'score' => (int) $result['score'],
                'max_score' => max(1, (int) $def['max_score']),
                'feedback' => (string) $result['feedback'],
                'assessed' => true,
                'visual' => false,
                'counts' => !empty($def['counts']),
            ];
        }
        $out = [];
        foreach (array_keys($prompted) as $key) {
            if (isset($bykey[$key])) {
                $out[] = $bykey[$key];
            }
        }
        return $out;
    }

    /**
     * Add every prompted spoken criterion the reply left out, as not assessed with a score of 0.
     *
     * The assessed only denominator means a criterion missing from the reply
     * leaves rawmax just as an unassessed one does. Without this, a learner who
     * tells the model, in their talk or on a slide, to return only the
     * criterion they did best on would get full marks on that one criterion,
     * because enough_spoken_assessed() only counted what came back. Visual
     * criteria are left as they are: an absent visual criterion already means
     * not assessed (D23).
     *
     * @param array $criteria The allowlisted criteria, as allowlist() returns them.
     * @param array $prompted normalized name => resolved rubric criterion, for those in the prompt.
     * @return array[] $criteria, then the missing spoken criteria in rubric order.
     */
    public static function fill_missing(array $criteria, array $prompted): array {
        $returned = [];
        foreach ($criteria as $criterion) {
            $returned[rubric_manager::normalise_name((string) $criterion['name'])] = true;
        }
        foreach ($prompted as $key => $def) {
            if (!empty($def['visual']) || isset($returned[$key])) {
                continue;
            }
            $criteria[] = [
                'name' => (string) $def['name'],
                'score' => 0,
                'max_score' => max(1, (int) $def['max_score']),
                'feedback' => '',
                'assessed' => false,
                'visual' => false,
                'counts' => !empty($def['counts']),
            ];
        }
        return array_values($criteria);
    }

    /**
     * A learner facing string from the model, trimmed, with escaped quotes undone.
     *
     * Now and then the model escapes a quote twice inside its JSON, so after
     * decoding the text still reads \"Slide 1,\" and the learner sees the
     * backslashes. A learner facing comment has no use for a backslash before a
     * quote, so this takes them out.
     *
     * @param mixed $value A scalar from the decoded response.
     * @return string
     */
    public static function model_text($value): string {
        return trim(str_replace(['\\"', "\\'"], ['"', "'"], (string) $value));
    }

    /**
     * Whether enough of the spoken criteria were assessed for the score to stand.
     *
     * The assessed only denominator means every criterion the model marks
     * "could not judge" leaves rawmax, so a learner who talks the model into
     * marking their weak criteria unassessed gets a higher percentage. Spoken
     * criteria are judged from a transcript at least 40 characters long, so
     * the model has little honest reason to drop many of them. At most half
     * (rounded down) may go; more than that fails the attempt, for a teacher
     * to grade, rather than letting the model shrink the denominator.
     *
     * @param array $criteria The allowlisted criteria.
     * @return bool
     */
    public static function enough_spoken_assessed(array $criteria): bool {
        $spoken = 0;
        $unassessed = 0;
        foreach ($criteria as $criterion) {
            if (!empty($criterion['visual'])) {
                continue;
            }
            $spoken++;
            if (empty($criterion['assessed'])) {
                $unassessed++;
            }
        }
        return $unassessed <= intdiv($spoken, 2);
    }

    /**
     * Re-apply the allowlist and the rubric's maxima and flags to the pipeline's output.
     *
     * A criterion with written levels also gets 'level', the label of the
     * level its score reached, when it was assessed with a score of 1 to 5.
     * A calibrated one keeps 'ai_score', 'calibrated' and 'calibrationid'.
     *
     * @param array $criteria The criteria visual_pipeline::finalise() returned.
     * @param array $prompted normalized name => resolved rubric criterion.
     * @return array[] The stored shape, with 'level' where there's one to name.
     */
    private static function reapply_rubric(array $criteria, array $prompted): array {
        $out = [];
        foreach ($criteria as $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_scalar($entry['name'])) {
                continue;
            }
            $key = rubric_manager::normalise_name((string) $entry['name']);
            if (!isset($prompted[$key]) || isset($out[$key])) {
                continue;
            }
            $def = $prompted[$key];
            $max = max(1, (int) $def['max_score']);
            $score = max(0, min($max, (int) ($entry['score'] ?? 0)));
            $assessed = ($entry['assessed'] ?? false) === true;
            $out[$key] = [
                'name' => (string) $def['name'],
                'score' => $score,
                'max_score' => $max,
                'feedback' => is_scalar($entry['feedback'] ?? null) ? (string) $entry['feedback'] : '',
                'assessed' => $assessed,
                'visual' => !empty($def['visual']),
                'counts' => !empty($def['counts']),
            ];
            // The label of the level reached, from the rubric and never from the
            // model, so the score row still names it if the rubric changes later.
            $label = rubric_manager::level_label($def, $score, $assessed);
            if ($label !== '') {
                $out[$key]['level'] = $label;
            }
            // Where an audio criterion's score came from (D36), set by audio_criteria only.
            $bases = [audio_criteria::BASIS_AUDIO, audio_criteria::BASIS_TRANSCRIPT];
            if (!empty($def['audio']) && in_array($entry['basis'] ?? null, $bases, true)) {
                $out[$key]['basis'] = $entry['basis'];
                $out[$key]['provisional'] = !empty($entry['provisional']);
            }
            // Calibration (0.10.0): the AI's own level, kept beside the adjusted score.
            if (($entry['calibrated'] ?? false) === true) {
                $out[$key]['ai_score'] = max(0, min($max, (int) ($entry['ai_score'] ?? 0)));
                $out[$key]['calibrated'] = true;
                if ((int) ($entry['calibrationid'] ?? 0) > 0) {
                    $out[$key]['calibrationid'] = (int) $entry['calibrationid'];
                }
            }
        }
        return array_values($out);
    }

    /**
     * The attempt's transcript, transcribing the media when there's none yet.
     *
     * A stored transcript is always reused, so a rescore after the media has
     * gone still works and nothing is paid for twice. Without one the media
     * must still exist (design 8.5: rescore stays possible, retranscribe does
     * not). The transcript is saved as soon as it's back, so a later failure
     * doesn't throw away what transcription cost.
     *
     * A recording longer than the activity allows fails with too_long: the
     * file is measured before any call, and on Gemini the audio tokens it
     * counted are checked after the call, for a file whose container lies.
     * Either way the row's length is corrected to the measure.
     *
     * @param \stdClass $rec The recording row, whose transcript and length are updated in place.
     * @param \stdClass $instance The presenterai row.
     * @return string The transcript.
     */
    private static function transcript(\stdClass $rec, \stdClass $instance): string {
        global $DB;

        $transcript = trim((string) ($rec->transcript ?? ''));
        if ($transcript !== '') {
            return $transcript;
        }
        if (empty($rec->storagekey)) {
            throw new ai_exception('bad_response', false, 'The media is gone and there is no transcript.');
        }
        $maxseconds = media_length::limit_seconds($instance);

        $stt = route_resolver::stt();
        if ($stt === null) {
            throw new ai_exception('not_configured', false);
        }
        $userid = (int) $rec->userid;
        if (rate_limiter::hit('transcribe', $userid, rate_limiter::TRANSCRIBE_MAX, rate_limiter::TRANSCRIBE_WINDOW)) {
            throw self::rate_limited('transcribe', $userid, rate_limiter::TRANSCRIBE_WINDOW);
        }

        // The separate audio track when there is one, else the recording, cut
        // into segments under the service's limit when it's needed and ffmpeg
        // is there to do it (transcription_source).
        $limit = 0;
        if ($stt->route() === 'openai') {
            $limit = stt_client::OPENAI_MAX_BYTES;
        } else if ($stt->route() === 'gemini') {
            $limit = gemini_audio_client::MAX_INLINE_BYTES;
        }
        try {
            $prepared = transcription_source::prepare($rec, $limit, $maxseconds);
        } catch (ai_exception $e) {
            if ($e->reason === ai_exception::TOO_LONG) {
                media_length::correct($rec, $e->seconds, true);
            }
            throw $e;
        }
        media_length::correct($rec, $prepared['seconds']);
        $texts = [];
        $model = $stt->model();
        // Summed over the segments: usage::record() alone sees only the last call.
        $tokens = ['prompttokens' => 0, 'completiontokens' => 0, 'audiotokens' => 0];
        try {
            foreach ($prepared['files'] as $file) {
                // The audio track is stored as WebM and labelled video/webm; it's audio.
                $mime = $prepared['source'] === transcription_source::SOURCE_AUDIO
                    ? gemini_audio_client::audio_mime($file['mime'])
                    : $file['mime'];
                $result = $stt->transcribe($file['path'], $mime);
                if ($stt instanceof gemini_stt_client) {
                    $last = $stt->last_usage();
                    foreach (array_keys($tokens) as $key) {
                        $tokens[$key] += (int) ($last[$key] ?? 0);
                    }
                }
                $model = (string) ($result['model'] ?? $model);
                $text = trim((string) ($result['text'] ?? ''));
                if ($text !== '') {
                    $texts[] = $text;
                }
            }
        } finally {
            if ($prepared['workdir'] !== '') {
                remove_dir($prepared['workdir']);
            }
        }

        // The backstop for a file whose container lies about its length:
        // Gemini counts a fixed number of audio tokens per second of what it
        // heard. The spend has happened, so it is logged first; the transcript
        // isn't saved, so nothing else is paid for on this attempt.
        $heard = $tokens['audiotokens'] > 0
            ? (int) ceil($tokens['audiotokens'] / gemini_audio_client::AUDIO_TOKENS_PER_SECOND)
            : null;
        $toolong = $heard !== null && $heard > $maxseconds;
        if ($toolong || $prepared['seconds'] === null) {
            media_length::correct($rec, $heard, $toolong);
        }
        $extra = [
            'route' => $stt->route(),
            'model' => $model,
            'audioseconds' => (int) ($rec->durationseconds ?? 0),
        ];
        if ($stt instanceof gemini_stt_client) {
            $extra += $tokens;
        }
        usage::record($stt, usage::ACTION_TRANSCRIBE, (int) $instance->id, (int) $rec->id, $userid, $extra);
        if ($toolong) {
            $e = ai_exception::for_reason(
                ai_exception::TOO_LONG,
                'Gemini counted ' . $tokens['audiotokens'] . ' audio tokens, about ' . $heard . ' seconds, over the '
                    . $maxseconds . ' second limit'
            );
            $e->seconds = $heard;
            throw $e;
        }

        // Segments are joined in the order they were cut.
        $transcript = trim(implode(' ', $texts));
        $DB->update_record('presenterai_recording', (object) [
            'id' => (int) $rec->id,
            'transcript' => $transcript,
            'timemodified' => time(),
        ]);
        $rec->transcript = $transcript;

        return $transcript;
    }

    /**
     * The visual evidence for this attempt, from slice 3's pipeline.
     *
     * The pipeline promises not to throw. If it does anyway the attempt is
     * scored on its spoken criteria, as for any other evidence failure.
     *
     * @param \stdClass $rec The recording row.
     * @param \stdClass $instance The presenterai row.
     * @param \context_module $ctx The activity's module context.
     * @return array ['state', 'note', 'confidence', 'unusable_frames']
     */
    private static function evidence(\stdClass $rec, \stdClass $instance, \context_module $ctx): array {
        try {
            return visual_pipeline::evidence($rec, $instance, $ctx, route_resolver::scoring_route());
        } catch (\Throwable $e) {
            return [
                'state' => visual_pipeline::EVIDENCE_UNAVAILABLE,
                'note' => '',
                'confidence' => 'low',
                'unusable_frames' => 0,
            ];
        }
    }

    /**
     * The attempt's topic title, or ''.
     *
     * @param \stdClass $rec The recording row.
     * @return string
     */
    public static function topic_title(\stdClass $rec): string {
        global $DB;

        if (empty($rec->topicid)) {
            return '';
        }
        return (string) $DB->get_field('presenterai_topic', 'title', ['id' => (int) $rec->topicid]);
    }

    /** @var string[] Failure reasons whose detail is the provider's error text, safe to log (see fail()). */
    private const LOGGED_DETAIL_REASONS = [
        ai_exception::BILLING, ai_exception::HTTP_4XX, ai_exception::HTTP_429, ai_exception::HTTP_5XX,
        ai_exception::TOO_LARGE, ai_exception::NETWORK, ai_exception::TIMEOUT, ai_exception::UNSAFE_ENDPOINT,
        ai_exception::CORE_DISABLED, ai_exception::NOT_CONFIGURED,
    ];

    /**
     * Mark the row failed, unless something else has scored it.
     *
     * An attempt that already has a score (a failed rescore, or a teacher who
     * scored it while the model was thinking) goes back to 'scored' instead,
     * because 'failed' takes an attempt out of the attempt count.
     *
     * @param \stdClass $rec The recording row.
     * @param string $reason A short reason for the log. Never a key, URL or transcript.
     * @param string $detail The provider's error text (ai_exception debuginfo), logged with keys
     *     redacted and cut to 400 characters. Never learner content.
     * @return void
     */
    private static function fail(\stdClass $rec, string $reason, string $detail = ''): void {
        if (score_manager::current_score((int) $rec->id) !== null) {
            self::set_status($rec, score_manager::RECORDING_STATUS_SCORED);
        } else {
            self::set_status($rec, recording_manager::STATUS_FAILED);
        }
        $reason = clean_param($reason, PARAM_ALPHANUMEXT);
        // The provider's own words say why (HTTP 402 out of credit, a revoked key, a
        // retired model); the reason code alone does not. Only failures that came
        // from an HTTP status or the transport carry them: a reply that did not
        // parse may hold the model's text, which can quote the learner. Keys are
        // redacted again here in case a client let one through.
        if (!in_array($reason, self::LOGGED_DETAIL_REASONS, true)) {
            $detail = '';
        }
        $detail = trim(preg_replace('/AIza[0-9A-Za-z_\-]{20,}|sk-[0-9A-Za-z_\-]{20,}/', '[key]', $detail) ?? '');
        $detail = \core_text::substr(clean_param($detail, PARAM_NOTAGS), 0, 400);
        mtrace('PresenterAI scoring: recording ' . (int) $rec->id . ' was not scored (' . $reason . ')'
            . ($detail !== '' ? ': ' . $detail : '') . '.');
    }

    /**
     * Put a row left 'scoring' by an earlier run back to where it was, when AI is switched off.
     *
     * @param \stdClass $rec The recording row.
     * @return void
     */
    private static function settle(\stdClass $rec): void {
        if ((string) $rec->status !== recording_manager::STATUS_SCORING) {
            return;
        }
        $to = score_manager::current_score((int) $rec->id) !== null
            ? score_manager::RECORDING_STATUS_SCORED
            : recording_manager::STATUS_UPLOADED;
        self::set_status($rec, $to);
    }

    /**
     * Set the row's status, keeping the in-memory copy in step.
     *
     * @param \stdClass $rec The recording row.
     * @param string $status The new status.
     * @return void
     */
    private static function set_status(\stdClass $rec, string $status): void {
        global $DB;

        $DB->update_record('presenterai_recording', (object) [
            'id' => (int) $rec->id,
            'status' => $status,
            'timemodified' => time(),
        ]);
        $rec->status = $status;
    }

    /**
     * The rate_limited exception for a bucket, carrying how long its window has left.
     *
     * @param string $bucket The limiter bucket.
     * @param int $userid The learner.
     * @param int $window The bucket's window, seconds.
     * @return ai_exception
     */
    private static function rate_limited(string $bucket, int $userid, int $window): ai_exception {
        $e = ai_exception::for_reason(ai_exception::RATE_LIMITED, 'Over the ' . $bucket . ' limit.');
        $e->retryafter = rate_limiter::seconds_until_reset($bucket, $userid, $window);
        return $e;
    }

    /**
     * Whether a model's flag means yes. Strings like "false" and "0" mean no.
     *
     * @param mixed $value The value.
     * @return bool
     */
    private static function truthy($value): bool {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes'], true);
        }
        return (bool) $value;
    }

    /**
     * An exception's class name without its namespace, for a log line.
     *
     * @param \Throwable $e The exception.
     * @return string
     */
    private static function short_class(\Throwable $e): string {
        $parts = explode('\\', get_class($e));
        return (string) end($parts);
    }
}
