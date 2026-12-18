# Calibrate scoring for criteria judged from video (0.11.0)

## Why

COMM101's rubric now has a criterion judged from video stills, "Gesture and Eye
Contact" (flag `visual`), and the activity counts it (`visualscored` = 1,
`videovision` = 1). Calibrate scoring (0.10.0, 0.10.1) leaves visual criteria out:
`calibration::eligible()` drops them and a sample is scored from its transcript
alone (`'visualblock' => ''`). The SME wants to score this criterion on real
video attempts and have the AI's level adjusted the same way as the spoken
criteria.

## Goal

A visual criterion that the activity counts can be calibrated from real video
attempts that have a frame sheet. Everything else about Calibrate scoring stays
as it is.

## Non-goals

- No calibration of a visual criterion from written (generated) samples. They
  have no video.
- No change to how an attempt is scored when no calibration is applied.
- No change to the still-frame pass itself (six stills, one vision call).
- No new capability, no new page.

## Anti-goals (these would make the change a failure)

- An existing calibration stops applying because of this upgrade. The value
  `calibration::rubric_hash()` returns for an activity's spoken criteria must be
  byte-for-byte what 0.10.1 returns, whether or not the rubric has visual
  criteria.
- Scoring a calibration sample writes to the learner's recording (the stored
  visual note or its `visualevidenceat` clock), uses the learner's rate limit,
  or logs AI usage against the learner.
- A visual criterion's table is applied to a score that did not come from
  usable visual evidence, or that came from a different vision model or a
  changed visual criterion.
- The mark screen shows the AI's level to the rater.

## Approaches considered

1. **Follow the audio pattern (chosen).** Spoken criteria keep `rubric_hash()`.
   Visual criteria get their own fingerprint, recorded in the calibration's
   stats and on each sample, exactly as criteria judged from audio are tied to
   the audio model in `stats['_audio']` and `presenterai_calsample.audiomodel`.
   A change to a visual criterion or to the vision model stops only the visual
   tables. Costs one new column.
2. Put visual criteria into `rubric_hash()`. Simplest, but it changes the hash
   of every activity whose rubric has a counted visual criterion, so existing
   calibrations stop applying on upgrade, and any later edit to a visual
   criterion would stop the spoken tables too. Rejected.
3. A separate calibration row per kind of criterion. Clean separation but two
   active rows per activity, and every reader of "the active calibration"
   changes. Rejected as far more code for no gain.

## Design

### Which criteria

`calibration::eligible($criteria, $instance)` also returns a visual criterion
when all of these hold: the criterion is visual, the activity counts it
(`rubric_manager::counts(true, $instance)`), and the activity takes frames
(`visual_pipeline::takes_frames($instance)`). Code-scored criteria stay out. The
returned order is still rubric order.

Whether an entry is visual is `!empty($criterion['visual'])` on the resolved
criterion, as the rest of the plugin tests it.

### Fingerprints

- `calibration::rubric_hash($eligible, $instance)`: unchanged output. It now
  skips visual criteria in `$eligible` itself, so every caller can keep passing
  the full eligible list.
- New `calibration::visual_hash(array $eligible, \stdClass $instance): string`:
  sha1 over the visual criteria in `$eligible` (normalised name, max,
  description, levels, as `rubric_hash()` builds a criterion entry), sorted by
  name. `''` when there is no visual criterion.
- New `calibration::current_vision_model(): array` with `route` and `model` of
  `route_resolver::client_for(route_resolver::PURPOSE_VISION)`, both `''` when
  there is none.
- New `calibration::visual_key(array $eligible, \stdClass $instance): string`:
  `route . ':' . model . ':' . visual_hash`, or `''` when `visual_hash` is `''`
  or there is no vision model.
- New constant `calibration::STATS_VISUAL = '_visual'`. `calibration::save()`
  records `visual_key()` there (a string, `''` when none), next to
  `STATS_AUDIO`.

### Applying

In `calibration::apply_to_criteria()`, for an entry whose eligible criterion is
visual, the table is used only when the entry is assessed (as now) and the
calibration's recorded `STATS_VISUAL` is not `''` and equals `visual_key()` now.
A visual criterion is only ever in the scoring prompt when the attempt had
usable visual evidence, so "assessed" already means the score came from it.

`calibration::state()` gains `'visualstopped' => bool`: the calibration
applies, it has a table for a visual criterion, and the recorded visual key is
not the one now. It mirrors `audiostopped`. Existing keys keep their meaning.

A calibration saved before this version has no `STATS_VISUAL` and no visual
table, so nothing changes for it.

Check that a calibrated visual entry keeps `ai_score`, `calibrated` and
`calibrationid` through `visual_pipeline::finalise()` and
`scorer::reapply_rubric()`, as a spoken entry does today, and add a test.

### Scoring a sample

`presenterai_calsample` gets a nullable column `visualkey` (char 255): the
`visual_key()` the sample's visual pass was tried under, null when none was
tried.

In `calibration_samples::score()`, for an attempt sample when `eligible()`
holds a visual criterion and the recording has a frame sheet (`frameskey` not
empty), is not opted out (`visualoptout` empty) and is a video recording:

1. Get the visual evidence without side effects on the learner. Add a way to
   run the existing pass (`visual_pipeline`) that does not call
   `store_evidence()`, takes the rate limit from a new bucket `calvision`
   (limits: `rate_limiter::CALSCORE_MAX`, `CALSCORE_WINDOW`) keyed by the user
   the sample runs as, and records the usage row against that user. Keep the
   one implementation: refactor `evidence_unguarded()` to take those options
   rather than copy it. The learner path must behave exactly as before.
2. Rate limited: throw `ai_exception` with reason `RATE_LIMITED` so the
   existing deferral in `score()` queues the sample again. The sample must not
   be scored without its video in that case.
3. Evidence `unavailable` (no client, call failed): a transient `ai_exception`,
   so the task retries and the sample fails when retries run out.
4. Evidence `ok`: score exactly as an attempt is scored. `prompted` is the full
   eligible list, `visualblock` is
   `visual_pipeline::prompt_block($evidence, true, visual_pipeline::language_name($rec->userid), $visualnames)`,
   and `wantsummary` is true, as `scorer::run()` does. The summary is
   discarded. `visual_pipeline::finalise()` is not called: nothing here is
   shown to a learner.
5. Evidence `unusable`, or any other state: score without the visual criteria
   (they are left out of `prompted`), with `visualblock` `''` as today.

In cases 4 and 5 the sample's `visualkey` is set to `visual_key()` now. In
every other case (generated sample, no frame sheet, opted out, no visual
criterion) it is null and scoring is exactly as it is today.

The stored `rubrichash` stays `rubric_hash()`.

### Staleness

`calibration_samples::list()` also sets `hasframes` on each sample: true for an
attempt sample whose recording exists, is a video recording, has a `frameskey`
and is not opted out.

`calibration_samples::is_current()` takes one more argument, the `visual_key()`
now. A sample is also stale when `hasframes` is true, the key now is not `''`,
and the sample's `visualkey` differs from it (including null). So adding a
counted visual criterion, editing one, or changing the vision model offers
"Score the samples again" for the video samples only, and one rescoring brings
them up to date. A sample without frames never goes stale for a visual reason.

`rescorable()` and `calibration_report::build()` pass the new argument.

### Comparison

In `calibration_report`, a visual criterion's pair counts only when the sample
is an attempt, its `visualkey` equals the key now, and the AI's entry is
assessed. Its row carries `'visual' => true` (other rows false). Fit, minimum of
7 pairs, leave-one-out and the offer rule are unchanged.

### Pages

- Mark screen: a visual criterion's select is shown only for a sample with
  `hasframes`. `calibration_mark_form` already takes its criteria from the
  page, so the page passes the right list per sample. `save_mark()` drops a
  visual level on a sample without frames.
- Mark screen, video sample with a visual criterion: one sentence above the
  form saying that the criteria marked "from video" are to be judged by
  watching the recording, and that the AI judges them from six still frames.
- Main page: the comparison row of a visual criterion is labelled "judged from
  video" the way an audio criterion is labelled, and when it has fewer than
  the minimum pairs the existing "not enough samples" wording is used. A note
  says that a criterion judged from video can only be calibrated on real
  attempts recorded with video. When `visualstopped`, show a warning the way
  `audiostopped` is shown.
- All new text in `lang/en/presenterai.php`, US English, plain words, "instructor" not
  "teacher", no em dashes. Follow the existing calibration strings' style.

### Schema and version

- `db/install.xml`: `visualkey` on `presenterai_calsample`, after `audiomodel`.
- `db/upgrade.php`: add the field at the new version, with a savepoint.
- `version.php`: version `2026121701`, release `0.11.0`.
- Backup and restore, privacy provider and course reset: `visualkey` is not
  personal data; carry it wherever `audiomodel` is carried, and nowhere else.

### Docs

Update the Calibrate scoring sections of `README.md` and `docs/DECISIONS.md`
(new decision entry, next free number) and add a 0.11.0 entry wherever release
notes are kept (follow what 0.10.0 and 0.10.1 did).

## Tests

PHPUnit, following the existing calibration tests' style:

- `rubric_hash()` is identical with and without a visual criterion in the
  eligible list, and equals a hard-coded hash computed on `main` for one
  fixture rubric (compute it before changing the code).
- `eligible()`: a visual criterion is in only when counted and frames are taken.
- `visual_hash()` changes with the criterion's description, levels and max, not
  with a spoken criterion.
- `apply_to_criteria()`: visual table applied when the key matches; not applied
  when the criterion changed, the vision model changed, or the calibration has
  no `STATS_VISUAL`; the spoken tables apply in all of those cases.
- `state()` reports `visualstopped`.
- `score()`: with a fake vision client and scoring client, a video sample gets
  the visual criterion scored and `visualkey` set; the recording's
  `visualevidence` and `visualevidenceat` are untouched; the usage row is the
  rater's; a generated sample and a sample without frames are scored exactly as
  before with `visualkey` null; rate limit defers; unusable evidence scores
  without the visual criterion and sets `visualkey`.
- `is_current()` and `rescorable()`: the new stale rule, both directions.
- Report: pairs for a visual criterion only from matching video samples.
- Mark form and `save_mark()`: no visual level on a sample without frames.
- Upgrade and `install_xml_test` pass; backup and restore round-trips the column.
- A calibrated visual entry survives `finalise()` and `reapply_rubric()`.

## Left to the builder

Method placement, private helper names, exact string keys and wording within
the rules above, and how the page labels are laid out in the templates.
