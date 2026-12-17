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
 * How long a recording may be, and how long it really is.
 *
 * The length the browser sends at finalize is only a claim, and an over-long
 * file would be transcribed and scored at the site's cost. So before any AI
 * call the file itself is measured: by ffmpeg when an admin has set its path,
 * because decoding the audio gives the true length whatever the container
 * says, else by media_probe reading the container. Gemini's own count of audio
 * tokens is the backstop for a container that lies (scorer).
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class media_length {
    /** @var int Seconds over the activity's limit a recording may run, for a slow stop button and container rounding. */
    public const GRACE_SECONDS = 60;

    /** @var int A measured length closer than this to the stored one leaves the stored one alone. */
    public const CORRECT_AFTER_SECONDS = 2;

    /**
     * The longest recording this activity takes, in seconds, grace included.
     *
     * The activity's own limit, capped by the site's, plus GRACE_SECONDS. finalize
     * clamps the browser's claim to this, and transcription_source refuses a
     * file measured longer.
     *
     * @param \stdClass $instance The presenterai row.
     * @return int
     */
    public static function limit_seconds(\stdClass $instance): int {
        $maxseconds = (int) ($instance->maxseconds ?? 0);
        $configmax = config::max_recording_seconds();

        return ($maxseconds > 0 ? min($maxseconds, $configmax) : $configmax) + self::GRACE_SECONDS;
    }

    /**
     * Whether a failed attempt failed because it was too long.
     *
     * No reason is stored on the row, but finalize clamps the browser's
     * length to limit_seconds(), so a stored length over it can only be one
     * the server measured, and a too_long failure always stores its measure.
     * If a teacher raises the activity's limit, the attempt stops counting as
     * too long, which is right: it can then be rescored.
     *
     * @param \stdClass $rec The recording row.
     * @param \stdClass $instance The presenterai row.
     * @return bool
     */
    public static function failed_too_long(\stdClass $rec, \stdClass $instance): bool {
        return (string) ($rec->status ?? '') === recording_manager::STATUS_FAILED
            && (int) ($rec->durationseconds ?? 0) > self::limit_seconds($instance);
    }

    /**
     * A file's length in whole seconds, rounded up, or null when it can't be told.
     *
     * ffmpeg first, when there is one, decoding the audio to nowhere; if it
     * fails, or there is none, media_probe reads the container.
     *
     * @param string $path The file.
     * @return int|null
     */
    public static function measure(string $path): ?int {
        $seconds = null;
        if (transcription_source::ffmpeg_path() !== '') {
            $seconds = transcription_source::ffmpeg_seconds($path);
        }
        if ($seconds === null) {
            $seconds = media_probe::duration_seconds($path);
        }
        if ($seconds === null || !is_finite($seconds) || $seconds <= 0) {
            return null;
        }

        return (int) ceil($seconds);
    }

    /**
     * Store a measured length on the row when it differs from the stored one by more than CORRECT_AFTER_SECONDS.
     *
     * So teachers see the real length, and the usage log and the scoring
     * prompt use it. The in-memory row is kept in step.
     *
     * A too_long failure stores its measure whatever the difference, so
     * failed_too_long() can tell it from the stored length.
     *
     * @param \stdClass $rec The recording row, updated in place.
     * @param int|null $seconds The measured length, or null for unknown, which changes nothing.
     * @param bool $always Store it even when it is within CORRECT_AFTER_SECONDS.
     * @return void
     */
    public static function correct(\stdClass $rec, ?int $seconds, bool $always = false): void {
        global $DB;

        if ($seconds === null || $seconds <= 0 || $seconds === (int) ($rec->durationseconds ?? 0)) {
            return;
        }
        if (!$always && abs($seconds - (int) ($rec->durationseconds ?? 0)) <= self::CORRECT_AFTER_SECONDS) {
            return;
        }
        $DB->update_record('presenterai_recording', (object) [
            'id' => (int) $rec->id,
            'durationseconds' => $seconds,
            'timemodified' => time(),
        ]);
        $rec->durationseconds = $seconds;
    }
}
