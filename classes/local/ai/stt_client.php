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

/**
 * Whisper compatible transcription (plan section 5.2).
 *
 * A port of SOLA's soapbox_scorer::transcribe_object(): a multipart POST of
 * the file and the model name, a Bearer key, and a 300 second timeout rather
 * than the chat path's 120, because a long recording takes a while. It goes
 * through http_client, so SSRF validation and DNS pinning apply to an admin
 * entered endpoint exactly as to a chat endpoint.
 *
 * Route 'openai' when it talks to OpenAI's own endpoint, 'compatible' for
 * any other (a self hosted Whisper server, for example).
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stt_client implements stt_interface {
    /** @var string OpenAI's transcription endpoint. */
    public const OPENAI_ENDPOINT = 'https://api.openai.com/v1/audio/transcriptions';

    /** @var string The default model. */
    public const DEFAULT_MODEL = 'whisper-1';

    /** @var int Seconds allowed for one transcription. */
    public const TIMEOUT = 300;

    /**
     * @var int The largest upload OpenAI's transcription endpoint takes, 25 MB.
     * The whole recording is sent, video included, so a long video at a high
     * quality preset goes over it.
     */
    public const OPENAI_MAX_BYTES = 26214400;

    /**
     * @var array MIME type => the extension the upload is named with.
     * OpenAI works out the format from the uploaded file's name, not from its
     * MIME type, and answers 400 "Unrecognized file format" to a name with no
     * extension. Stored media has none: fs_store keeps it in Moodle's file
     * pool under its content hash.
     */
    public const UPLOAD_EXTENSIONS = [
        'video/webm' => 'webm',
        'audio/webm' => 'webm',
        'video/mp4' => 'mp4',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/mpeg' => 'mp3',
        'audio/flac' => 'flac',
    ];

    /** @var string The endpoint. */
    private string $endpoint;

    /** @var string The key; may be '' for a keyless self hosted server. */
    private string $apikey;

    /** @var string The model. */
    private string $model;

    /**
     * Build a client.
     *
     * @param string $endpoint The full transcription URL.
     * @param string $apikey The key, already decrypted.
     * @param string $model The model id; '' means whisper-1.
     */
    public function __construct(string $endpoint, string $apikey, string $model = self::DEFAULT_MODEL) {
        $this->endpoint = trim($endpoint);
        $this->apikey = trim($apikey);
        $this->model = trim($model) !== '' ? trim($model) : self::DEFAULT_MODEL;
    }

    /**
     * The longest recording, in seconds, that fits under OpenAI's upload limit at the site's quality.
     *
     * @param string $mode 'video' or 'audio'.
     * @return int
     */
    public static function openai_max_seconds(string $mode): int {
        $persecond = max(1, \mod_presenterai\local\config::estimated_bytes($mode, 1000) / 1000);
        return (int) floor(self::OPENAI_MAX_BYTES / $persecond);
    }

    /**
     * Whether the admin turned pre warming on and there is a custom endpoint
     * to warm. OpenAI's own endpoint is never cold, so it is never pinged,
     * and neither is the endpoint when transcription goes to Gemini (D37).
     *
     * @return bool
     */
    public static function warm_enabled(): bool {
        return (int) get_config('mod_presenterai', 'sttwarm') === 1
            && route_resolver::stt_route() !== 'gemini'
            && trim((string) get_config('mod_presenterai', 'sttendpoint')) !== '';
    }

    /**
     * The spoken language sent to the transcription service, an ISO 639-1 code.
     *
     * English unless the admin set another code, or cleared the setting to let
     * the service detect it. Detection is unreliable for accented speech:
     * Whisper heard English read with Nigerian, Arabic and Spanish accents as
     * Telugu, Arabic and Spanish and wrote that language out, so the learner
     * got no score or a much lower one (DECISIONS.md D34).
     *
     * @return string A code such as 'en', or '' to let the service detect it.
     */
    public static function language(): string {
        $value = get_config('mod_presenterai', 'sttlanguage');
        if ($value === false) {
            return 'en';
        }
        $value = strtolower(trim((string) $value));
        return preg_match('/^[a-z]{2,3}$/', $value) ? $value : '';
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
        if ($this->endpoint === '') {
            throw ai_exception::for_reason(ai_exception::NOT_CONFIGURED, 'No transcription endpoint');
        }
        if (!is_readable($filepath) || filesize($filepath) === 0) {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'The recording file is missing or empty');
        }
        if ($this->route() === 'openai' && filesize($filepath) > self::OPENAI_MAX_BYTES) {
            // OpenAI answers 413 to this anyway; refusing here saves the upload.
            throw ai_exception::for_reason(
                ai_exception::TOO_LARGE,
                'The recording is ' . filesize($filepath) . ' bytes, over OpenAI\'s 25 MB transcription limit'
            );
        }
        $headers = [];
        if ($this->apikey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apikey;
        }
        $body = [
            'file' => new \CURLFile(
                $filepath,
                $mime !== '' ? $mime : 'application/octet-stream',
                self::upload_name($filepath, $mime)
            ),
            'model' => $this->model,
        ];
        $language = self::language();
        if ($language !== '') {
            $body['language'] = $language;
        }
        $response = http_client::post($this->endpoint, $headers, $body, ['timeout' => self::TIMEOUT]);
        $data = json_decode($response['body'], true);
        http_client::raise_for_status($response['status'], $this->describe_error($data, $response['body']));

        $text = is_array($data) && isset($data['text']) && is_string($data['text']) ? trim($data['text']) : '';
        if ($text === '') {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'The transcription came back empty');
        }
        return ['text' => $text, 'model' => $this->model];
    }

    /**
     * The file name to send the upload under.
     *
     * The local name when it already ends in the extension for this MIME
     * type, otherwise the local name with that extension added. A MIME type
     * with no known extension leaves the name as it is.
     *
     * @param string $filepath The local file.
     * @param string $mime Its MIME type.
     * @return string
     */
    public static function upload_name(string $filepath, string $mime): string {
        $name = basename($filepath);
        $ext = self::UPLOAD_EXTENSIONS[strtolower(trim($mime))] ?? '';
        if ($ext === '') {
            return $name;
        }
        if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) === $ext) {
            return $name;
        }
        return $name . '.' . $ext;
    }

    /**
     * A one line diagnostic from an error payload, without the key.
     *
     * @param mixed $data The decoded body, or null.
     * @param string $raw The raw body.
     * @return string
     */
    private function describe_error($data, string $raw): string {
        if (is_array($data) && isset($data['error'])) {
            $error = $data['error'];
            $text = is_array($error) ? (string) ($error['message'] ?? 'error') : (string) $error;
        } else {
            $text = trim($raw) !== ''
                ? \mod_presenterai\local\prompt_text::get('error:ai_unrecognisedresponse', trim($raw))
                : \mod_presenterai\local\prompt_text::get('error:ai_emptyresponse');
        }
        if ($this->apikey !== '') {
            $text = str_replace($this->apikey, '[key]', $text);
        }
        return \core_text::substr($text, 0, 400);
    }

    /**
     * The model.
     *
     * @return string
     */
    public function model(): string {
        return $this->model;
    }

    /**
     * The route name.
     *
     * @return string
     */
    public function route(): string {
        return $this->endpoint === self::OPENAI_ENDPOINT ? 'openai' : 'compatible';
    }

    /**
     * The endpoint, for the warm up ping.
     *
     * @return string
     */
    public function endpoint(): string {
        return $this->endpoint;
    }
}
