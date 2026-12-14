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

namespace mod_presenterai\local\ai;

use mod_presenterai\local\prompt_text;

/**
 * Transcription by a Gemini model (route 'gemini', 0.9.0, D37).
 *
 * The sttroute setting picks it. It sends the audio to Gemini's native API
 * (gemini_audio_client) with an instruction to transcribe verbatim, fillers
 * included, because the Delivery criterion and the scoring prompt both
 * care about fillers. The spoken language from sttlanguage goes in the
 * instruction, for the same reason it goes to Whisper (D34): an accent must
 * never be heard as another language.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gemini_stt_client implements stt_interface {
    /** @var gemini_audio_client The client that makes the call. */
    private gemini_audio_client $client;

    /**
     * Build a client.
     *
     * @param gemini_audio_client $client The Gemini audio client.
     */
    public function __construct(gemini_audio_client $client) {
        $this->client = $client;
    }

    /**
     * The model to transcribe with: the setting when it names a Gemini model, otherwise the default.
     *
     * The setting is shared with the other routes and defaults to whisper-1,
     * which Gemini doesn't have.
     *
     * @param string $setting The sttmodel setting.
     * @return string
     */
    public static function model_for(string $setting): string {
        $setting = preg_replace('~^models/~', '', trim($setting));
        return str_starts_with(strtolower($setting), 'gemini') ? $setting : gemini_audio_client::DEFAULT_MODEL;
    }

    /**
     * The instruction sent with the audio. Pure.
     *
     * @param string $language An ISO 639 code, or '' to let the model tell.
     * @return string
     */
    public static function instruction(string $language): string {
        $text = prompt_text::get('prompt:transcribe');
        if ($language !== '') {
            $text .= ' ' . prompt_text::get('prompt:transcribe_language', $language);
        }
        return $text;
    }

    /**
     * Transcribe a file.
     *
     * @param string $filepath A readable local file.
     * @param string $mime Its MIME type.
     * @return array ['text' => string, 'model' => string]
     * @throws ai_exception
     */
    public function transcribe(string $filepath, string $mime): array {
        $text = $this->client->generate(
            '',
            self::instruction(stt_client::language()),
            $filepath,
            gemini_audio_client::audio_mime($mime),
            ['max_tokens' => 16384, 'thinking' => 'minimal', 'timeout' => stt_client::TIMEOUT]
        );
        $text = trim($text);
        if ($text === '') {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'The transcription came back empty');
        }
        return ['text' => $text, 'model' => $this->client->model()];
    }

    /**
     * Usage of the last call, for usage::record().
     *
     * @return array
     */
    public function last_usage(): array {
        return $this->client->last_usage();
    }

    /**
     * The model.
     *
     * @return string
     */
    public function model(): string {
        return $this->client->model();
    }

    /**
     * The route name.
     *
     * @return string
     */
    public function route(): string {
        return 'gemini';
    }
}
