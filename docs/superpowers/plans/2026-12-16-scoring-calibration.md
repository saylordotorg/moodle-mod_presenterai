# Scoring Calibration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A "Calibrate scoring" page on each PresenterAI activity where an instructor scores sample speeches blind, sees how far the AI is from them per criterion, and applies a level-to-level adjustment in code to future AI scores (0.10.0).

**Architecture:** A pure fitting class turns (AI level, rater level) pairs into a per-criterion table. A store class holds the active calibration per activity and applies it inside `scorer::run()`. Samples (generated transcripts or real attempts) are scored by the production prompt path in an adhoc task that writes only to the calibration tables. One page (`calibrate.php`) drives everything with plain POST actions, like `rubric.php`.

**Tech Stack:** Moodle 4.5 to 5.1 activity plugin, PHP 8.1+, PHPUnit (`advanced_testcase`), Mustache, XMLDB. No new JavaScript.

**Spec:** `docs/superpowers/specs/2026-12-15-scoring-calibration-design.md` (approved 2026-12-16). Where this plan and the spec disagree, the spec wins.

## Global Constraints

- Thresholds are class constants: at least `3` samples per AI level, at least `10` per criterion, at most `1` level of movement.
- Calibration never touches: teacher scores, scores already saved, visual criteria, criteria scored in code (`source_scoring::applies()`), criteria not assessed.
- Sample scoring writes to `presenterai_calsample` only, never to `presenterai_score`, and never applies the active calibration.
- AI calls happen only in adhoc tasks (D6), need `mod/presenterai:useai` for the instructor, and are logged in `presenterai_aiusage` with the instructor as `userid`.
- No change to `scoring_prompt`. `tests/prompt_snapshot_test.php` must pass unchanged.
- New capability `mod/presenterai:calibrate`: editingteacher and manager, `CAP_ALLOW`, `captype` write, `CONTEXT_MODULE`.
- English strings only, in `lang/en/presenterai.php`, kept in the file's alphabetical order. US English, no em dashes, say "SME" not "expert".
- Version `2026121600`, release `0.10.0`. The upgrade step ends with `upgrade_mod_savepoint(true, 2026121600, 'presenterai')`.
- CI gates (run before every push): `ci/vendor/bin/phpcs --standard=moodle --extensions=php --ignore=.superpowers,node_modules,vendor --runtime-set moodleRoot ~/Sites/moodle .` exits 0; PHPUnit runs on PostgreSQL in CI, so a test that needs real commits calls `$this->preventResetByRollback()`; every class and method has a phpdoc block; Mustache templates carry an example context.
- Every new PHP file has the GPL header and `@package mod_presenterai`, `@copyright 2026 Saylor Academy`, as the existing files do.
- Commit messages end with the two attribution lines the session supplies.
- PR #46 stays unmerged. This work takes DECISIONS.md **D42**.

## Review Focus

1. A rubric edited after Apply (criterion renamed, maximum changed): the calibration must stop applying, with no error in scoring. Test in Task 3.
2. The site's scoring model changed after Apply: same, calibration stops applying. Test in Task 3.
3. A sample's recording deleted, or its transcript emptied, after marks were saved: the comparison skips it and the page still renders. Test in Task 6.
4. An audio-judged criterion whose score fell back to the transcript: not adjusted, and not used to fit. Tests in Tasks 3 and 6.
5. Two raters, one of whom left a criterion unscored, and a median that lands on a half level: rounds toward the AI's level. Test in Task 2.

## Calls made in this plan (planner's, not the requester's)

- Samples are scored on spoken criteria only: no slide text, no visual evidence and no previous-attempt block in the prompt. The spec excludes visual criteria, and slide vision would add cost per sample.
- Sample scoring has its own rate limit bucket (`calscore`, 40 calls per instructor per hour) so 20 samples fit. Generation uses `calgenerate`, 2 runs per hour, as the spec says.
- Generation is one AI call per sample, on the scoring route's client.
- Monotone repair is a running maximum from the lowest level up.
- The rubric hash ignores criterion order and covers only criteria that can be calibrated.

---

## File Structure

| File | Responsibility |
|---|---|
| `db/install.xml`, `db/upgrade.php`, `db/access.php`, `version.php` | Three tables, the capability, 0.10.0 |
| `classes/local/calibration_fit.php` | Pure maths: medians, table fit, monotone repair, leave-one-out |
| `classes/local/calibration.php` | Active calibration per activity: hash, load, apply to criteria, save, remove |
| `classes/local/calibration_samples.php` | Sample and mark rows: create, list, save marks, delete, score a sample |
| `classes/local/calibration_report.php` | Builds the per-criterion comparison from samples and marks |
| `classes/local/calibration_generator.php` | Generation prompt and one-sample generation |
| `classes/task/score_calibration_sample.php`, `classes/task/generate_calibration_samples.php` | Adhoc tasks |
| `classes/form/calibration_mark_form.php` | The rater's marking form |
| `classes/output/calibrate_page.php`, `templates/calibrate.mustache`, `templates/calibrate_mark.mustache`, `calibrate.php` | The page |
| `classes/local/scorer.php`, `classes/local/score_manager.php` | Extract the model step; apply the calibration; carry three new keys |
| `classes/output/attempt_row.php`, `classes/output/grade_page.php`, templates | Teacher note on adjusted criteria |
| `classes/privacy/provider.php`, `backup/moodle2/*`, `classes/local/media_purger.php`, `lib.php` | Privacy, backup, reset, delete, navigation |
| `docs/DECISIONS.md`, `README.md` | D42 and "What's new in 0.10.0" |

---

### Task 1: Schema, capability, version

**Files:**
- Modify: `db/install.xml`, `db/upgrade.php`, `db/access.php`, `version.php`, `lib.php:147` (`presenterai_delete_instance`), `lang/en/presenterai.php`
- Test: `tests/lib_test.php`, `tests/access_test.php`

**Interfaces:**
- Produces: tables below; capability `mod/presenterai:calibrate`.

`presenterai_calsample`: `id`; `presenteraiid` int 10 notnull (index); `kind` char 10 notnull (`generated` or `attempt`); `recordingid` int 10 null (index); `transcript` text null; `durationseconds` int 10 notnull default 0; `aiscores` text null (JSON list in the stored criteria shape); `aistatus` char 12 notnull default `pending` (`generating`, `pending`, `scored`, `failed`); `airoute` char 20 notnull default ''; `aimodel` char 100 notnull default ''; `createdby` int 10 notnull; `timecreated` int 10 notnull.

`presenterai_calmark`: `id`; `sampleid` int 10 notnull; `userid` int 10 notnull; `scores` text notnull (JSON: normalised criterion name to level); `comment` text null; `timemodified` int 10 notnull. Unique index on (`sampleid`, `userid`).

`presenterai_calibration`: `id`; `presenteraiid` int 10 notnull (index); `rubricid` int 10 notnull default 0; `rubrichash` char 40 notnull; `route` char 20 notnull default ''; `model` char 100 notnull default ''; `mapping` text notnull; `stats` text null; `active` int 1 notnull default 0; `appliedby` int 10 notnull; `timeapplied` int 10 notnull.

- [ ] **Step 1: Write failing tests.** In `tests/lib_test.php` add `test_delete_instance_removes_calibration_rows`: insert one row in each new table for an instance (a mark on its sample), call `presenterai_delete_instance()`, assert all three tables have 0 rows for it. In `tests/access_test.php` add `test_calibrate_capability_archetypes`: an editing teacher has `mod/presenterai:calibrate` in the module context, a non-editing teacher and a student don't.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter 'test_delete_instance_removes_calibration_rows|test_calibrate_capability_archetypes' mod/presenterai/tests` from the Moodle root. Expected: FAIL (table doesn't exist).
- [ ] **Step 3: Add the tables** to `db/install.xml` and an `if ($oldversion < 2026121600)` block in `db/upgrade.php` that creates each with `$dbman->table_exists()` guards. Add the capability. Bump `version.php`. Add strings `presenterai:calibrate` = "Calibrate AI scoring against instructor scores" and the three `privacy:metadata` table strings needed later can wait for Task 9.
- [ ] **Step 4: Delete the rows** in `presenterai_delete_instance()`: marks for the instance's samples, then samples, then calibrations.
- [ ] **Step 5: Run the two tests.** Expected: PASS. Run the savepoint check: `php ci/vendor/bin/moodle-plugin-ci savepoints .` exits 0.
- [ ] **Step 6: Commit** `Calibration: tables, capability and 0.10.0 version`.

### Task 2: The fitting maths

**Files:**
- Create: `classes/local/calibration_fit.php`
- Test: `tests/calibration_fit_test.php`

**Interfaces:**
- Produces (all `public static`, pure, no DB):
  - `const MIN_PER_LEVEL = 3; const MIN_PER_CRITERION = 10; const MAX_SHIFT = 1;`
  - `median(array $values): float` (list of numbers, at least one)
  - `round_toward(float $value, int $ailevel): int`: nearest whole level; an exact half goes to the side nearer `$ailevel`
  - `fit(array $pairs, int $max): array`: `$pairs` is a list of `['ai' => int, 'human' => float]`; returns `[1 => int, ..., $max => int]`
  - `mae(array $pairs, ?array $table = null): float`: mean of `abs(adjusted - human)`, `adjusted` is `$table[ai] ?? ai`
  - `leave_one_out(array $pairs, int $max): array`: `['before' => float, 'after' => float]`, `after` fits on all pairs but one and tests on that one
  - `offered(array $pairs, int $max): bool`: count at least `MIN_PER_CRITERION`, the fitted table changes at least one level, and `after < before`

- [ ] **Step 1: Write the failing tests** in `tests/calibration_fit_test.php` (`final class calibration_fit_test extends \basic_testcase`, `@covers \mod_presenterai\local\calibration_fit`):

```php
public function test_levels_with_fewer_than_three_samples_keep_the_ai_level(): void {
    $pairs = [['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 3.0]];
    $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5], calibration_fit::fit($pairs, 5));
}

public function test_moves_at_most_one_level(): void {
    $pairs = array_fill(0, 4, ['ai' => 5, 'human' => 2.0]);
    $this->assertSame(4, calibration_fit::fit($pairs, 5)[5]);
}

public function test_monotone_repair_is_a_running_maximum(): void {
    // AI 3 would go up to 4, AI 4 would go down to 3: 4 is raised to match.
    $pairs = array_merge(
        array_fill(0, 3, ['ai' => 3, 'human' => 4.0]),
        array_fill(0, 3, ['ai' => 4, 'human' => 3.0])
    );
    $table = calibration_fit::fit($pairs, 5);
    $this->assertSame(4, $table[3]);
    $this->assertSame(4, $table[4]);
}

public function test_half_way_median_rounds_toward_the_ai_level(): void {
    $this->assertSame(5, calibration_fit::round_toward(4.5, 5));
    $this->assertSame(4, calibration_fit::round_toward(4.5, 3));
    $this->assertSame(4, calibration_fit::round_toward(4.5, 4));
    $this->assertSame(5, calibration_fit::round_toward(4.6, 3));
}

public function test_median(): void {
    $this->assertSame(4.0, calibration_fit::median([5, 4, 3]));
    $this->assertSame(4.5, calibration_fit::median([4, 5]));
}

public function test_leave_one_out_and_offered(): void {
    // Twelve speeches the AI gave 5 and the rater gave 4: a consistent bias.
    $pairs = array_fill(0, 12, ['ai' => 5, 'human' => 4.0]);
    $loo = calibration_fit::leave_one_out($pairs, 5);
    $this->assertSame(1.0, $loo['before']);
    $this->assertSame(0.0, $loo['after']);
    $this->assertTrue(calibration_fit::offered($pairs, 5));
    // Nine is under the criterion minimum.
    $this->assertFalse(calibration_fit::offered(array_slice($pairs, 0, 9), 5));
}

public function test_not_offered_when_the_ai_already_agrees(): void {
    $pairs = array_fill(0, 12, ['ai' => 4, 'human' => 4.0]);
    $this->assertFalse(calibration_fit::offered($pairs, 5));
}

public function test_not_offered_when_the_table_makes_held_out_samples_worse(): void {
    // AI 5 split evenly between rater 5 and rater 3: no table helps.
    $pairs = [];
    for ($i = 0; $i < 6; $i++) {
        $pairs[] = ['ai' => 5, 'human' => 5.0];
        $pairs[] = ['ai' => 5, 'human' => 3.0];
    }
    $this->assertFalse(calibration_fit::offered($pairs, 5));
}

public function test_eight_mostly_middling_samples_fit_but_are_not_offered(): void {
    // Shaped like the 2026-12-15 SME check: the AI gave 5, the SME mostly 4.
    $pairs = [
        ['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 3.0], ['ai' => 5, 'human' => 4.0],
        ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 4.0],
        ['ai' => 5, 'human' => 4.0], ['ai' => 5, 'human' => 5.0],
    ];
    $this->assertSame(4, calibration_fit::fit($pairs, 5)[5]);
    $this->assertFalse(calibration_fit::offered($pairs, 5), 'Eight samples is under the minimum of ten.');
}
```

- [ ] **Step 2: Run** `vendor/bin/phpunit mod/presenterai/tests/calibration_fit_test.php`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement `calibration_fit`.** `fit()`: start from the identity table; for each AI level with at least `MIN_PER_LEVEL` pairs take `round_toward(median(humans), level)`, clamp to `level ± MAX_SHIFT` and to `1..$max`; then a running maximum from level 2 upward. Pairs whose `ai` is outside `1..$max` are ignored.
- [ ] **Step 4: Run the test file.** Expected: PASS.
- [ ] **Step 5: Commit** `Calibration: fitting rules`.

### Task 3: The active calibration, applied in the scorer

**Files:**
- Create: `classes/local/calibration.php`
- Modify: `classes/local/scorer.php` (`run()` after `audio_criteria::apply`, and `reapply_rubric()`), `classes/local/score_manager.php` (`clean_ai_criteria()`, `decode_criteria()`)
- Test: `tests/calibration_test.php`, `tests/scorer_test.php`, `tests/score_manager_test.php`

**Interfaces:**
- Consumes: `rubric_manager::resolve()`, `rubric_manager::normalise_name()`, `source_scoring::applies()`, `sources::parse()`, `route_resolver::client_for(route_resolver::PURPOSE_SCORE)`, `audio_criteria::BASIS_AUDIO`.
- Produces, in `mod_presenterai\local\calibration` (all `public static`):
  - `eligible(array $criteria, \stdClass $instance): array`: normalised name => resolved criterion, for criteria that are not visual and not code scored for this instance
  - `rubric_hash(array $eligible): string`: `sha1` of the JSON of `[name => max_score]` sorted by normalised name
  - `current_model(): array`: `['route' => string, 'model' => string]` of the scoring client, both `''` when none
  - `active(int $presenteraiid): ?\stdClass`: the active row, with `mapping` decoded to `[normalised name => [level => level]]` in `->tables`
  - `state(\stdClass $instance, \context $ctx): array`: `['row' => ?\stdClass, 'applies' => bool, 'reason' => '' | 'rubric' | 'model']`
  - `apply_to_criteria(array $criteria, \stdClass $instance, \context $ctx): array`
  - `save(\stdClass $instance, \context $ctx, array $tables, array $stats, int $userid): int`: retires the active row, inserts a new active one, in one transaction
  - `remove(int $presenteraiid): void`: sets `active = 0`; rows are kept
  - `describe(array $criterion): ?array`: `['ai' => int, 'adjusted' => int, 'time' => int]` for a decoded criterion that has `calibrated`, else null; `time` is `timeapplied` of row `calibrationid`, 0 when the row is gone

`apply_to_criteria()` rules: return the input unchanged unless `state()['applies']`. For each entry whose normalised name has a table, that is assessed, whose score is in the table, and whose table entry differs from the score: skip it when the rubric criterion is flagged `audio` and the entry's `basis` is not `audio_criteria::BASIS_AUDIO`; otherwise set `ai_score` to the old score, `score` to the table's level, `calibrated` to `true`, `calibrationid` to the row id. An entry the table leaves at the same level gets no new keys.

- [ ] **Step 1: Write failing tests** in `tests/calibration_test.php` (`advanced_testcase`, `resetAfterTest`), using the plugin generator to create an instance and `route_resolver::set_test_client()` with `scorer_test::fake_client()`:
  - `test_hash_ignores_order_and_changes_with_a_name_or_maximum`
  - `test_save_retires_the_previous_active_row`: two saves leave one active row and two rows in total
  - `test_apply_adjusts_and_keeps_ai_score`: table `[5 => 4]` on `introduction`; an entry with score 5 comes back with `score` 4, `ai_score` 5, `calibrated` true, `calibrationid` the row id; an entry with score 3 is unchanged and has no `calibrated` key
  - `test_apply_skips_unassessed_visual_and_code_scored`
  - `test_apply_skips_audio_criterion_scored_from_the_transcript`: `basis` `transcript` unchanged, `basis` `audio` adjusted
  - `test_stops_applying_when_the_rubric_changes`: after `save()`, change the instance's rubric so a criterion name differs; `state()` gives `applies` false, `reason` `rubric`, and `apply_to_criteria()` returns its input
  - `test_stops_applying_when_the_model_changes`: after `save()`, swap the test client for one whose `model()` differs; `reason` is `model`
  - `test_remove_keeps_the_row_and_describe_still_finds_its_date`
- [ ] **Step 2: Run** `vendor/bin/phpunit mod/presenterai/tests/calibration_test.php`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement `calibration`.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Write failing scorer tests** in `tests/scorer_test.php`:
  - `test_active_calibration_adjusts_the_saved_score`: save a calibration `[5 => 4]` for one criterion, score a recording whose fake answer gives 5 there; the saved row's `scores` JSON has `score` 4, `ai_score` 5, `calibrated` true, `calibrationid`; `rawsum` uses 4; the entry's `level` is the rubric's label for level 4
  - `test_no_calibration_leaves_scores_json_without_the_new_keys`
  In `tests/score_manager_test.php`: `test_decode_criteria_reads_calibration_keys` (and ignores `ai_score` when `calibrated` is absent or `ai_score` is not an integer in `0..max_score`).
- [ ] **Step 6: Run them.** Expected: FAIL.
- [ ] **Step 7: Wire it in.** In `scorer::run()`, directly after the `audio_criteria::apply(...)` line and before `enough_spoken_assessed`: `$criteria = calibration::apply_to_criteria($criteria, $instance, $ctx);`. In `reapply_rubric()`, `clean_ai_criteria()` and `decode_criteria()`, carry `ai_score` (int, clamped to `0..max`), `calibrated` (true) and `calibrationid` (int > 0) only when the incoming entry has `calibrated === true`, the same way `basis` is carried.
- [ ] **Step 8: Run** `vendor/bin/phpunit mod/presenterai/tests/scorer_test.php mod/presenterai/tests/score_manager_test.php mod/presenterai/tests/prompt_snapshot_test.php mod/presenterai/tests/visual_pipeline_test.php`. Expected: PASS.
- [ ] **Step 9: Commit** `Calibration: apply the active calibration to AI scores`.

### Task 4: Samples, and scoring them by the production path

**Files:**
- Create: `classes/local/calibration_samples.php`, `classes/task/score_calibration_sample.php`
- Modify: `classes/local/scorer.php` (extract `model_criteria()` from `run()`), `classes/local/ai/rate_limiter.php` (two constants pairs), `lang/en/presenterai.php` (task name)
- Test: `tests/calibration_samples_test.php`, `tests/scorer_test.php`

**Interfaces:**
- Consumes: Task 3's `calibration::eligible()`, `calibration::current_model()`.
- Produces:
  - `scorer::model_criteria(array $in): array` (`public static`). `$in` keys: `instance` (\stdClass), `ctx` (\context_module), `prompted` (normalised name => criterion), `transcript` (string), `prompt` (array of the remaining `scoring_prompt::build()` parameters: `topictitle`, `durationseconds`, `slides`, `visualblock`, `wantsummary`, `previous`), `userid` (int, for the usage row), `recordingid` (int, 0 for none), `bucket` (string), `bucketmax` (int), `bucketwindow` (int). Returns `['criteria' => array[], 'decoded' => array]`, the criteria as they stand after `add_code_scored()`. It holds, moved unchanged from `run()`: the code-scored split, `scoring_prompt::build()`, the client and rate limit, the options, `generate_scores()`, `allowlist()`, `fill_missing()`, `add_code_scored()`. `run()` calls it with bucket `score`, `rate_limiter::SCORE_MAX`, `rate_limiter::SCORE_WINDOW`.
  - `rate_limiter::CALSCORE_MAX = 40`, `CALSCORE_WINDOW = 3600`, `CALGENERATE_MAX = 2`, `CALGENERATE_WINDOW = 3600`.
  - `calibration_samples` (all `public static`):
    - `const KIND_GENERATED = 'generated'; const KIND_ATTEMPT = 'attempt'; const MAX_GENERATED = 20; const DEFAULT_GENERATED = 8;`
    - `const STATUS_GENERATING = 'generating'; STATUS_PENDING = 'pending'; STATUS_SCORED = 'scored'; STATUS_FAILED = 'failed';`
    - `add_generated_placeholders(int $presenteraiid, int $count, int $userid): int[]` (ids, status `generating`)
    - `add_attempt(\stdClass $instance, int $recordingid, int $userid): int`: throws `\invalid_parameter_exception` when the recording is not this activity's, has no transcript, or is already a sample; status `pending`; queues scoring
    - `list(int $presenteraiid): array`: rows by id, each with `->usable` false when an attempt sample's recording is gone or has an empty transcript
    - `transcript(\stdClass $sample): string`
    - `save_mark(int $sampleid, int $userid, array $scores, string $comment): void`: `$scores` is normalised name => int level; names not in the eligible set and levels outside `1..max` are dropped; upsert on (sampleid, userid)
    - `marks(array $sampleids): array`: sampleid => list of mark rows with `->levels` decoded
    - `delete(int $sampleid): void` (marks too)
    - `score(int $sampleid): void`: the work of the task (below)
    - `queue_scoring(int $sampleid, int $runat = 0): void`
    - `rescore_all(int $presenteraiid): int`: sets every usable sample to `pending` and queues it; returns the count
  - `task\score_calibration_sample` (adhoc): custom data `sampleid`; `execute()` calls `calibration_samples::score()`.

`calibration_samples::score()`: load the sample, its instance and module context; return quietly when any is gone. Require `mod/presenterai:useai` for `createdby` and `route_resolver::ai_ready()`, else status `failed`. Build `prompted` from `calibration::eligible()`. Call `scorer::model_criteria()` with `userid` = `createdby`, `recordingid` = the sample's or 0, bucket `calscore`, and a prompt with empty `slides`, `visualblock`, `previous` and `wantsummary` false. For an attempt sample call `audio_criteria::apply()` with the recording row. Store the criteria as JSON in `aiscores`, with `airoute` and `aimodel` from `calibration::current_model()`, status `scored`. On `ai_exception` with reason `RATE_LIMITED`, queue again at `time() + max(60, $e->retryafter)` and leave status `pending`; a transient one is rethrown for the task to retry; any other failure sets `failed`. It never calls `score_manager` or `calibration::apply_to_criteria()`.

- [ ] **Step 1: Write the failing refactor guard** in `tests/scorer_test.php`: `test_model_criteria_returns_allowlisted_criteria_and_logs_usage` (fake client; one `presenterai_aiusage` row with the given `userid` and `recordingid` 0).
- [ ] **Step 2: Run it.** Expected: FAIL, method not found.
- [ ] **Step 3: Extract `model_criteria()`** and have `run()` call it. No behavior change.
- [ ] **Step 4: Run** the whole `tests/scorer_test.php`, `tests/prompt_snapshot_test.php` and `tests/score_recording_task_test.php`. Expected: PASS.
- [ ] **Step 5: Write failing tests** in `tests/calibration_samples_test.php`:
  - `test_scoring_a_generated_sample_stores_ai_scores_and_no_score_row`: asserts `presenterai_score` count is 0, status `scored`, `aimodel` set, usage row's `userid` is the instructor
  - `test_scoring_does_not_apply_the_active_calibration`: with an active `[5 => 4]`, the stored `aiscores` entry is 5 with no `calibrated` key
  - `test_visual_and_code_scored_criteria_are_not_in_the_sample_scores`
  - `test_add_attempt_rejects_another_activitys_recording_and_duplicates`
  - `test_attempt_sample_is_unusable_after_its_transcript_is_emptied`
  - `test_save_mark_upserts_and_drops_unknown_names_and_bad_levels`
  - `test_instructor_without_useai_fails_the_sample`
  - `test_rate_limited_sample_is_queued_again_and_stays_pending`
- [ ] **Step 6: Run.** Expected: FAIL.
- [ ] **Step 7: Implement** `calibration_samples`, the task and its name string `calibration_score_task`.
- [ ] **Step 8: Run** the test file. Expected: PASS.
- [ ] **Step 9: Commit** `Calibration: samples scored by the production path`.

### Task 5: Generating sample speeches

**Files:**
- Create: `classes/local/calibration_generator.php`, `classes/task/generate_calibration_samples.php`
- Modify: `classes/local/ai/usage.php` (add `ACTION_CAL_GENERATE = 'cal_generate'`), `lang/en/presenterai.php`
- Test: `tests/calibration_generator_test.php`

**Interfaces:**
- Consumes: `calibration_samples::add_generated_placeholders()`, `queue_scoring()`, `STATUS_*`; `rate_limiter::CALGENERATE_*`; `usage::record()`.
- Produces:
  - `calibration_generator::TIERS = ['weak', 'middling', 'strong']`
  - `calibration_generator::tiers_for(int $count): array`: `$count` tiers, as even as possible, extra ones going to `middling` then `weak`, then shuffled
  - `calibration_generator::prompt(\stdClass $instance, \context $ctx, string $tier): array`: `['system' => string, 'user' => string]`
  - `calibration_generator::generate(\stdClass $sample, \stdClass $instance, \context_module $ctx, string $tier): void`: one AI call, fills `transcript` and `durationseconds`, sets status `pending`, queues scoring; on failure sets `failed`
  - `calibration_generator::start(\stdClass $instance, int $count, int $userid): int`: clamps `$count` to `1..MAX_GENERATED`, throws `ai_exception` (reason `RATE_LIMITED`) when `rate_limiter::hit('calgenerate', ...)` is true, makes placeholders, queues one `generate_calibration_samples` task with `sampleids` and `tiers`; returns the count
  - `task\generate_calibration_samples` (adhoc): custom data `sampleids`, `tiers`; `execute()` generates each sample still in status `generating`

The prompt tells the model to write only the spoken words of one learner's speech as plain text, on the activity's topic (first topic title, else the activity name), for the presentation type and speaking level, at about 140 words per minute for a length between `minseconds` and `maxseconds` (midpoint; 3 minutes when both are 0), citing aloud from the activity's source list when it has one. The tier sets quality: `weak` has no clear thesis, thin or missing support, an abrupt ending and few or no citations; `middling` has a thesis and some structure but uneven support, plain language and a brief conclusion; `strong` meets every top-level rubric description. The rubric's criterion names and level 5 and level 1 descriptions are included so the tiers differ on what the rubric measures. The model must not state the quality or include headings or stage directions. `durationseconds` is `round(wordcount / 140 * 60)`. The reply goes through `scorer::model_text()` and is rejected (status `failed`) when shorter than `scorer::MIN_TRANSCRIPT_CHARS`.

- [ ] **Step 1: Write failing tests:**
  - `test_tiers_are_spread_evenly`: `tiers_for(8)` has 3 middling, 3 weak, 2 strong; `tiers_for(3)` has one of each; `tiers_for(1)` is `['middling']`
  - `test_prompt_names_topic_sources_and_time_limits_and_never_the_word_tier_label_as_output`: the user prompt contains the topic title, each source line and the target word count
  - `test_generate_fills_the_transcript_and_queues_scoring`: status `pending`, one adhoc `score_calibration_sample` task queued, one usage row with action `cal_generate` and the instructor's id
  - `test_short_reply_fails_the_sample`
  - `test_third_run_in_an_hour_is_refused`: with `rate_limiter::set_test_now()`, the third `start()` throws and adds no rows
  - `test_start_clamps_the_count_to_twenty`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the generator, the task and its name string `calibration_generate_task`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `Calibration: generate sample speeches`.

### Task 6: The comparison

**Files:**
- Create: `classes/local/calibration_report.php`
- Test: `tests/calibration_report_test.php`

**Interfaces:**
- Consumes: `calibration_samples::list()`, `marks()`; `calibration::eligible()`, `current_model()`; `calibration_fit`.
- Produces: `calibration_report::build(\stdClass $instance, \context $ctx): array`:

```php
[
    'samples' => int,           // usable samples with AI scores and at least one mark
    'stale' => int,             // scored samples whose airoute/aimodel differ from the current model (left out)
    'criteria' => [             // one per eligible criterion, in rubric order
        [
            'key' => string, 'name' => string, 'max' => int,
            'n' => int,                       // pairs counted
            'gap' => float,                   // mean of (ai - human), 2 decimals
            'exact' => int,                   // pairs where ai equals the rounded human level
            'raterlevels' => [1 => int, ...], // how many samples the raters put at each level
            'fewtop' => bool,                 // fewer than 2 samples at the top level
            'raterspread' => ?float,          // mean absolute difference between raters, null with one rater
            'table' => [1 => int, ...],
            'before' => float, 'after' => float,
            'offered' => bool,
            'mixed' => [                      // AI levels given to speeches the raters scored differently
                ['ai' => int, 'levels' => [int => int]],
            ],
            'audio' => bool,
        ],
    ],
]
```

Pair rules: one pair per usable, scored, non-stale sample and criterion, where the AI entry is assessed and at least one rater gave a level; `human` is the median of the raters' levels. For a criterion flagged `audio`, only attempt samples whose AI entry has `basis` `audio` count. `mixed` lists an AI level when its samples' rounded human levels span more than one level, each with at least 2 samples.

- `calibration_report::tables_to_apply(array $report, array $keys): array`: normalised name => table, for the offered criteria named in `$keys`.

- [ ] **Step 1: Write failing tests:**
  - `test_counts_gap_exact_and_offer_for_a_consistent_bias`: 12 samples, AI 5 and one rater 4 on one criterion: `n` 12, `gap` 1.0, `exact` 0, `offered` true, `table[5]` 4
  - `test_two_raters_use_the_median_and_report_their_spread`
  - `test_unscored_criterion_and_ai_not_assessed_are_left_out`
  - `test_deleted_recording_sample_is_skipped`: delete the recording row of an attempt sample that has marks; `build()` returns without error and doesn't count it
  - `test_audio_criterion_counts_only_attempt_samples_scored_from_audio`
  - `test_stale_model_samples_are_counted_as_stale_and_left_out`
  - `test_mixed_levels_are_reported`
  - `test_fewtop_warns_when_under_two_samples_reach_the_top_level`
  - `test_tables_to_apply_takes_only_offered_and_ticked_criteria`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** `calibration_report`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** `Calibration: comparison of AI and rater scores`.

### Task 7: The page

**Files:**
- Create: `calibrate.php`, `classes/output/calibrate_page.php`, `classes/form/calibration_mark_form.php`, `templates/calibrate.mustache`, `templates/calibrate_mark.mustache`
- Modify: `lib.php:420` (`presenterai_extend_settings_navigation`), `lang/en/presenterai.php`, `styles.css` only if needed
- Test: `tests/calibrate_page_test.php`, `tests/template_a11y_test.php` (add the two templates to its list), `tests/lib_test.php`

**Interfaces:**
- Consumes: everything from Tasks 3 to 6.
- Produces:
  - `calibrate.php?id=<cmid>` with `action` one of `''`, `generate`, `addattempts`, `mark`, `deletesample`, `rescore`, `apply`, `remove`. Every action but `''` and the display of `mark` is a POST with `require_sesskey()`. The page needs `mod/presenterai:calibrate`; `generate` and `rescore` also need `mod/presenterai:useai`; `addattempts`, and showing the attempt picker, also need `mod/presenterai:viewallattempts`.
  - `calibrate_page implements \renderable, \templatable` with `__construct(\stdClass $instance, \cm_info $cm, \context_module $ctx, int $userid)` and `export_for_template()`.
  - `calibration_mark_form`: custom data `criteria` (eligible, with levels), `sample`; one `select` per criterion named `level_<index>` with options "Not scored" then `1..max` (labelled with the rubric's level label where there is one), and a `comment` textarea. `get_levels(): array` returns normalised name => int for the scored ones.

Page content, top to bottom:
1. A short explanation, including the known limit ("An adjustment corrects a consistent lean. It can't tell apart speeches the AI scores the same.") and the note to score real attempts before looking them up elsewhere.
2. Status box: the active calibration (who, when, which criteria and their tables) with a "Remove calibration" button; or "stopped applying" with the reason (`rubric` or `model`) and a "Score the samples again" button for `model`; or "No calibration is applied."
3. Samples table: number, kind, length, AI status, "your scores" (Score / Edit link), raters count, delete button. A generated sample shows "Sample N"; an attempt sample shows the learner's name and attempt date. The AI's scores for a sample are shown only when the current user has a saved mark for it.
4. "Generate sample speeches" form (number, default 8, 1 to 20) and "Add real attempts" form (checkboxes of this activity's scored attempts with a transcript that aren't samples yet, visible-group rules via `access::visible_learner_ids()`).
5. Comparison table from `calibration_report::build()`: per criterion the columns `n`, average gap, exact matches, how many samples the raters put at each level, proposed adjustment in words ("AI 5 becomes 4"), error before and after on held-out samples, and warnings (`fewtop`, `mixed`, not enough samples, audio criteria need real attempts). Offered criteria have a ticked checkbox inside the Apply form.
6. "Apply" button, shown only when at least one criterion is offered.

The mark screen (`action=mark&sampleid=N`) shows the transcript, the recording player for an attempt sample (reuse the playback the grade page uses), and the form. It never shows AI scores. Saving returns to the main page.

`apply` recomputes the report at that moment, takes `calibration_report::tables_to_apply()` for the ticked keys, and calls `calibration::save()` with stats `[key => ['n', 'before', 'after']]`. With nothing to apply it redirects with a notice.

- [ ] **Step 1: Write failing tests** in `tests/calibrate_page_test.php`:
  - `test_ai_scores_are_hidden_until_the_viewer_has_marked_the_sample`: exported context for a scored sample has no AI levels for a user with no mark, and has them after `save_mark()`
  - `test_apply_form_lists_only_offered_criteria`
  - `test_stopped_reason_is_exported_when_the_rubric_changed`
  - `test_attempt_picker_is_empty_without_viewallattempts`
  - `test_mark_form_returns_levels_by_normalised_name_and_skips_not_scored`
  In `tests/lib_test.php`: `test_navigation_adds_calibrate_for_the_capability_only` (node key `mod_presenterai_calibrate`).
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the output class, form, templates (with example contexts) and strings.
- [ ] **Step 4: Implement `calibrate.php`**, following `rubric.php` for setup, navbar and redirects, and add the navigation node "Calibrate scoring" after Rubrics.
- [ ] **Step 5: Run** the tests plus `tests/template_a11y_test.php`, and `php ci/vendor/bin/moodle-plugin-ci mustache .`. Expected: PASS.
- [ ] **Step 6: Commit** `Calibration: the Calibrate scoring page`.

### Task 8: Showing the adjustment to teachers

**Files:**
- Modify: `classes/output/attempt_row.php` (the method documented at line 287 that builds `criteria`), `classes/output/grade_page.php`, `templates/grade.mustache`, `templates/attempts.mustache`, `templates/latest.mustache` (no change expected; confirm), `lang/en/presenterai.php`
- Test: `tests/attempt_row_test.php`, `tests/grade_page_test.php`, `tests/view_page_test.php`

**Interfaces:**
- Consumes: `calibration::describe()`, `score_manager::decode_criteria()`.
- Produces: string `calibration_adjusted_note` = "AI gave {$a->ai}; adjusted to {$a->adjusted} by the calibration applied on {$a->date}." and `calibration_adjusted_note_nodate` for a missing row. A criterion context key `adjusted` (the note, or absent) that is set only when the viewer may grade.

- [ ] **Step 1: Write failing tests:**
  - `tests/grade_page_test.php`: `test_adjusted_criterion_shows_both_levels_to_a_teacher` (the exported AI criteria carry the note with 5, 4 and the formatted date)
  - `tests/attempt_row_test.php`: `test_learner_row_has_no_adjustment_note_and_shows_the_adjusted_level` (scoretext uses 4, the level label is level 4's, no `adjusted` key and the string "AI gave" is nowhere in the exported context); `test_teacher_row_has_the_note`
  - `tests/view_page_test.php`: `test_learner_view_never_contains_ai_score`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Add the note where a teacher sees AI criteria: the grading screen's AI score panel and the submissions report's attempt detail. Render it as `<br><small class="text-muted">{{adjusted}}</small>` beside the existing `basis` line.
- [ ] **Step 4: Run** the three test files and `tests/report_page_test.php`. Expected: PASS.
- [ ] **Step 5: Commit** `Calibration: show the AI's level and the adjusted level to teachers`.

### Task 9: Privacy, backup and restore, reset, purge

**Files:**
- Modify: `classes/privacy/provider.php`, `backup/moodle2/backup_presenterai_stepslib.php`, `backup/moodle2/restore_presenterai_stepslib.php`, `classes/local/media_purger.php` (`purge_instance`, `purge_user`, `purge_recordings`), `lang/en/presenterai.php`
- Test: `tests/privacy_provider_test.php`, `tests/backup_restore_test.php`, `tests/course_reset_test.php`, `tests/media_purger_test.php`

**Interfaces:**
- Consumes: the three tables.
- Produces: no new public API.

Rules:
- Privacy metadata for `presenterai_calmark` (userid, scores, comment, timemodified), `presenterai_calsample` (createdby, recordingid, timecreated) and `presenterai_calibration` (appliedby, timeapplied). A rater's marks put the activity's context in their context list and user list, are exported under a "Calibration scores" subcontext, and are deleted for the user. `createdby` and `appliedby` are set to 0 on user deletion, the rows are kept. Deleting all users' data in a context deletes marks and attempt samples and zeroes `createdby` and `appliedby`.
- Purging recordings (course reset, a learner's deletion, a single recording's deletion) deletes the attempt samples that point at them, with their marks.
- Backup: `calibrations` (active row only) and generated `calsamples` always; `calmarks` and attempt samples only with `userinfo`. Annotate `createdby`, `appliedby`, `userid` as users and `recordingid` as a recording mapping.
- Restore: map `presenteraiid`, user ids (0 when not mapped), `recordingid` (drop an attempt sample whose recording isn't in the backup), `sampleid`, and `rubricid` (through the existing rubric mapping; 0 stays 0). `rubrichash`, `route`, `model` and `mapping` are copied as they are, so a restored calibration applies only when the restored rubric and the site's model still match. A calibration restored without user info keeps `appliedby` 0.

- [ ] **Step 1: Write failing tests:**
  - `privacy_provider_test`: `test_rater_marks_are_exported_and_deleted`, `test_metadata_lists_the_calibration_tables`, `test_deleting_a_learner_removes_their_attempt_samples`
  - `backup_restore_test`: `test_calibration_and_generated_samples_restore_without_user_data` (active calibration applies in the copy; marks and attempt samples are absent), `test_marks_and_attempt_samples_restore_with_user_data` (ids remapped)
  - `course_reset_test`: `test_reset_removes_attempt_samples_and_keeps_generated_ones_and_the_calibration`
  - `media_purger_test`: `test_purging_a_recording_deletes_its_sample_and_marks`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the four test files. Expected: PASS.
- [ ] **Step 5: Commit** `Calibration: privacy, backup and restore, reset`.

### Task 10: Docs and release checks

**Files:**
- Modify: `docs/DECISIONS.md` (add D42), `README.md` (new "What's new in 0.10.0" section above 0.9.1; a "Calibrate scoring" paragraph in the instructor section), `docs/marketplace-listing.md` if it lists features
- Test: `tests/marketplace_review_test.php` (whatever it asserts about version and docs)

- [ ] **Step 1: Write D42** in the form of D41: the decision (level-to-level adjustment in code, per activity, fitted from blind rater scores), why (the 2026-12-15 SME check; prompt, model, few-shot and cap attempts failed), the thresholds, what it can't do (separate speeches the AI scores the same; feedback text not rewritten), and what stops it (rubric or model change).
- [ ] **Step 2: Write the README section.** State that nothing changes for an activity until a teacher applies a calibration, that saved scores don't change, and that it adds three tables and one capability.
- [ ] **Step 3: Run the full gates** from the Moodle root with the plugin in place: `vendor/bin/phpunit --testsuite mod_presenterai_testsuite --fail-on-warning`, phpcs as in Global Constraints, `php ci/vendor/bin/moodle-plugin-ci phpdoc .`, `validate .`, `savepoints .`, `mustache .`, `grunt .`. Expected: all exit 0.
- [ ] **Step 4: Commit** `PresenterAI 0.10.0: scoring calibration (D42)`.

After the last task: whole-branch review, PR to `main`, CI, merge, dev deploy, then the spec's dev check on the COMM101 pilot activity (generate, score, apply, rescore an attempt, remove). Production install needs Jeff's approval.
