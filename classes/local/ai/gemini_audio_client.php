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
 * Gemini with an audio file in the request (0.9.0, D36).
 *
 * The chat clients talk to Google's OpenAI compatibility endpoint, which
 * takes audio only as wav or mp3. A browser records its audio track as WebM
 * (Opus) or MP4, so this one uses Gemini's native generateContent instead,
 * which takes those types inline: the audio goes as an inline_data part
 * (base64), and a schema goes as responseJsonSchema, which accepts the same
 * JSON schema the other clients are given.
 *
 * Inline data is capped by Google at about 20 MB a request, so a file over
 * MAX_INLINE_BYTES is refused before it's sent. The browser's audio track
 * is about 32 kbps, which is about 70 minutes under the cap.
 *
 * Usage separates the audio tokens from the text ones, because Google bills
 * audio input at its own rate (usage::AUDIO_TOKEN_PRICES). Thinking tokens
 * are billed as output, so they're added to the completion tokens.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gemini_audio_client {
    /** @var string Google's native API base. */
    public const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    /** @var string The model used when none is set. */
    public const DEFAULT_MODEL = 'gemini-3.1-flash-lite';

    /** @var int The largest file sent inline, under Google's 20 MB request cap with room for base64 and the prompt. */
    public const MAX_INLINE_BYTES = 14680064;

    /** @var int Seconds one call may take. */
    public const TIMEOUT = 180;

    /** @var int Audio tokens Gemini counts for each second of audio, whatever the file's bitrate. */
    public const AUDIO_TOKENS_PER_SECOND = 32;

    /** @var string The API key. */
    private string $apikey;

    /** @var string The model. */
    private string $model;

    /** @var string The API base. */
    private string $baseurl;

    /** @var array Usage of the last call. */
    private array $usage;

    /**
     * Build a client.
     *
     * @param string $apikey The Gemini API key, already decrypted.
     * @param string $model The model id; '' means DEFAULT_MODEL.
     * @param string $baseurl The API base; tests and proxies only.
     */
    public function __construct(string $apikey, string $model = '', string $baseurl = self::BASE) {
        $this->apikey = trim($apikey);
        $this->model = preg_replace('~^models/~', '', trim($model)) ?: self::DEFAULT_MODEL;
        $this->baseurl = rtrim(trim($baseurl), '/');
        $this->usage = $this->empty_usage();
    }

    /**
     * The MIME type to send an audio only file as.
     *
     * Stored media is labelled by its container, so the browser's WebM audio
     * track reads video/webm. Sent as video, it would be read as a video with
     * no picture; audio/webm is what it is.
     *
     * @param string $mime The stored MIME type.
     * @return string
     */
    public static function audio_mime(string $mime): string {
        $mime = strtolower(trim($mime));
        if ($mime === 'video/webm') {
            return 'audio/webm';
        }
        if ($mime === 'video/mp4') {
            return 'audio/mp4';
        }
        return $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * The request body. Pure.
     *
     * @param string $system The system instruction, may be ''.
     * @param string $user The text that follows the audio.
     * @param string $mime The audio's MIME type.
     * @param string $base64 The audio, base64 encoded.
     * @param array $opts max_tokens int, schema ['name', 'schema'] or null, json bool, temperature float.
     * @return array
     */
    public function build_body(string $system, string $user, string $mime, string $base64, array $opts = []): array {
        $config = ['maxOutputTokens' => (int) ($opts['max_tokens'] ?? 2048)];
        if (!empty($opts['schema']['schema'])) {
            $config['responseMimeType'] = 'application/json';
            $config['responseJsonSchema'] = $opts['schema']['schema'];
        } else if (!empty($opts['json'])) {
            $config['responseMimeType'] = 'application/json';
        }
        if (isset($opts['temperature'])) {
            $config['temperature'] = (float) $opts['temperature'];
        }
        if (preg_match('/^gemini-(?:[3-9])/', strtolower($this->model)) === 1) {
            // Gemini 3 thinks by default and bills it as output. Little is needed here.
            $config['thinkingConfig'] = ['thinkingLevel' => (string) ($opts['thinking'] ?? 'low')];
        }
        $body = [
            'contents' => [[
                'role' => 'user',
                'parts' => [
                    ['inline_data' => ['mime_type' => $mime, 'data' => $base64]],
                    ['text' => $user],
                ],
            ]],
            'generationConfig' => $config,
        ];
        if ($system !== '') {
            $body['systemInstruction'] = ['parts' => [['text' => $system]]];
        }
        return $body;
    }

    /**
     * Send an audio file with a prompt and return the model's text.
     *
     * @param string $system The system instruction.
     * @param string $user The text after the audio.
     * @param string $path A readable local audio file.
     * @param string $mime Its MIME type, as audio_mime() gives it.
     * @param array $opts See build_body(), plus timeout int.
     * @return string
     * @throws ai_exception
     */
    public function generate(string $system, string $user, string $path, string $mime, array $opts = []): string {
        $this->usage = $this->empty_usage();
        if ($this->apikey === '') {
            throw ai_exception::for_reason(ai_exception::NOT_CONFIGURED, 'Gemini has no key');
        }
        if (!is_readable($path) || (int) filesize($path) === 0) {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'The audio file is missing or empty');
        }
        if ((int) filesize($path) > self::MAX_INLINE_BYTES) {
            throw ai_exception::for_reason(
                ai_exception::TOO_LARGE,
                'The audio is ' . filesize($path) . ' bytes, over the ' . self::MAX_INLINE_BYTES . ' byte inline limit'
            );
        }
        $body = $this->build_body($system, $user, $mime, base64_encode((string) file_get_contents($path)), $opts);
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'Request body could not be encoded');
        }
        unset($body);

        $response = http_client::post(
            $this->endpoint(),
            ['Content-Type: application/json', 'x-goog-api-key: ' . $this->apikey],
            $json,
            ['timeout' => (int) ($opts['timeout'] ?? self::TIMEOUT)]
        );
        $data = json_decode($response['body'], true);
        if (is_array($data)) {
            $this->add_usage($data);
        }
        http_client::raise_for_status($response['status'], $this->describe_error($data, $response['body']));

        if (!is_array($data) || !empty($data['promptFeedback']['blockReason'])) {
            throw ai_exception::for_reason(ai_exception::REFUSAL, 'Gemini declined the request');
        }
        $candidate = $data['candidates'][0] ?? null;
        if (!is_array($candidate)) {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'No candidate in the response');
        }
        $finish = (string) ($candidate['finishReason'] ?? '');
        if (in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'RECITATION', 'SPII'], true)) {
            throw ai_exception::for_reason(ai_exception::REFUSAL, 'Gemini declined the request (' . $finish . ')');
        }
        if ($finish === 'MAX_TOKENS') {
            throw ai_exception::for_reason(
                ai_exception::TRUNCATED,
                'Gemini stopped at its output token limit (' . $this->model . ')'
            );
        }
        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            if (is_array($part) && empty($part['thought']) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }
        if (trim($text) === '') {
            throw ai_exception::for_reason(ai_exception::BAD_RESPONSE, 'No content in the response');
        }
        return $text;
    }

    /**
     * The generateContent URL.
     *
     * @return string
     */
    public function endpoint(): string {
        return $this->baseurl . '/models/' . rawurlencode($this->model) . ':generateContent';
    }

    /**
     * Record one response's usage.
     *
     * @param array $data A decoded response.
     * @return void
     */
    private function add_usage(array $data): void {
        if (!empty($data['modelVersion']) && is_string($data['modelVersion'])) {
            $this->usage['model'] = $data['modelVersion'];
        }
        $meta = $data['usageMetadata'] ?? null;
        if (!is_array($meta)) {
            return;
        }
        $this->usage['prompttokens'] = (int) ($meta['promptTokenCount'] ?? 0);
        $this->usage['completiontokens'] = (int) ($meta['candidatesTokenCount'] ?? 0) + (int) ($meta['thoughtsTokenCount'] ?? 0);
        $audio = 0;
        foreach ((array) ($meta['promptTokensDetails'] ?? []) as $detail) {
            if (is_array($detail) && strtoupper((string) ($detail['modality'] ?? '')) === 'AUDIO') {
                $audio += (int) ($detail['tokenCount'] ?? 0);
            }
        }
        $this->usage['audiotokens'] = min($audio, $this->usage['prompttokens']);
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
            $text = is_array($error)
                ? trim((string) ($error['status'] ?? $error['code'] ?? 'error') . ': ' . (string) ($error['message'] ?? ''))
                : 'error: ' . (string) $error;
        } else if (trim($raw) !== '') {
            $text = \mod_presenterai\local\prompt_text::get('error:ai_unrecognisedresponse', trim($raw));
        } else {
            $text = \mod_presenterai\local\prompt_text::get('error:ai_emptyresponse');
        }
        if ($this->apikey !== '') {
            $text = str_replace($this->apikey, '[key]', $text);
        }
        return \core_text::substr($text, 0, 400);
    }

    /**
     * Usage with nothing recorded yet.
     *
     * @return array
     */
    private function empty_usage(): array {
        return ['prompttokens' => 0, 'completiontokens' => 0, 'audiotokens' => 0, 'model' => $this->model, 'provider' => 'gemini'];
    }

    /**
     * Usage of the last call: prompttokens, completiontokens, audiotokens (part of prompttokens), model, provider.
     *
     * @return array
     */
    public function last_usage(): array {
        return $this->usage;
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
        return 'gemini';
    }
}
