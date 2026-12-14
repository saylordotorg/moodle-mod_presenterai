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

namespace mod_presenterai;

use mod_presenterai\local\ai\ai_exception;
use mod_presenterai\local\ai\gemini_audio_client;
use mod_presenterai\local\ai\gemini_stt_client;
use mod_presenterai\local\ai\http_client;
use mod_presenterai\local\ai\route_resolver;

/**
 * Gemini with audio: the native request, usage with audio tokens, and transcription (0.9.0, D36, D37).
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_presenterai\local\ai\gemini_audio_client
 * @covers     \mod_presenterai\local\ai\gemini_stt_client
 */
final class ai_gemini_audio_client_test extends \advanced_testcase {
    /**
     * Remove the seams.
     *
     * @return void
     */
    protected function tearDown(): void {
        http_client::set_test_handler(null);
        route_resolver::reset_test_doubles();
        parent::tearDown();
    }

    /**
     * A small file to send.
     *
     * @return string Its path.
     */
    private static function audio_file(): string {
        $path = make_request_directory() . '/track.webm';
        file_put_contents($path, 'not really audio');
        return $path;
    }

    /**
     * A Gemini reply.
     *
     * @param string $text The text part.
     * @param string $finish The finish reason.
     * @return array The handler's response.
     */
    private static function reply(string $text, string $finish = 'STOP'): array {
        return ['status' => 200, 'body' => json_encode([
            'candidates' => [['content' => ['parts' => [
                ['text' => 'thinking...', 'thought' => true],
                ['text' => $text],
            ]], 'finishReason' => $finish]],
            'usageMetadata' => [
                'promptTokenCount' => 1300, 'candidatesTokenCount' => 90, 'thoughtsTokenCount' => 10,
                'promptTokensDetails' => [
                    ['modality' => 'AUDIO', 'tokenCount' => 1250],
                    ['modality' => 'TEXT', 'tokenCount' => 50],
                ],
            ],
        ])];
    }

    /**
     * The audio goes inline to generateContent with the key in a header, the schema as responseJsonSchema.
     *
     * @return void
     */
    public function test_request_shape_and_usage(): void {
        $this->resetAfterTest();
        http_client::set_test_handler(fn() => self::reply('{"criteria":[]}'));
        $client = new gemini_audio_client('gemini-key-1', 'gemini-3.1-flash-lite');
        $schema = ['name' => 'x', 'schema' => ['type' => 'object', 'additionalProperties' => false]];

        $text = $client->generate('sys', 'usr', self::audio_file(), 'audio/webm', ['schema' => $schema]);
        $this->assertSame('{"criteria":[]}', $text);

        $request = http_client::last_requests()[0];
        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent',
            $request['url']
        );
        $this->assertContains('x-goog-api-key: gemini-key-1', $request['headers']);
        $body = json_decode($request['body'], true);
        $this->assertSame('sys', $body['systemInstruction']['parts'][0]['text']);
        $parts = $body['contents'][0]['parts'];
        $this->assertSame('audio/webm', $parts[0]['inline_data']['mime_type']);
        $this->assertSame(base64_encode('not really audio'), $parts[0]['inline_data']['data']);
        $this->assertSame('usr', $parts[1]['text']);
        $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
        $this->assertSame($schema['schema'], $body['generationConfig']['responseJsonSchema']);
        $this->assertSame('low', $body['generationConfig']['thinkingConfig']['thinkingLevel']);
        $this->assertStringNotContainsString('gemini-key-1', $request['body']);

        $usage = $client->last_usage();
        $this->assertSame(1300, $usage['prompttokens']);
        $this->assertSame(100, $usage['completiontokens'], 'Thinking is billed as output.');
        $this->assertSame(1250, $usage['audiotokens']);
        $this->assertSame('gemini', $client->route());
    }

    /**
     * Refusals, truncation, a file over the inline limit and a missing key are each the right failure.
     *
     * @return void
     */
    public function test_failures(): void {
        $this->resetAfterTest();
        $file = self::audio_file();

        http_client::set_test_handler(fn() => self::reply('{"crit', 'MAX_TOKENS'));
        try {
            (new gemini_audio_client('k'))->generate('', 'u', $file, 'audio/webm');
            $this->fail('Expected truncated.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::TRUNCATED, $e->reason);
        }

        http_client::set_test_handler(fn() => self::reply('', 'SAFETY'));
        try {
            (new gemini_audio_client('k'))->generate('', 'u', $file, 'audio/webm');
            $this->fail('Expected a refusal.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::REFUSAL, $e->reason);
        }

        try {
            (new gemini_audio_client(''))->generate('', 'u', $file, 'audio/webm');
            $this->fail('Expected not configured.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::NOT_CONFIGURED, $e->reason);
        }

        $big = make_request_directory() . '/big.webm';
        $handle = fopen($big, 'w');
        ftruncate($handle, gemini_audio_client::MAX_INLINE_BYTES + 1);
        fclose($handle);
        try {
            (new gemini_audio_client('k'))->generate('', 'u', $big, 'audio/webm');
            $this->fail('Expected too large.');
        } catch (ai_exception $e) {
            $this->assertSame(ai_exception::TOO_LARGE, $e->reason);
        }
    }

    /**
     * Stored WebM and MP4 labels are sent as audio; the default model fills a blank one.
     *
     * @return void
     */
    public function test_mime_and_model(): void {
        $this->assertSame('audio/webm', gemini_audio_client::audio_mime('video/webm'));
        $this->assertSame('audio/mp4', gemini_audio_client::audio_mime('video/mp4'));
        $this->assertSame('audio/ogg', gemini_audio_client::audio_mime('audio/ogg'));
        $this->assertSame(gemini_audio_client::DEFAULT_MODEL, (new gemini_audio_client('k', ''))->model());
        $this->assertSame('gemini-3.5-flash-lite', (new gemini_audio_client('k', 'models/gemini-3.5-flash-lite'))->model());
        $this->assertSame(gemini_audio_client::DEFAULT_MODEL, gemini_stt_client::model_for('whisper-1'));
        $this->assertSame('gemini-3.5-transcribe', gemini_stt_client::model_for('gemini-3.5-transcribe'));
    }

    /**
     * With sttroute gemini, transcription goes to Gemini with the language, keeps fillers, and needs only the Gemini key.
     *
     * @return void
     */
    public function test_gemini_transcription_route(): void {
        $this->resetAfterTest();
        set_config('geminiapikey', 'gemini-key-2', 'mod_presenterai');
        set_config('sttmodel', 'whisper-1', 'mod_presenterai');
        set_config('sttroute', 'gemini', 'mod_presenterai');
        set_config('sttlanguage', 'en', 'mod_presenterai');

        $stt = route_resolver::stt();
        $this->assertInstanceOf(gemini_stt_client::class, $stt);
        $this->assertSame('gemini', $stt->route());
        $this->assertSame(gemini_audio_client::DEFAULT_MODEL, $stt->model());

        http_client::set_test_handler(fn() => self::reply("Um, so, hi everybody.\n"));
        $result = $stt->transcribe(self::audio_file(), 'video/webm');
        $this->assertSame('Um, so, hi everybody.', $result['text']);
        $body = json_decode(http_client::last_requests()[0]['body'], true);
        $this->assertSame('audio/webm', $body['contents'][0]['parts'][0]['inline_data']['mime_type']);
        $instruction = $body['contents'][0]['parts'][1]['text'];
        $this->assertStringContainsString('Keep filler words', $instruction);
        $this->assertStringContainsString('"en"', $instruction);
        $this->assertSame(1250, $stt->last_usage()['audiotokens']);

        // No Gemini key: no transcription, rather than a fallback the admin didn't choose.
        set_config('geminiapikey', '', 'mod_presenterai');
        $this->assertNull(route_resolver::stt());
        set_config('sttroute', '', 'mod_presenterai');
        set_config('sttendpoint', 'https://stt.example.com/v1/audio/transcriptions', 'mod_presenterai');
        $this->assertInstanceOf(\mod_presenterai\local\ai\stt_client::class, route_resolver::stt());
    }

    /**
     * The audio client exists only when the site scores audio, holds a Gemini key, and isn't scoring on core.
     *
     * @return void
     */
    public function test_audio_client_resolution(): void {
        $this->resetAfterTest();
        set_config('geminiapikey', 'gemini-key-3', 'mod_presenterai');
        set_config('airoute', 'gemini', 'mod_presenterai');
        $this->assertNull(route_resolver::audio_client(), 'Off by default.');

        set_config('audioscoring', 1, 'mod_presenterai');
        $client = route_resolver::audio_client();
        $this->assertInstanceOf(gemini_audio_client::class, $client);
        $this->assertSame(gemini_audio_client::DEFAULT_MODEL, $client->model());
        set_config('audioscoringmodel', 'gemini-3.5-flash-lite', 'mod_presenterai');
        $this->assertSame('gemini-3.5-flash-lite', route_resolver::audio_client()->model());

        set_config('airoute', 'core', 'mod_presenterai');
        $this->assertNull(route_resolver::audio_client(), 'Nothing leaves core for a vendor key (D26).');
    }
}
