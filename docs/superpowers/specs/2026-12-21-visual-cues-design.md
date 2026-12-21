# Visual cues the AI misses (1.0.1): design

## Why
Tamara Gillis scored the eight Unit 8 calibration speeches on 2026-12-21. Her comments name
behaviors the AI does not yet weigh: reading notes or a phone, crossed arms, and leaning on
the desk. Tom asked that PresenterAI use those comments. Success = on the same eight
speeches, the AI's Gesture and Eye Contact and Delivery levels move toward hers, with no
speech moving away by more than one level.

## What happens today
- The browser samples 6 frames into a 3x2 contact sheet (`amd/src/frames.js`); the vision
  pass (`prompt:vision`) describes hands, posture, gaze and framing.
- It reported crossed arms (Speech 2), a held sheet (3) and a phone (1), but called the desk
  lean in Speech 4 "seated upright, arms not visible" and saw no gestures in Speech 5 (six
  stills caught the hands down).
- The main prompt still gave Gesture 2 for crossed arms plus looking down (Tamara: 1).
- Delivery is scored from audio only (`audio_criteria` -> `scoring_prompt::build_audio`) and
  never sees the vision note, so visible note reading cannot count there.

## Approaches
1. Activity guidance only (no release). Reaches the scoring prompts, not the vision pass, so
   it cannot fix the missed lean or Speech 5.
2. **Chosen (Tom, 2026-12-21):** plugin change in 1.0.1, plus activity guidance.
3. Whole-video vision. Most accurate, about 5x the cost, and sends the learner's full video to
   Google, which changes the privacy note to Jeff. Not now.

## Design (1.0.1)
1. **Vision prompt** asks explicitly, per frame count: notes, paper or a phone held or read;
   leaning on or gripping a desk, lectern or table; arms crossed; hands visible and moving;
   standing or seated; gaze down at notes versus at the camera. Still no scoring in this pass.
2. **More frames:** 12 frames in a 4x3 sheet at the same cell size (1704x720), sampled from
   the middle 80 percent as now. `luminance.php` and the unusable-frame thresholds scale with
   the frame count (dark cells over a third = unusable). Old 6-frame sheets still parse.
3. **Scoring rules** (`prompt:visualrule_scored`): crossed arms, both hands occupied by
   notes or a device, or leaning on a surface in most frames means gesture was possible and
   absent or blocked, and caps Gesture and Eye Contact at the lowest levels when gaze is also
   mostly down. Visible open gestures in several frames supports the upper levels.
4. **Delivery gets the vision note:** `build_audio` receives the visual evidence when it exists
   and is told that visible reading from notes or a device is evidence of read, not spoken,
   delivery. It does not score gesture there.
5. **Activity guidance** on activity 13 (dev): a short paragraph in Tamara's words.

## Test before release
Offline on dev against recordings 137-144, writing nothing: build 12-frame sheets from the
stored videos with ffmpeg at the browser's sample times, run old and new prompts, compare
Gesture and Delivery with Tamara's levels. Ship only if it moves toward her scores.

## Rollout and cost
PR, CI, merge, dev deploy, GitHub release 1.0.1. Then rescore the 15 samples on dev and
reapply calibration (the guidance change invalidates calibration 5). Production still waits
for Jeff and Catalyst; the Marketplace listing stays hidden. Per-attempt cost stays about the
same (a slightly larger image).

## Left to the builder
Exact prompt wording, the 12-frame sample times, and test fixtures.
