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
use mod_presenterai\local\ai\rate_limiter;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\ai\usage;
use mod_presenterai\task\generate_calibration_samples;

/**
 * Writes sample speeches of three quality tiers for an instructor to score blind.
 *
 * The tier steers the prompt and goes no further: it is never stored on the sample or put in the
 * transcript, so the instructor's marks can't be anchored by it. A written sample is scored by the
 * same path as any other (calibration_samples::score()).
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calibration_generator {
    /** @var string[] The quality tiers, weakest first. */
    public const TIERS = ['weak', 'middling', 'strong'];

    /** @var int Speaking pace the target length is worked out at, words per minute. */
    public const WORDS_PER_MINUTE = 140;

    /** @var int The length asked for when the activity sets no limits, seconds. */
    private const DEFAULT_SECONDS = 180;

    /**
     * The tiers for a run: as even as possible, the extra ones going to middling and then weak, in random order.
     *
     * @param int $count How many samples.
     * @return string[] $count tiers.
     */
    public static function tiers_for(int $count): array {
        $count = max(0, $count);
        $each = intdiv($count, 3);
        $extra = $count % 3;
        $counts = [
            'weak' => $each + ($extra === 2 ? 1 : 0),
            'middling' => $each + ($extra >= 1 ? 1 : 0),
            'strong' => $each,
        ];
        $tiers = [];
        foreach ($counts as $tier => $n) {
            for ($i = 0; $i < $n; $i++) {
                $tiers[] = $tier;
            }
        }
        shuffle($tiers);
        return $tiers;
    }

    /**
     * The prompt for one speech.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @param string $tier One of TIERS.
     * @return array ['system' => string, 'user' => string]
     */
    public static function prompt(\stdClass $instance, \context $ctx, string $tier): array {
        $words = self::target_words($instance);
        $topic = self::sample_topic($instance);
        if ($topic === '') {
            $topic = \core_text::substr(trim((string) ($instance->name ?? '')), 0, scoring_prompt::MAX_TOPIC_CHARS);
        }
        $sources = sources::parse($instance->sources ?? null);
        $required = sources::required($instance);

        $user = prompt_text::get('prompt:cal_user', (object) [
            'type' => self::describe_type($instance),
            'topic' => $topic,
            'words' => $words,
            'minutes' => self::format_minutes($words),
        ]);
        if (!empty($sources)) {
            $user .= "\n\n" . prompt_text::get('prompt:cal_sources') . "\n- " . implode("\n- ", $sources);
            if ($required > 0) {
                $user .= "\n" . prompt_text::get('prompt:cal_sources_min', $required);
            }
        }
        $user .= "\n\n" . self::tier_text($tier);

        $rubric = self::rubric_lines($instance, $ctx);
        if ($rubric !== '') {
            $user .= "\n\n" . prompt_text::get('prompt:cal_rubric') . "\n" . $rubric;
        }
        $system = prompt_text::get('prompt:cal_system');
        return ['system' => $system, 'user' => $user];
    }

    /**
     * Write one sample's speech, store it and queue its scoring. On any failure the sample is set to failed.
     *
     * Costs one AI call. Checks the instructor's capability with their own id, because this runs as cron.
     *
     * @param \stdClass $sample The calibration sample row, in status generating.
     * @param \stdClass $instance The presenterai row.
     * @param \context_module $ctx The activity's context.
     * @param string $tier One of TIERS.
     * @return void
     */
    public static function generate(\stdClass $sample, \stdClass $instance, \context_module $ctx, string $tier): void {
        global $DB;

        $userid = (int) $sample->createdby;
        if (!has_capability('mod/presenterai:useai', $ctx, $userid)) {
            self::fail($sample, 'not allowed');
            return;
        }
        if (!calibration::available()) {
            self::fail($sample, 'unavailable on the core route');
            return;
        }
        $client = route_resolver::client_for(route_resolver::PURPOSE_SCORE);
        if ($client === null) {
            self::fail($sample, 'no model');
            return;
        }

        $prompt = self::prompt($instance, $ctx, $tier);
        $opts = [
            'max_tokens' => min(4096, 2 * self::target_words($instance) + 400),
            'timeout' => scorer::TIMEOUT,
            'contextid' => (int) $ctx->id,
            'userid' => $userid,
        ];
        try {
            try {
                $raw = $client->generate_text($prompt['system'], $prompt['user'], $opts);
            } finally {
                // A call that threw still cost the prompt.
                usage::record($client, usage::ACTION_CAL_GENERATE, (int) $instance->id, 0, $userid);
            }
        } catch (\Throwable $e) {
            self::fail($sample, $e instanceof ai_exception ? $e->reason : get_class($e));
            return;
        }

        $text = scorer::model_text($raw);
        if (\core_text::strlen($text) < scorer::MIN_TRANSCRIPT_CHARS) {
            self::fail($sample, 'short reply');
            return;
        }
        $DB->update_record('presenterai_calsample', (object) [
            'id' => $sample->id,
            'transcript' => $text,
            'durationseconds' => (int) round(count_words($text) / self::WORDS_PER_MINUTE * 60),
            'aistatus' => calibration_samples::STATUS_PENDING,
        ]);
        calibration_samples::queue_scoring((int) $sample->id, $userid);
    }

    /**
     * Start a run: placeholders now, the writing in a task.
     *
     * @param \stdClass $instance The presenterai row.
     * @param int $count How many samples; kept between 1 and calibration_samples::MAX_GENERATED.
     * @param int $userid The instructor.
     * @return int How many were started.
     * @throws \moodle_exception When scoring runs on the core AI route.
     * @throws ai_exception When AI isn't set up, or the instructor has asked for too many runs in an hour.
     */
    public static function start(\stdClass $instance, int $count, int $userid): int {
        if (!calibration::available()) {
            throw new \moodle_exception('calibration_unavailable_core', 'mod_presenterai');
        }
        if (!route_resolver::ai_ready()) {
            throw new ai_exception('not_configured', false);
        }
        $count = max(1, min(calibration_samples::MAX_GENERATED, $count));
        if (rate_limiter::hit('calgenerate', $userid, rate_limiter::CALGENERATE_MAX, rate_limiter::CALGENERATE_WINDOW)) {
            $e = ai_exception::for_reason(ai_exception::RATE_LIMITED, 'Over the calgenerate limit.');
            $e->retryafter = rate_limiter::seconds_until_reset('calgenerate', $userid, rate_limiter::CALGENERATE_WINDOW);
            throw $e;
        }
        $ids = calibration_samples::add_generated_placeholders((int) $instance->id, $count, $userid);
        generate_calibration_samples::queue($ids, self::tiers_for($count));
        return $count;
    }

    /**
     * Set a sample failed and say why, with no text of the speech.
     *
     * @param \stdClass $sample The sample row.
     * @param string $reason A short reason.
     * @return void
     */
    private static function fail(\stdClass $sample, string $reason): void {
        global $DB;

        $DB->set_field('presenterai_calsample', 'aistatus', calibration_samples::STATUS_FAILED, ['id' => $sample->id]);
        mtrace('PresenterAI calibration: sample ' . (int) $sample->id . ' was not written ('
            . clean_param($reason, PARAM_TEXT) . ').');
    }

    /**
     * The target length in words: the midpoint of the time limits at 140 words a minute, 3 minutes with none.
     *
     * @param \stdClass $instance The presenterai row.
     * @return int
     */
    private static function target_words(\stdClass $instance): int {
        $min = max(0, (int) ($instance->minseconds ?? 0));
        $max = max(0, (int) ($instance->maxseconds ?? 0));
        if ($min > 0 && $max > 0) {
            $seconds = intdiv($min + $max, 2);
        } else {
            $seconds = max($min, $max) ?: self::DEFAULT_SECONDS;
        }
        return max(20, (int) round($seconds / 60 * self::WORDS_PER_MINUTE));
    }

    /**
     * The topic a written sample is on: the activity's first topic's title, or '' when it has none.
     *
     * The generator writes on this topic (on the activity's name when it is ''), and the sample is scored
     * with it as the topic title, as an attempt on that topic would be.
     *
     * @param \stdClass $instance The presenterai row.
     * @return string
     */
    public static function sample_topic(\stdClass $instance): string {
        $topics = topic_manager::get_topics((int) $instance->id);
        if (empty($topics)) {
            return '';
        }
        return \core_text::substr(trim((string) reset($topics)->title), 0, scoring_prompt::MAX_TOPIC_CHARS);
    }

    /**
     * The kind of presentation and speaker, in a phrase.
     *
     * @param \stdClass $instance The presenterai row.
     * @return string
     */
    private static function describe_type(\stdClass $instance): string {
        $ptype = strtolower(trim((string) ($instance->ptype ?? '')));
        $type = in_array($ptype, ['persuasive', 'informative', 'practice', 'entertain'], true) ? $ptype : 'general';
        $phrase = $type === 'general'
            ? prompt_text::get('prompt:cal_type_general')
            : prompt_text::get('prompt:cal_type', $type);
        $level = rubric_manager::clean_level((string) ($instance->speakinglevel ?? ''));
        $esl = [
            rubric_manager::LEVEL_ESL_BEGINNER,
            rubric_manager::LEVEL_ESL_INTERMEDIATE,
            rubric_manager::LEVEL_ESL_ADVANCED,
        ];
        if (in_array($level, $esl, true)) {
            $phrase .= prompt_text::get('prompt:cal_esl', substr($level, 4));
        }
        return $phrase;
    }

    /**
     * A length in minutes, for the prompt.
     *
     * @param int $words The target words.
     * @return string
     */
    private static function format_minutes(int $words): string {
        $minutes = round($words / self::WORDS_PER_MINUTE, 1);
        return ($minutes == (int) $minutes ? (int) $minutes : $minutes) . ' ' . ($minutes == 1 ? 'minute' : 'minutes');
    }

    /**
     * What the tier asks of the speech.
     *
     * @param string $tier One of TIERS; anything else reads as middling.
     * @return string
     */
    private static function tier_text(string $tier): string {
        return prompt_text::get('prompt:cal_tier_' . (in_array($tier, self::TIERS, true) ? $tier : 'middling'));
    }

    /**
     * The rubric's spoken criteria for the prompt: each name with its top and bottom written level, by their own
     * scores, or its description.
     *
     * @param \stdClass $instance The presenterai row.
     * @param \context $ctx The activity's context.
     * @return string One criterion per line, or '' for none.
     */
    private static function rubric_lines(\stdClass $instance, \context $ctx): string {
        $lines = [];
        $eligible = calibration::eligible(rubric_manager::resolve($instance, $ctx)['criteria'], $instance);
        foreach ($eligible as $criterion) {
            if (!empty($criterion['visual'])) {
                // A written sample has no video, so a criterion judged from video is never scored on it.
                continue;
            }
            $line = '- ' . self::cap((string) $criterion['name']);
            $levels = rubric_manager::normalise_levels($criterion['levels'] ?? null);
            if ($levels !== null) {
                $top = reset($levels);
                $bottom = end($levels);
                $line .= ' | ' . (int) $top['score'] . ': ' . self::cap($top['label'] . ' ' . $top['description'])
                    . ' | ' . (int) $bottom['score'] . ': ' . self::cap($bottom['label'] . ' ' . $bottom['description']);
            } else if (trim((string) ($criterion['description'] ?? '')) !== '') {
                $line .= ': ' . self::cap((string) $criterion['description']);
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * Text from the rubric, trimmed and cut to the length the scoring prompt allows a stated topic.
     *
     * @param string $text The text.
     * @return string
     */
    private static function cap(string $text): string {
        return \core_text::substr(trim($text), 0, scoring_prompt::MAX_TOPIC_CHARS);
    }
}
