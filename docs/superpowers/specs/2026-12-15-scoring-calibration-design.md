# Scoring calibration: design

Date: 2026-12-15. Target release: 0.10.0. Status: approved 2026-12-16.

## Why

The AI scorer is repeatable (temperature 0, D39 and D40) but not accurate enough. On 7 mid-range test speeches scored blind by the COMM101 subject matter expert (SME), the AI's total was about 5 points too high out of 30. It ran about one level high on Introduction, Organization and transitions, Conclusion and Persuasive appeals, and was close on Language. Five models, a stricter prompt, a thesis-restated cap and three scored examples in the prompt did not fix it.

The person who ran those studies is leaving. Instructors and SMEs need a way to check the AI against their own judgment inside the plugin, and to correct it, without a developer.

## What it is

A "Calibrate scoring" page on each PresenterAI activity. An instructor collects sample speeches, scores them on the activity's rubric without seeing the AI's scores, and the plugin compares the two. Where the AI is consistently off on a criterion, the plugin proposes an adjustment in code. The instructor applies it, and future AI scores for that activity are adjusted.

## Goals

- An instructor with no developer help can measure how far the AI's scores are from theirs on this activity, per criterion.
- The instructor can apply a correction that changes future AI scores for the activity, and can remove it.
- The correction is deterministic, visible to teachers on every score it touches, and never applied silently.
- The page says plainly when it cannot help (too few samples, or the AI does not separate speeches the instructor separates).

## Non-goals

- No change to the scoring prompt or model. Samples are not added to the prompt as examples (tested 2026-12-15: little gain).
- No change to scores already saved. A teacher can rescore an attempt to get the adjusted score.
- No site-wide or cross-activity calibration. A calibration belongs to one activity. Duplicating or restoring the activity carries it along.
- No calibration of criteria scored in code (the sources criterion, D41) or of visual (body language) criteria.
- No audio for generated samples. Criteria flagged as judged from audio can only be calibrated on real attempts.

## Anti-goals

- A learner's score changing with no teacher having chosen to apply a calibration.
- An adjustment fitted to a handful of marks and presented as reliable.
- A teacher unable to see what the AI gave before the adjustment.

## The instructor's flow

1. Open the activity, then "Calibrate scoring" in the activity's settings menu (next to Submissions and Rubrics).
2. Add samples, either or both:
   - **Generate sample speeches.** Pick how many (default 8, at most 20). The plugin writes transcripts on the activity's own topic, sources and time limits, spread across quality levels, and does not tell the rater which is which.
   - **Add real attempts.** Pick scored attempts from this activity. The rater reads the transcript and can play the recording.
3. Score each sample on the rubric: one level per criterion, plus an optional comment. The AI's scores are hidden until the rater saves their marks for that sample.
4. See the comparison: for each criterion, how many samples, the average gap, how often the AI matched exactly, and the proposed adjustment with the agreement it would have produced on samples left out of the fit.
5. Press Apply, or do nothing. Applying records who and when. "Remove calibration" turns it off.

More than one person can score the same samples. The comparison uses the median of their marks per criterion, and shows how far the raters are from each other, since that is the ceiling on how close the AI can get.

## How the adjustment is learned

Per criterion, from samples that have both an AI score and at least one rater's marks:

- The adjustment is a table from the AI's level to the adjusted level, one entry per level of the criterion.
- For each AI level with at least 3 samples, the entry is the median of the raters' marks on those samples, rounded to a whole level, and moved at most one level from the AI's level.
- Levels with fewer than 3 samples keep the AI's level.
- The table must be monotone: a higher AI level never maps to a lower adjusted level than a lower AI level does. Violations are repaired by raising the lower entry's neighbors to match (pool adjacent violators on the rounded values).
- A criterion is only offered for adjustment when it has at least 10 samples in total and the adjustment lowers the mean absolute error under leave-one-out testing (fit on all samples but one, test on that one, repeat). Otherwise the page shows the gap and says there is no reliable adjustment yet.

The thresholds (3 per level, 10 per criterion, one level at most) are constants.

The mix of samples matters as much as the count. A table fitted mostly on middling speeches will pull excellent speeches down with them. So:

- Generated samples are spread evenly across weak, middling and strong speeches.
- The comparison shows, per criterion, how many samples the rater put at each level.
- A criterion is not offered for adjustment at an AI level unless the rater's marks on the samples at that AI level are the evidence for it (the 3-sample rule), and the page warns when the rater gave the top level to fewer than 2 samples overall, because then nothing shows what an excellent speech should get.

Simulation on the data in hand (2026-12-15, 8 speeches with both SME marks and AI scores, 7 of them middling): the rule maps AI level 5 to 4 on Introduction, Organization, Conclusion and Persuasive appeals and leaves Language alone. Mean absolute error per criterion under leave-one-out fell from 0.82 to 0.45 of a level. That sample is the skewed case described above, so it shows the method works on middling speeches and nothing about strong ones.

Known limit, to be stated on the page: an adjustment corrects a consistent bias. It cannot recover a distinction the AI does not make. If the AI gives 5 to speeches the rater scores 4 and to speeches the rater scores 5, the table can only pick one of them. The page reports this per criterion as "the AI gave the same level to speeches you scored differently" with the counts.

## How it is applied

- In the scorer, after the model's scores, the code-scored criteria and the audio criteria are assembled, and before the too-few-assessed guard and the visual feedback gate.
- For each assessed criterion that has an entry in the activity's active calibration, `score` becomes the adjusted level. The criterion entry keeps the AI's level as `ai_score` and gains `calibrated: true`. No schema change to the score table: both live in the existing `scores` JSON.
- Totals, percentage, gradebook and completion use the adjusted level.
- Learners see the adjusted level only. Teachers see, on the grading screen and the submissions report, "AI gave 5; adjusted to 4 by the calibration applied on (date)".
- The model's written feedback is not rewritten. It was written for the AI's level, so it can read slightly more positive than the adjusted level. Accepted for 0.10.0.
- A calibration is tied to the rubric it was fitted on (rubric id plus a hash of criterion names and maximum scores). If the activity's rubric changes, the calibration stops applying and the page says so. Samples and marks are kept, and marks for criteria that still exist by name are reused.
- Teacher scores are never adjusted.

## How samples get their AI scores

- Every sample is scored by the production scoring path: same prompt builder, same model route, same temperature, same code-scored criteria. Scoring runs in an adhoc task, never in the web request (D6). It writes to the calibration tables only, never to `presenterai_score`, and the active calibration is not applied to it.
- A real attempt added as a sample is scored afresh the same way, from its stored transcript (and audio, where audio criteria are on), so old scores from earlier versions are not compared.
- Generation and sample scoring are AI calls: they are logged in `presenterai_aiusage` against the instructor, need `mod/presenterai:useai`, and are rate limited (generation: 2 runs per instructor per hour).
- Generated transcripts are stored with the sample. A real-attempt sample stores the recording id, not a copy of the transcript; if the recording or its transcript is deleted, the sample is dropped from the comparison.

## Data

Three new tables (names final, fields indicative):

- `presenterai_calsample`: id, presenteraiid, kind (generated or attempt), recordingid (nullable), transcript (nullable), durationseconds, aiscores (JSON, nullable), aistatus (pending, scored, failed), createdby, timecreated.
- `presenterai_calmark`: id, sampleid, userid, scores (JSON: criterion name to level), comment, timemodified. Unique on (sampleid, userid).
- `presenterai_calibration`: id, presenteraiid, rubricid, rubrichash, mapping (JSON: criterion name to level table), stats (JSON: per-criterion sample counts and before/after error), active (0 or 1), appliedby, timeapplied. At most one active row per activity; earlier rows are kept as history.

## Access, privacy, backup

- New capability `mod/presenterai:calibrate`, given to editing teachers and managers by default. Adding a real attempt as a sample also needs `viewallattempts`.
- A rater's marks are personal data of the rater: the privacy provider exports and deletes them. Generated samples are not personal data. A real-attempt sample is covered by the existing handling of the learner's recording, and is removed when the recording is.
- Backup and restore: the active calibration and generated samples always travel with the activity. Marks and real-attempt samples travel only when user data is included.
- Deleting the activity deletes all three tables' rows for it. Course reset with "delete attempts" removes real-attempt samples.

## Calls made after the builder check (designer's, not the requester's)

- **Audio criteria.** A table for a criterion flagged as judged from audio is fitted only on real-attempt samples whose AI score came from the audio, and is applied only when the score being adjusted also came from the audio. A transcript-based fallback score for that criterion is left as the AI gave it.
- **Model.** A calibration records the scoring route and model it was fitted on. If the site's scoring model changes, the calibration stops applying, exactly as for a rubric change, and the page says why and offers to rescore the samples and refit.
- **Apply.** The instructor ticks which of the offered criteria to apply (all ticked by default). Apply writes a new active row and retires the previous one; the fit and the leave-one-out check are recomputed at that moment from the current samples and marks.
- **Which calibration touched a score.** The adjusted criterion entry stores `calibrationid` alongside `ai_score`. The teacher view reads the date from that row, which is kept as history even after removal.
- **Level label.** The learner sees the label of the adjusted level. The teacher view shows the AI level by number.
- **Not assessed and half levels.** A rater may leave a criterion unscored on a sample; that sample is then not counted for that criterion. A sample where the AI marked the criterion not assessed is not counted either. A median that falls half way between two levels rounds toward the AI's level.
- **Blind marking of real attempts.** Hiding the AI's score on the calibration page is enough. The page tells the rater to score before looking the attempt up elsewhere; it does not police it.

## What is left to the builder

- Page layout, templates and strings (English only).
- Whether generation is one AI call or one per sample, and the generation prompt, as long as samples vary in quality and use the activity's topic, sources and time limits.
- Class and file names, and how the comparison statistics are computed and cached.

## Testing

- Unit tests for the fitting rules: thresholds, the one-level limit, monotone repair, leave-one-out gate, multi-rater medians.
- Unit tests that the scorer applies an active calibration, keeps `ai_score`, skips code-scored, visual and unassessed criteria, and ignores a calibration whose rubric hash no longer matches.
- Tests that sample scoring writes nothing to `presenterai_score` and does not apply the active calibration.
- Privacy, backup and restore, and capability tests for the new tables and page.
- A check on dev with the COMM101 pilot activity: generate samples, score them, apply and remove a calibration, and confirm a rescored attempt shows the adjusted level to the learner and both levels to the teacher.

## Release

0.10.0, with a decision entry in docs/DECISIONS.md. PR #46 (measured Delivery metrics) is separate and stays unmerged. Dev deploy after merge. Production install needs Jeff's approval, as for every release.
