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
 * Google Gemini (route 'gemini'), through Google's OpenAI compatibility
 * endpoint.
 *
 * Deviation from plan section 5.2, which says Gemini is "not OpenAI
 * compatible at the wire level": this follows SOLA's shipped gemini_provider,
 * which talks to https://generativelanguage.googleapis.com/v1beta/openai
 * with the chat completions shape, image_url parts and response_format, and
 * has done so in production. Google's native generateContent shape would be
 * a fourth wire format to carry for no capability PresenterAI uses. If the
 * compatibility endpoint ever stops accepting a feature the scorer needs,
 * this class is where the native shape goes.
 *
 * @package    mod_presenterai
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gemini_client extends openai_client {
    /** @var string Google's OpenAI compatibility base. */
    public const GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta/openai';

    /**
     * Build a client.
     *
     * @param string $apikey The Gemini API key, already decrypted.
     * @param string $model The model id.
     * @param string $baseurl The API base; tests and proxies only.
     */
    public function __construct(string $apikey, string $model, string $baseurl = self::GEMINI_BASE) {
        parent::__construct($apikey, $model, $baseurl, 'gemini');
    }

    /**
     * Whether this client's model takes the temperature option. An allow list.
     *
     * Gemini 1.x and 2.x, and Gemini 3 up to 3.4, take it. Google says
     * temperature is deprecated and ignored from Gemini 3.5 Flash-Lite and
     * 3.6 Flash on, and that later models will refuse it with HTTP 400, so
     * 3.5 and later, and any model id this doesn't recognise, get none.
     * Leaving it out costs only the sampling setting; sending it to a model
     * that refuses it would fail every call.
     *
     * @return bool
     */
    public function accepts_temperature(): bool {
        $model = strtolower(trim($this->model));
        return preg_match('/^(?:models\/)?gemini-(?:[12](?:[.-]|$)|3(?:\.[0-4])?(?:-|$))/', $model) === 1;
    }

    /**
     * Gemini 2.5 and later think by default, and thinking counts against the
     * output limit, so they are asked to think little. Earlier models don't
     * think and get nothing.
     *
     * @return string
     */
    protected function reasoning_effort(): string {
        return preg_match('/^(?:models\/)?gemini-(?:2\.5|[3-9])/', strtolower($this->model)) === 1 ? 'low' : '';
    }
}
