# Visual Cues (1.0.1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make PresenterAI notice note reading, crossed arms and leaning on a desk, and weigh them in Gesture and Eye Contact and in Delivery, as Tamara's 2026-12-21 scores do.

**Architecture:** The browser samples 12 frames into a 4x3 contact sheet instead of 6 in 3x2. The server works out the grid from the sheet's size, so old sheets still work. The vision prompt asks about the specific behaviors and takes the frame count as a placeholder. The visual scoring rule says how those behaviors map to levels. The audio Delivery pass gets the vision note when there is usable evidence.

**Tech Stack:** Moodle 4.5 plugin (PHP 8.3, PHPUnit), AMD JS (grunt build), Gemini through the plugin's AI clients.

**Spec:** `docs/superpowers/specs/2026-12-21-visual-cues-design.md`

## Global Constraints

- Release 1.0.1. `version.php`: `$plugin->version = 2026122200`, `$plugin->release = '1.0.1'`.
- Cell size stays 426x240 and JPEG quality 0.72. New sheets are 12 frames at 4 columns x 3 rows = 1704x720, sampled from the middle 80 percent of the recording, as now.
- Grid from size: `cols = max(1, round(width / 426))` and `rows = max(1, round(height / 240))`. A 1278x480 sheet gives 3x2 = 6 frames.
- A sheet is unusable when dark cells, or the model's `unusable_frames`, exceed `intdiv(frames, 3)`. That's 2 of 6, the same as today, and 4 of 12.
- The vision pass still never scores. The banned-topics paragraph (appearance, ethnicity, room, text in the image and so on) is kept word for word.
- Writing: US English, no em dashes.
- The visual note is never put into a criterion that isn't marked visual, except as evidence for Delivery's "reading from notes" judgment. Delivery feedback must not talk about gesture or posture.
- Production waits for Jeff and Catalyst. The Marketplace listing stays hidden.

## Review Focus

1. A 6-frame sheet already stored with old attempts must still pass the luminance and unusable gates the same way after the upgrade. Test it with a 1278x480 fixture.
2. Odd sheet sizes, such as a browser that fell back to PNG or a sheet with fewer frames because seeks failed, must not divide by zero or reject a readable sheet. Test 426x240 (1x1) and 852x480.
3. When the audio pass runs with no visual evidence (frames off, opt-out, evidence unusable), the prompt must not include an empty evidence block. Test it.
4. Prompt injection through the vision note into the audio prompt. The note is model output, but it describes the learner's video, so fence it as data, as the transcript is. Test the fence.
5. Calibration scoring (`calibration_samples`) and attempt scoring (`scorer`) must both pass the note. Test both call sites.

---

### Task 1: Offline experiment on dev (gate for Tasks 2 to 5)

**Files (scratchpad only, not committed):** `<scratchpad>/vc/experiment.php`, `<scratchpad>/vc/sheets/*.jpg`, `<scratchpad>/vc/results.md`

- [ ] **Step 1:** For recordings 137 to 144, fetch each stored video and its stored 6-frame sheet from dev with `ecs_run.sh dev php`. Use presigned URLs, as `frameurl.php` did. Print no key rows.
- [ ] **Step 2:** Build a 12-frame 4x3 sheet for each video with ffmpeg, at the browser's sample times (`sampleTimes(duration, 12)` from `amd/src/frames.js`), with 426x240 cells and JPEG quality about 72.
- [ ] **Step 3:** On dev, write nothing to the database. Call the plugin's vision client with (a) the old prompt and the 6-frame sheet and (b) the new prompt and the 12-frame sheet. Then build the main scoring prompt and the audio prompt with `scoring_prompt`, swap in the new rule text with `str_replace`, and score Gesture and Eye Contact and Delivery.
- [ ] **Step 4:** Write `results.md`: a table of Tamara, old and new levels per speech for Gesture and Delivery, plus each new vision note.
- [ ] **Step 5:** Gate: continue only if the summed absolute gap to Tamara drops for Gesture and for Delivery, and no speech moves more than one level further from her. Otherwise revise the wording and rerun, up to 3 rounds, then report to Tom.

### Task 2: 12-frame sheet and size-derived grid

**Files:** Modify `amd/src/frames.js` (FRAME_COUNT 12, COLS 4), `amd/build/frames.min.js(.map)` with `npx grunt amd`, `classes/local/vision/luminance.php`, `classes/local/vision/visual_pipeline.php:90,264`, `classes/local/recording_manager.php:94` (comment). Test: `tests/luminance_test.php`, `tests/visual_pipeline_test.php`.

**Interfaces, produces:**
- `luminance::grid(int $width, int $height): array` returns `['cols' => int, 'rows' => int]`.
- `luminance::check()` returns `['dark' => int, 'cells' => int]` as before, with cells from `grid()`.
- `luminance::max_unusable(int $cells): int` returns `intdiv($cells, 3)`.
- `luminance::too_dark()` uses `max_unusable($result['cells'])`.
- `video_vision::observe()` result gains `'frames' => int`, the cell count, or 6 when GD is unavailable.

- [ ] **Step 1:** Write the failing tests:
  - `test_grid_from_size`: 1278x480 gives 3x2, 1704x720 gives 4x3, 426x240 gives 1x1, 852x480 gives 2x2.
  - `test_twelve_cell_sheet_four_dark_passes_five_fails`.
  - `test_six_cell_sheet_unchanged`: 2 dark passes, 3 fails.
  - In `visual_pipeline_test`: `unusable_frames` 4 of 12 is usable and 5 of 12 is not.
- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'luminance_test|visual_pipeline_test'`. Expected: FAIL.
- [ ] **Step 3:** Implement: the grid comes from `grid()`; `MAX_DARK_CELLS` and `MAX_UNUSABLE_FRAMES` are replaced by `max_unusable()`; `observe()` reports the frame count; `visual_pipeline` compares against `max_unusable($seen['frames'])`. Then update the JS constants and rebuild.
- [ ] **Step 4:** Run the same tests. Expected: PASS.
- [ ] **Step 5:** Commit: "Vision: 12-frame 4x3 contact sheets; grid and thresholds from the sheet size".

### Task 3: Vision prompt and visual scoring rule

**Files:** Modify `lang/en/presenterai.php` (`prompt:vision` at 847, `prompt:visualrule_scored` at 886, the "six still frames" text at 900, `calibration_mark_videonote` at 167), `classes/local/vision/visual_prompts.php` (`vision(int $frames = 6)`), `classes/local/vision/video_vision.php` (pass the frame count), `tests/fixtures/prompt_snapshots.json`. Test: `tests/video_vision_test.php`, `tests/prompt_snapshot_test.php`.

**Interfaces:** `visual_prompts::vision(int $frames = 6): string`. The prompt uses `{$a}` for the count and doesn't write the number out in words.

- [ ] **Step 1:** Write the failing test `test_vision_prompt_names_frame_count_and_cues`: `vision(12)` contains "12", "notes", "phone", "lean", "arms crossed" and "standing or seated".
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Rewrite the strings with the wording that won in Task 1. Count frames in numbers ("in 9 of the 12 frames"). Keep the banned-topics paragraph word for word. Then regenerate the snapshot fixture and say in the commit message that the change is intended.
- [ ] **Step 4:** Run `--filter 'video_vision_test|prompt_snapshot_test|scoring_prompt_test'`. Expected: PASS.
- [ ] **Step 5:** Commit: "Vision: ask about notes, a phone, leaning, crossed arms; scoring rules for them".

### Task 4: Delivery sees the vision note

**Files:** Modify `classes/local/audio_criteria.php` (`apply()` and `score_from_audio()`), `classes/local/scoring_prompt.php` (`build_audio()`), `classes/local/scorer.php:256`, `classes/local/calibration_samples.php:605`, and `lang/en/presenterai.php` (new `prompt:audio_visualnote`). Test: `tests/audio_criteria_test.php`, `tests/scoring_prompt_test.php`.

**Interfaces:**
- `audio_criteria::apply(array $criteria, array $prompted, \stdClass $rec, \stdClass $instance, string $transcript, ?int $usageuserid = null, string $visualnote = ''): array`
- `build_audio()` accepts the key `'visualnote' => string`.

- [ ] **Step 1:** Write the failing tests:
  - `test_build_audio_includes_fenced_visual_note`: the note sits inside `<visual_evidence>` tags in the user message, and the system prompt names reading from notes.
  - `test_build_audio_without_note_has_no_block`.
  - In `audio_criteria_test`, a test that the note reaches the client from both scorer and calibration paths, using the fake client the test file already has.
- [ ] **Step 2:** Run them. Expected: FAIL.
- [ ] **Step 3:** Implement. Scorer passes `$evidence['note']` only when the state is `EVIDENCE_OK`, and `calibration_samples` passes its calibration evidence note the same way. The rule string comes from Task 1's winning wording.
- [ ] **Step 4:** Run `--filter 'audio_criteria_test|scoring_prompt_test|scorer_test|calibration_samples_test'`. Expected: PASS.
- [ ] **Step 5:** Commit: "Delivery: give the audio pass the vision note so visible note reading counts".

### Task 4b: Say why an AI call failed

On 2026-12-21, dev scoring failed with `http_4xx` only. Google's text, "HTTP 402: RESOURCE_EXHAUSTED: Your prepayment credits are depleted", was in the exception's `debuginfo` but never logged.

**Files:** `classes/local/scorer.php` (`fail()`, around line 1006), `classes/local/ai/ai_exception.php`, the Gemini clients' HTTP status mapping, `lang/en/presenterai.php`. Test: `tests/scorer_test.php`, `tests/ai_gemini_client_test.php`.

- [ ] **Step 1:** Write the failing tests:
  - HTTP 402, or 429 with RESOURCE_EXHAUSTED and "prepayment" or "billing" in the body, maps to a new reason `ai_exception::BILLING`, and it is not retried.
  - `scorer::fail()` mtrace output includes the redacted `debuginfo`: the key is stripped and it is trimmed to 400 characters.
- [ ] **Step 2:** Implement. The teacher-facing failure text for BILLING says the site's AI account is out of credit and to contact the site admin.
- [ ] **Step 3:** Run `--filter 'scorer_test|ai_gemini_client_test|ai_gemini_audio_client_test'`. Expected: PASS. Then commit "Scoring: log Google's error text; billing failures get their own reason".

### Task 5: Release 1.0.1

- [ ] **Step 1:** Bump `version.php` to 2026122200 and 1.0.1, and add a CHANGES entry. Run the full suite (put php@8.3 first on PATH) and run phpcs. Expected: all green.
- [ ] **Step 2:** Push the branch, open the PR, and wait for CI (moodle-plugin-ci and the Claude review gate). Then merge.
- [ ] **Step 3:** Build the zip, run `deploy_presenterai.sh dev <zip>`, and check the version is 2026122200.
- [ ] **Step 4:** Tag v1.0.1, create the GitHub release with the zip, and upload it to the hidden Moodle Plugins listing.

### Task 6: Dev calibration refresh

- [ ] **Step 1:** Back up the 8 existing sheets for recordings 137 to 144: copy each frames object to a `.6frame.bak` key. Then replace them with the 12-frame sheets from Task 1. These are synthetic test speeches on dev only.
- [ ] **Step 2:** Add Tamara's guidance paragraph to activity 13's scoring guidance on dev.
- [ ] **Step 3:** Rescore the 15 samples, run `calibration_report::build`, and apply the adjustments it offers as admin.
- [ ] **Step 4:** Report the before and after table to Tom, and update the Tamara results draft with what changed. Draft only, never send.
