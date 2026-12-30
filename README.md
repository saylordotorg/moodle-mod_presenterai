# PresenterAI for Moodle (`mod_presenterai`)

An activity module in which a learner records a video or audio presentation in the browser, optionally presents a PDF slide deck while speaking, and receives a transcript, a rubric score and written per criterion feedback.

> **Status: v1.0.1 (stable).** It's English only for now. 0.5.0 added the importer for SOLA's old speech tool (a command line tool, see [the runbook](docs/MIGRATION-RUNBOOK.md)). 0.5.1 stores the S3 secret encrypted. 0.5.2 answers the Moodle plugins directory review: a LICENSE file, explicit capability checks, stricter parameter types and database calls, and the model prompts and rubric defaults read through Moodle's string API. 0.5.3 keeps developer-only files out of the release ZIP and takes a developer's local paths out of the design docs. Releases, each with a ZIP and notes, are on the [releases page](https://github.com/saylordotorg/moodle-mod_presenterai/releases).

## What's new in 1.0.1

One new optional site setting. No new table, column or capability, and nothing changes for a site that leaves it blank.

- **Gemini address.** Site administration, PresenterAI settings, under the Gemini key. Left blank, PresenterAI calls Google as before. When set, the address stands in for `https://generativelanguage.googleapis.com/v1beta` on every Gemini call: scoring, video frames and slides, transcription and audio scoring. A site can then send Gemini requests through its own gateway, for example one that bills to a Google Cloud project instead of prepaid AI Studio credit. The Gemini key setting then holds the gateway's key. Each request still goes through Moodle's blocked hosts check.

## What's new in 1.0.0

The first stable release. It adds two limits on what a learner's upload can cost the site, from a security review of 0.10.0, and a guide to calibrating scoring. No new table, column, setting or capability.

- **A recording longer than the activity allows isn't sent to the AI.** Before, the length the browser reported was only capped, and the file itself was never checked, so a longer file was transcribed and scored at the site's cost. Now the server measures the file before any AI call. With "Path to ffmpeg" set, the server measures the length exactly. Without it, the plugin reads the length from the file (WebM, MP4 and M4A, Ogg and WAV) and, on Gemini transcription, checks it against the length Gemini reports after the first call. A recording longer than the activity's time limit plus a minute (the site's maximum caps the activity's limit) fails as too long. It isn't scored, it doesn't count toward the learner's attempts, the learner's page and the grading page say why, and a teacher can still grade it by hand. When the Gemini check is what catches it, that one transcription call has been paid for and is logged, and nothing after it runs. The stored length is corrected to the measured one when they differ by more than 2 seconds, so teachers and the AI spend log see the real length. A file whose length can't be read goes through as before. DECISIONS.md D44.
- **A slide deck is rendered once.** The recorder and the playback page used to run Ghostscript on the learner's PDF on every request, inside the web request. Rendered slide images are now cached on the server for up to 24 hours, keyed by the PDF's content, and each user renders one deck at a time. A second request while one is rendering waits up to 10 seconds; then the recorder says "Your slides are still being prepared. Wait a moment, then choose the file again." and playback shows the recording without slides. A PDF that renders to nothing isn't tried again for 10 minutes. The hourly cleanup task removes old entries, and purging all caches clears them.
- **A guide to calibrating with a subject expert.** [docs/CALIBRATION-GUIDE.md](docs/CALIBRATION-GUIDE.md) covers choosing samples, blind scoring by an SME outside Moodle, entering the scores, keeping a calibration current, and moving a calibration to another site by backup and restore.

## What's new in 0.11.0

Calibrate scoring now covers criteria judged from video, such as "Gesture and Eye Contact", on an activity that counts them and takes still frames. Calibrated video criteria and the spoken criteria are kept apart: this upgrade keeps every existing calibration applying, and a change on one side stops only that side's tables.

- **Real attempts recorded with video only.** A written sample has no video, so a criterion judged from video is scored and compared only on real attempts with still frames that the learner didn't opt out of. On those, the mark screen lists it as "from video" and asks you to judge it by watching the recording; the AI judges it from six still frames, as it does for the learner.
- **Scoring a sample changes nothing for the learner.** The still frames pass for a sample doesn't store anything on the learner's recording, and its AI use is logged and rate limited against the instructor, like the rest of sample scoring.
- **It stops when the video side moves.** A calibration records the site's vision model and the criteria judged from video. If either changes, those criteria stop being adjusted, the "Current calibration" box says so, and "Score the samples again" scores the video samples again. The spoken criteria carry on.

## What's new in 0.10.1

Calibrate scoring offers an adjustment from 7 scored samples for a criterion, down from 10. The other tests are unchanged: 3 samples at each level changed, a move of at most one level, and a lower error on samples left out of the fit.

## What's new in 0.10.0

A "Calibrate scoring" page for each activity, so an instructor or SME can check the AI's levels against their own and correct a consistent lean. It adds three tables and one capability. Nothing changes for an activity until a teacher applies a calibration, and scores already saved don't change.

- **Compare the AI with your own scores.** Open the activity's settings menu and choose "Calibrate scoring". Add sample speeches, either written by the AI on the activity's topic, sources and time limits, or real attempts from the activity. Score each one on the rubric. The AI's level for a criterion stays hidden ("Hidden until you score this criterion") until you've scored that criterion on that sample, and the comparison stays hidden while you have samples left to score (a "Show it anyway" link opens it). The attempt picker shows the 100 most recent scored attempts. Deleting a sample that raters have scored asks first, because their scores go with it.
- **Apply an adjustment.** Where the AI is consistently off on a criterion, the page proposes a table from the AI's level to an adjusted level. It's offered only with enough samples (7 for the criterion, 3 at each level changed, and a move of at most one level) and only when it lowers the error on samples left out of the fit. Every offered criterion starts ticked; untick any you don't want and press "Apply". Applying replaces the calibration in use now, and criteria you don't tick aren't adjusted. It moves the AI's future levels on this activity toward the levels your raters gave. "Remove calibration" turns it off. It doesn't make scores accurate or fair, and it corrects a lean, not noise. If the AI gives the same level to speeches you scored differently, no adjustment can tell them apart.
- **Teachers see both levels, learners see one.** A learner sees the adjusted level. The grading screen lists "AI gave 5; adjusted to 4 by the calibration applied on (date)", and the submissions report marks an adjusted AI percentage with "(adjusted)", with a line under the table that explains the mark. Teacher scores, visual criteria, criteria scored in code and criteria the AI marked not assessed are never adjusted, and the AI's written feedback isn't rewritten.
- **It stops when the ground moves.** A calibration is tied to the activity's rubric and scoring settings and to the scoring route and model. The rubric check covers each adjustable criterion's name, maximum, description, level text and "judged from audio" flag, plus the activity's scoring guidance, speaking level, presentation type, time limits and sources. If any of those change it stops applying, and the page says why. Criteria judged from audio are also tied to the audio scoring model; if that changes, only those criteria stop being adjusted, and the page says so. It isn't available while scoring runs on Moodle core AI, which doesn't report which model scored. Samples scored before the rubric, the scoring settings or the model changed are left out of the comparison, and so are real attempts scored from the audio by an audio model that isn't the site's now. "Score the samples again" scores them, and any that failed, again.
- **Who, and what it costs.** The new capability `mod/presenterai:calibrate` is allowed for the editing teacher and manager roles by default. Writing samples and scoring them are AI calls that need `mod/presenterai:useai`, are logged against the instructor who asked for them and are rate limited (2 writing runs of up to 20 samples and 40 scoring calls per instructor per hour). Adding real attempts also needs `mod/presenterai:viewallattempts`.
- **Data.** The tables are `presenterai_calsample`, `presenterai_calmark` and `presenterai_calibration`, covered by the privacy API. A backup without user data carries the written samples and the calibration only, with no user ids. A sample still being written when the backup was made isn't restored, and one still waiting to be scored comes back failed, ready to be scored again. Deleting a recording at a learner's or a teacher's request removes the samples taken from it. DECISIONS.md D42.

## What's new in 0.9.1

Steadier scoring of the sources criterion. No new table, column or setting.

- **The sources criterion is scored in code, not by the model.** When an activity lists sources, a criterion flagged as a sources criterion is scored in code instead of by the AI. The built-in speech rubrics don't carry that flag yet, so their Support and sources criterion is still scored by the AI. The plugin reads the transcript against the activity's source list, checks which sources the speech names (by author or organization, acronym, or web address name) and whether the sentence that names each one also gives a year, and maps the count to the five levels. The same transcript always gets the same mark on this criterion. The other criteria are scored as before, including the steadier temperature 0 scoring from 0.9.0. A criterion that is not marked as a sources criterion, or an activity with no source list, is scored by the model as before. It does not judge whether the sources support every main point, and a source named without its year counts as mentioned, not as cited with a year. DECISIONS.md D41.

## What's new in 0.9.0

From a speaking SME's review of AI scores against her own. One new column (`presenterai.scoringguidance`) and six new site settings. Apart from the scoring temperature on Gemini (below), nothing changes on upgrade until a setting or field is used.

- **Delivery can be scored from the recording's audio.** Turn on "Score audio criteria from the recording" and a Gemini model listens to the audio track and scores the criteria marked "Judged from the audio" (the Delivery criterion of the built-in speech rubrics): pace, pauses, fillers, vocal variety and clarity. An accent is never a fault. If the audio can't be used, the transcript's score stands and the feedback says so. Scores from audio can be shown as provisional. DECISIONS.md D36.
- **Transcription can use Gemini.** A new "Transcription service" setting sends the audio to a Gemini model instead of Whisper, keeping fillers. D37.
- **Scoring guidance for the AI.** An activity can carry short notes and scored speech excerpts from the teacher or an SME, added to every scoring prompt for it. D38.
- **Clearer persuasive rubric levels**: limits for fewer than three sources and missing authors or years, what earns a 1 on the opening, structure and closing, application suggestions for a 5 on organization, and past-tense citations for a 5 on language. Every rubric with levels now gives 5 when every part of the level 5 description is met.
- **Steadier scores on Gemini.** A new "Scoring temperature" setting (default 0) is sent to a Gemini scoring model that accepts it, so scoring the same transcript again gives the same scores. In a test of 20 speeches scored 3 times each on Gemini 3.1 Flash-Lite, every rerun matched on every criterion, at the same cost. If a reply at that temperature is cut off or can't be read, scoring tries once more at the model's default. Leave the setting blank, or enter "default", to use the model's own default. Gemini 3.5 and later ignore temperature, so they never get it, and other AI services never do either. D39.
- **Audio input is priced in the spend log** at Gemini's audio rate, and Gemini 3 Flash Preview now has a price in the spend log.

## What's new in 0.8.3

Security hardening from a red-team review, and corrections to these docs. No new table, column or setting, and nothing a learner or teacher sees changes unless something tries to game the score.

- **Leaving a criterion out of the AI's answer no longer raises the score.** The score counts only the criteria the AI assessed, and an attempt already went to a teacher when the AI marked more than half of the spoken criteria "not assessed". But a criterion missing from the answer altogether wasn't counted at all, so a learner who talked the AI into returning only the criterion they did best on could get 100 percent. Now a spoken criterion the AI leaves out counts as not assessed: it's shown on the score with no mark, and if more than half are missing the attempt goes to a teacher to grade. DECISIONS.md D35.
- **An S3 upload always has a size limit.** The browser always says how large a recording, audio track, frame sheet or deck is, and the presigned upload is signed for that size. A request that gave no size used to get an upload URL with no limit, which could have put an object of up to 5 GB in the bucket until the attempt was cleaned up. It's now refused.
- **The docs say what the plugin does.** This README and the plugins directory listing said every AI call came "with a CSV export and an optional monthly spend cap". Neither exists. The spend per learner is on the Submissions page, and AI calls are limited per learner per hour (scoring 20, transcription 12 per 10 minutes, image analysis 10 per 10 minutes); there's no site-wide cap on spend. The CI line under Contributing now names the Moodle versions CI really runs.

## What's new in 0.8.2

- **Accented English is transcribed as English.** Transcription is now told the language learners speak, from a new setting, Speech language (default en). Before, the service guessed the language, and in a test on our dev site it heard English read with Nigerian, Arabic and Spanish accents as Telugu, Arabic and Spanish, so those learners would have got no score or a much lower one. With the language set, the same speech in six accents (US, Indian, Mandarin, Nigerian, Spanish, Arabic) transcribed correctly and scored 33 or 34 of 35 every time. DECISIONS.md D34.

## What's new in 0.8.1

- **An honest wait.** While an attempt is being scored, the learner page now says "Scoring, usually 2 to 5 minutes. This page updates by itself." It used to promise about 2 minutes. Measured on our dev site: a 3 minute speech is scored in about 1.5 to 4 minutes after it's submitted, made up of the wait for the next cron run, transcription and the AI's scoring. A site whose cron runs less often than every minute or two, or whose transcription is slower, will take longer.

## What's new in 0.8.0

Feedback quality, from a speaking SME's review. No new table, column or setting, and the model's JSON answer is the same shape.

- **Substance, not only delivery.** Every scoring prompt, whatever the rubric, now asks whether the talk has a clear main point or claim, whether it's supported with evidence and reasoning, whether the reasoning holds, and for a persuasive talk how convincing it is. That counts in the rubric's content criterion; no criterion is added. The built-in "Content & Relevance" criterion now reads "A clear main point that stays on topic, supported and developed with evidence and reasoning." Rubrics already saved keep their own wording.
- **Feedback you can act on.** Each criterion's feedback quotes a few of the learner's own words, or names the moment, and ends with one specific next step, in two or three sentences; the overall comment is two to four sentences. The three tips are concrete actions, the one that would raise the score most first.
- **Fair to every speaker.** The rule against marking down an accent used to apply to ESL Beginner only. Every rubric now says: never lower a score for an accent, regional or non-native pronunciation, a dialect or non-native grammar, unless a criterion explicitly assesses language accuracy, and then judge only clarity and errors that block the meaning. An odd word in the transcript is treated as a speech-to-text error, not the speaker's. DECISIONS.md D32.
- **Progress across attempts.** With two or more scored attempts, the learner page shows "Your progress": where the score started and where it is now, and a table of each attempt's score and the change since the one before. A score held for review or hidden in the gradebook isn't shown.
- **Feedback that remembers the last attempt.** When a learner tries again, the scoring prompt includes their own previous released score and its tips, and the overall comment says what improved and what still needs work. It's only ever the same learner's own attempt at the same activity. DECISIONS.md D33, and the privacy metadata lists it.

## What was new in 0.7.0 to 0.7.2

Sources learners must cite. A new Sources section in the activity settings takes a list of sources, one full citation per line (up to 10), and how many of them a learner must cite, for example 3 of 4. Learners see the list as a "Read your sources" step before they record. The AI is told the list and only credits a source from it that the learner cites aloud with its author or organization and its year; a source mentioned without its year, or one that isn't on the list, doesn't count toward the minimum. A fixed list keeps scoring fair for an introductory course: the AI can't check that a source a learner found on their own is real, but it can check a citation against the list. Two new columns (`presenterai.sources`, `presenterai.minsources`); an activity with no sources is scored exactly as before. 0.7.1 makes the sources' web addresses into links itself, so they work on a site with the URL-to-link filter turned off. 0.7.2 keeps the camera box at its full 16:9 size before recording starts; it showed at half height until the camera turned on.

## What was new in 0.6.1

Wording only. The two built-in speech presets are now called "Public speaking: informative" and "Public speaking: persuasive", and the plugin's text, comments and docs no longer name any one institution. Nothing about how the plugin works changes: no code path, no table, no setting. Activities keep their stored preset keys (`informative`, `persuasive`), so existing activities and their rubrics are untouched.

## What was new in 0.6.0

Rubric levels and a simpler page for course designers and learners. One new nullable column (`presenterai.preset`); every activity made before 0.6.0 keeps the rubric it had.

- **Rubric levels.** A criterion can carry five written levels, 5 Excellent, 4 Proficient, 3 Developing, 2 Beginning and 1 Not yet, each with a description, and a rubric can rename the labels. The AI picks the level that best matches the recording, gives its score and says which level the learner reached and what the next level up looks like. Learners see "4 of 5, Proficient". A score of 0 still means not attempted. Criteria without levels work exactly as before, and the model's JSON answer is the same shape.
- **New built-in rubrics.** Informative and persuasive speech rubrics ("Public speaking: informative" and "Public speaking: persuasive"), grouped from standard speech evaluation forms (introduction, organization and transitions, support and sources, language, delivery, conclusion, and persuasive appeals for the persuasive one); a short, encouraging introduction or practice rubric; and a speech to entertain rubric with humor and storytelling. The three ESL rubrics keep their criteria and gain levels written for each proficiency, and so do the two body language criteria, which are still feedback only unless an activity scores them.
- **One "Presentation type" setting,** right after the name: Introduction or practice, Informative, Persuasive, Speech to entertain, ESL Beginner, ESL Intermediate or ESL Advanced. It replaces the presentation type and speaking level selects, chooses the built-in rubric, and fills in a suggested length, slides and two or three starter topics that you can edit or delete. The rubric is shown on the form with its levels, and once the activity exists "Edit rubric" opens the rubric editor and comes back to the form.
- **Ungraded practice by default for a new activity:** no grade (ungraded practice), review before release off, recordings kept 30 days. Attempts, review before release, slide design and body language feedback and retention are under one collapsed "More settings" heading.
- **A simpler learner page.** Three numbered steps: choose a topic (when there are topics), record with one Start and Finish button and a timer that shows the minimum and maximum (Finish waits for the minimum), and read your feedback. One line says who can see the recording and when it's deleted, using the activity's real retention. The latest attempt's feedback is a card at the top, with each criterion's level and the tips as "Try next time", and it refreshes itself every 20 seconds while scoring ("Scoring, usually 2 to 5 minutes. This page updates by itself."). Every attempt is below, collapsed, under "All attempts (n)".

## What was new in 0.5.5

Wording only. The importer's messages, its help text, the privacy descriptions and the docs now call the tool PresenterAI replaced "SOLA's old speech tool". Nothing about how the plugin works changes: no code path, no table, no setting.

## What was new in 0.5.4

Two changes, and neither touches a table or a learner's screen.

- **Moodle 5.3 is supported.** The plugin now declares support for 5.3 and runs in CI on it, next to 4.5, 5.0 and 5.1.
- **New installs default the Gemini route to `gemini-3.1-flash-lite`.** Google redirects `gemini-2.5-flash` to a weaker model on 1 December 2026, and 3.1 Flash-Lite held up better in our tests (jailbreak resistance within two points of 2.5 Flash, about a ninth of the cost). The spend ledger now prices it, so it doesn't count as free. A site that already saved a Gemini model keeps it, and the setting is still free text if you want another model.

## What was new in 0.5.3

The Moodle plugins directory reviewer had two low priority follow-ups. Both are packaging, so nothing the plugin does changes: no code, no table, no setting.

- **The release ZIP leaves out developer-only files.** The CI and Claude workflows (`.github/`) and the importer's planning notes (`docs/superpowers/`) stay in the repository but are no longer in the package. `.gitattributes` marks them `export-ignore`, and a test pins it.
- **The design docs no longer cite a developer's local paths.** Moodle core files are cited relative to the checkout root.

## What was new in 0.5.2

The Moodle plugins directory review found six things ([issues 12 to 17](https://github.com/saylordotorg/moodle-mod_presenterai/issues)). All six are fixed. Nothing a learner or teacher sees changes, and no table does.

- **A `LICENSE` file in the plugin root** (GPL v3), so the package states its terms.
- **Explicit capability checks.** The download page, file serving and the playback web service now ask for `mod/presenterai:view` right after login, before the per recording checks that decide who may watch or take a copy.
- **No unchecked parameter types.** Every `PARAM_RAW` is a specific type now: URLs are `PARAM_URL`, JSON and slide images are plain text types, the topic instructions editor is cleaned HTML, and the rubric page's apply preset button is `PARAM_TEXT`.
- **No `$DB->execute()`.** The five raw `UPDATE`s (spend row anonymising, the grader's identity on erase, and the expiry of raw body language notes) use `set_field_select()`, in batches and transactions.
- **Model prompts, rubric defaults and error text are language strings.** They're read in English whatever the site language, because a prompt or a criterion name copied into a score has to be the same for everyone, and a snapshot test pins every prompt byte for byte.
- **No PHP curl function names anywhere,** so nothing can be mistaken for a call that bypasses Moodle's proxy and SSRF rules. The plugin always used Moodle's `\curl` class; a comment explaining that mentioned the function.

## What was new in 0.5.1

- **The S3 secret access key is stored encrypted.** Until now it was kept as plain text in the Moodle config table (the form and the change log masked it, the database didn't). It's encrypted like every AI key. Upgrading encrypts a value that's already stored, once, and leaves one forced in `config.php` alone.
- **The runbook says what a 403 from the storage check can mean.** A missing object looks the same as a permissions problem when the access key can't list the bucket.

## What was new in 0.5.0

- **An importer for SOLA's old speech tool.** Dry run by default, resumable, reversible, verified, and it never writes to SOLA. See [the runbook](docs/MIGRATION-RUNBOOK.md).
- **A migrated attempt that expired before it was scored reads "Deleted on <date>"** instead of "Not uploaded".

## What was new in 0.4.0

- **Teacher review before release** (new, off by default). An activity can hold the AI's score and feedback until a teacher has checked them. See "Teacher review before release" below. DECISIONS.md D28.
- **Long videos transcribe.** OpenAI's transcription service takes files of up to 25 MB, and a long video used to fail as too large. The browser now records a second, audio only track beside every video recording, at about 32 kbps (roughly 100 minutes fits under 25 MB), and transcription uses that. For older recordings, or a browser that couldn't record both, an optional path to ffmpeg lets the server take the audio out of the video, and cut a very long recording into parts that each fit.
- **Moodle core AI keeps learner content in core** (DECISIONS.md D26). When scoring runs on core AI, slide design feedback, body language feedback and the feedback judge are off, even if the site also holds a vendor key. No still frames are taken from recordings, and learners aren't shown the frames disclosure or the body language opt out. Transcription is the one thing still sent out, because core AI can't take audio.
- **Failed attempts** (DECISIONS.md D27, confirmed rather than changed). When AI scoring fails for good, the attempt doesn't use up one of the learner's attempts, and a teacher can still grade it by hand or rescore it from the grading page.
- **Automated code review.** Pull requests get the same Claude code review SOLA uses, and `@claude` in a comment asks for help.

## Demo video

[![PresenterAI demo video](https://img.youtube.com/vi/LkVn4rngX7I/maxresdefault.jpg)](https://youtu.be/LkVn4rngX7I)

[Watch the two-minute demo on YouTube](https://youtu.be/LkVn4rngX7I). It shows 0.8 on a development site, in a pilot with a public speaking course. An instructor adds the activity, picks a presentation type and a rubric with five written levels per criterion, and lists the sources learners must cite aloud. A learner records a speech, and the AI scores every criterion with feedback that quotes what the learner said and ends with one next step. Your progress shows each attempt, scoring never marks down an accent, and an instructor can open any attempt and change any score. The attempts shown are test attempts, and the narration is AI-generated. Since the video, 0.8.1 reworded the message shown while an attempt is being scored, 0.8.2 tells transcription which language learners speak, and 0.8.3 is security fixes and corrections to these docs; the steps the video walks through work the same way.

## What it does

1. The learner opens the activity and picks a topic, if the teacher offered a choice (step 1 of the page).
2. They optionally upload a PDF slide deck, which is rendered in the page.
3. They record, in the browser, with no plugin or app, using `MediaRecorder` (step 2). One Start button becomes Finish, and a timer shows the minimum and maximum length the teacher set. If slides are in use, each advance is recorded against the elapsed time.
4. On stop, the recording uploads. On video attempts with body language feedback on, the browser also samples a handful of still frames into a single small contact sheet (never on a site that scores with Moodle core AI).
5. In the background the recording is transcribed and scored against a rubric. The learner gets an overall comment, a score and written feedback for each criterion (with the level reached when the rubric has written levels), and a few concrete things to do differently next time, in a card that updates itself (step 3). On video attempts they also get feedback on body language and camera presence, judged from the sampled frames and from nothing else.
6. Playback shows the recording with the slides re-synced beside it, including when seeking.
7. The score reaches the Moodle gradebook, and a teacher can override it per criterion.

## What makes it different from a generic assignment

- **The feedback is the product.** It is written for a learner who may have nobody to ask, so every criterion names something specific that was observed and one concrete action, rather than a grade and an adjective.
- **Slides stay in sync.** The timeline of slide advances is captured while recording, so playback is a real reconstruction of the presentation rather than a video of a face.
- **Nothing is assessed from evidence that does not exist.** If the visual evidence is too weak to judge body language, those criteria are removed from the prompt entirely and from the denominator, and the learner is told why that part of their feedback is missing. A learner is never scored zero for something that was never looked at.

## Requirements

- Moodle 4.5 or later (`$plugin->requires = 2024100700`).
- PHP 8.1, 8.2 or 8.3.
- Ghostscript, for rendering PDF slide decks. This is core's existing `$CFG->pathtogs` setting, which `mod_assign`'s annotate PDF feature already depends on. Without it, slide decks are unavailable and everything else works. Rendered slide images are cached in Moodle's local cache directory for up to 24 hours.
- A modern browser with `MediaRecorder` support, for recording.
- For AI features, at least one of: Moodle's core AI subsystem configured with a provider, or an API key for Claude, OpenAI or Gemini, plus a Whisper compatible speech to text endpoint. See the AI section below, which explains why those are not interchangeable.
- Optional: ffmpeg on the server (the "Path to ffmpeg" setting). Without it everything works; with it, older or unusual video recordings that are over OpenAI's 25 MB transcription limit can still be transcribed, and the server measures each recording's length exactly before any AI call. Without it, the plugin reads the length from the file and checks it against what Gemini reports after the first call. See "Transcribing long recordings" below.

## Storage

Choose per site:

- **Moodle file storage (the default).** Works with no configuration. Files live in your moodledata, are carried by course backup, are removed when the course or the activity is deleted, and are exported and deleted by the standard privacy tooling. Recordings are uploaded in chunks, because a single POST of a seven minute video exceeds `post_max_size` and the default request body limit of most reverse proxies. The plugin measures the largest chunk your site actually accepts and uses that. If you want object storage economics without changing this setting, `tool_objectfs` works underneath the file API and the plugin neither knows nor cares.
- **An S3 compatible bucket.** Uploads go from the browser straight to the bucket with a presigned URL, so the media never passes through your web servers. You provide bucket, region, key, secret (stored encrypted) and prefix, plus an endpoint and path style setting for non AWS targets. The bucket must block public access and needs a CORS rule allowing PUT from your Moodle origin. There is a built in self test that checks all of this and reports what it could not check.

One honest difference between the two: a presigned URL is a bearer token, so for its lifetime it works for anyone holding it, whatever happens to the learner's enrolment in the meantime. The plugin keeps playback URLs short lived (300 seconds) to bound that. A Moodle file URL is checked on every request, so access ends immediately.

## Retention

Automatic deletion is an option, not a requirement.

- Set a retention period in days, per site and per activity, and media is deleted after it while the transcript, score and feedback are kept. The learner sees the deletion date on their attempt.
- Or set it to zero and nothing is deleted automatically. The learner is told the recording is kept until removed.

Two things an administrator should know before choosing zero. On Moodle file storage the bytes are real disk in your moodledata, and every course backup that includes user data carries another copy. On an S3 bucket, any lifecycle rule you have on the prefix keeps deleting whatever this plugin's setting says, and the plugin cannot read your lifecycle configuration to warn you accurately, so it warns you generically.

Model written observations about a learner's body language expire on their own clock, which defaults to 30 days and applies even when media retention is off.

## Grading, completion and privacy

A teacher can score any attempt by hand, and can override the AI's score on any criterion.

- **Manual teacher scoring.** The Submissions page (`report.php`, reached from the activity's settings menu) lists every learner with the status, length and scores of their latest attempt, filtered by group in separate groups mode. From it a teacher opens one attempt on the grading page (`grade.php`), watches it with the slides synced, reads the transcript, and scores each criterion of the rubric, with a live total. A criterion can be left unassessed, and it then drops out of the denominator. The rubric is the activity's own, then the nearest one up the context tree, then the built-in rubric for the activity's presentation type (for an activity made before 0.6.0, the built-in five criterion speaking rubric it always had). The visual evidence note is shown only to roles with `mod/presenterai:viewvisualevidence`.
- **Grading method.** When a learner has several scored attempts, the activity's grading method decides what reaches the gradebook: highest, average, first or latest. An attempt still counts after its recording is deleted, because the score is kept. Points and scales both work, a grade of None creates no grade item, and a gradebook override is never overwritten.
- **Outcomes.** If outcomes are enabled on the site, the teacher sets each one by hand on the grading page. Nothing is derived automatically.
- **Completion.** Besides viewing, an activity can require a number of submitted recordings, or an overall score of at least a percentage. The score rule reads the activity's own aggregate, so it works with no grade item, and a gradebook override doesn't change it.
- **Messages.** A learner is told when an attempt has a score, and is warned a set number of days (the `deletewarndays` setting) before a recording reaches its deletion date, with a note on whether they can download a copy first. Both are ordinary message providers, so learners can change how they receive them.
- **Privacy.** The privacy provider exports each attempt's details, transcript, visual evidence note and every score, plus the media itself on Moodle file storage. For media in an S3 bucket the export carries a note rather than the bytes. Deleting a learner's data deletes the storage objects before the rows. A grader's identity is removed from the scores they gave, which belong to the learner. The calibration tables (`presenterai_calsample`, `presenterai_calmark`, `presenterai_calibration`) are covered too: an instructor's marks are exported and deleted with their data, a sample taken from an attempt is deleted with that attempt, and an applied calibration is kept with its user id set to 0. A rater's comment on a sample is exported with their marks.
- **Course reset.** An option on the reset form deletes every recording, its media and its scores in the course, and resets grades. Topics, rubrics and settings stay. AI spend rows are kept without the learner's name so totals still add up.
- **Backup of learner work.** A backup with user data carries attempts, scores and the activity's rubrics. On Moodle file storage the media bytes travel with it. On S3 only the object keys travel, and only a restore on the same site keeps them; elsewhere the attempts arrive without media. When two attempts name the same S3 object after a same-site restore, the object is deleted only when the last attempt naming it goes.

## Calibrate scoring

For an instructor or SME who wants the AI's levels to sit closer to their own on one activity. For planning a calibration with an SME who scores outside Moodle, and for moving a calibration to another site, see [docs/CALIBRATION-GUIDE.md](docs/CALIBRATION-GUIDE.md). A [three-minute video](https://youtu.be/toDYI4E9MM8) shows the steps below on a test site. You need the `mod/presenterai:calibrate` capability (editing teachers and managers have it by default) and, to write samples or add attempts, `mod/presenterai:useai`.

1. Open the activity, then "Calibrate scoring" in the settings menu next to Submissions.
2. Under "Generate sample speeches", enter how many (1 to 20) and press "Generate sample speeches". The AI writes speeches on the activity's topic, some weak, some middling and some strong, and doesn't say which. Reload the page in a minute or two. Under "Add real attempts", tick scored attempts and press "Add real attempts" (this also needs the right to view all attempts). The list shows the 100 most recent. Use a mix of weak, middling and strong samples; at least 7 for each criterion are needed before an adjustment is offered, and more samples give a steadier adjustment.
3. Press "Score" on a sample, read the transcript (or play a real attempt), choose a level for each criterion and press "Save my scores". Score a real attempt before you look it up anywhere else. Written samples are scored on the spoken criteria only. A criterion judged from video, on an activity that counts it and takes still frames, is scored only on real attempts recorded with video; it shows as "from video" on the mark screen, and you judge it by watching the recording. The AI's level for each criterion appears once you've saved a level for it. A sample that couldn't be scored can still be scored by you if it has a transcript.
4. Read the "Comparison": per criterion, the number of samples, the average gap (the AI's level minus the raters', so above 0 means the AI scores higher), exact matches, the error before and after, and the "Proposed adjustment". "No reliable adjustment yet" means the criterion didn't meet the rules above. While you have samples left to score the comparison is hidden; "Show it anyway" opens it.
5. Every offered criterion starts ticked. Untick any you don't want and press "Apply". Applying replaces the calibration in use now; criteria you don't tick won't be adjusted. Future AI scores on the activity use the adjusted levels. Scores already given don't change; to get the adjusted score on an existing attempt, open its grading page and press "Rescore with AI". That button is only offered while no teacher has scored the attempt. If the tables changed since the page loaded, Apply is refused and you check the comparison again.
6. "Remove calibration" turns it off. If the rubric, the scoring settings or the scoring model changes, the calibration stops applying by itself and the "Current calibration" box says why. "Score the samples again" scores the samples that were scored before the change, real attempts the audio scored with a different audio model, and any that failed, so you can apply a new one. If only the audio scoring model changed, criteria judged from audio stop being adjusted and the others carry on. In the same way, if the site's vision model or a criterion judged from video changed, those criteria stop being adjusted, the others carry on, and "Score the samples again" scores the real attempts recorded with video. Samples are scored from the transcript (and the audio, for criteria judged from audio, and the six still frames, for criteria judged from video) without slide text or the learner's previous score, which real attempts can have. A change to the site's scoring temperature doesn't stop a calibration; this is a known limit.
7. To delete a sample, press "Delete". If raters have scored it, a confirmation page asks first, because their scores are deleted with it.

## Teacher review before release

Off by default, and switched on per activity with "Review AI feedback before learners see it" under the AI feedback heading. Sites with no teacher in the loop leave it off.

When it's on, the AI still scores each recording, but the score and all of its feedback, including the body language summary and the tips, are held. Until a teacher releases the attempt:

- the learner sees "Awaiting review" and the sentence "Your feedback is being reviewed by your teacher." in place of their score and feedback;
- nothing goes to the gradebook, completion that needs a grade, a passing grade or a minimum score waits, and the learner isn't sent a message.

On the Submissions page each held attempt is marked "awaiting review", with a count above the table and a "Release all awaiting review" button that asks for confirmation and releases every held attempt of the learners you can see in the current group. On an attempt's grading page you can release the AI's score and feedback as they are with "Release to learner", or change them in the usual form, whose button reads "Save and release": a teacher's own grade is always released when it's saved. Releasing pushes the grade, updates completion, sends the learner their message and logs a "Feedback released" event.

Rescoring an attempt puts it back in review, and takes its grade out of the gradebook until it's released again, as `mod_assign` does with marking workflow. Turning the setting off releases everything that's held straight away. Releasing needs the existing `mod/presenterai:grade` capability; there's no separate one, because a grader can already release by saving their own grade. A held score is included in a privacy export, marked as not yet released.

## Transcribing long recordings

OpenAI's transcription endpoint accepts files of up to 25 MB. To stay under it, the recorder runs a second, audio only recorder on the same microphone during every video recording, at about 32 kbps (Opus where the browser supports it), and uploads it beside the video. Transcription then uses, in order:

1. the separate audio track, when the attempt has one;
2. the recording itself, for an audio only activity, which is small already and isn't recorded twice;
3. for a video with no audio track (recorded before 0.4.0, or by a browser that couldn't run two recorders): the audio taken out of the video by ffmpeg, when an administrator has set "Path to ffmpeg";
4. the video itself, when it's under 25 MB;
5. otherwise the attempt fails as too large, which the settings page warns about in advance.

When the file chosen is still over 25 MB (a very long recording) and ffmpeg is available, it's cut into parts that each fit, transcribed in order and joined. Without ffmpeg the attempt fails as too large rather than being sent. A self hosted transcription endpoint has no such limit, so files go to it whole.

Before any of that is sent, the file chosen is measured. With ffmpeg the server measures the length exactly; without it the plugin reads the length from the file, and on Gemini transcription it also checks the length Gemini reports after the first call. A recording longer than the activity's time limit plus a minute fails as too long and isn't scored; a teacher can still grade it by hand. A file whose length can't be read is sent as before.

The audio track is stored, deleted, pruned, exported, backed up and restored with the video, on both storage backends. It's never offered for playback or download.

## AI back ends

You can point the scoring step at Moodle core's AI subsystem, or at Claude, OpenAI or Gemini configured directly in the plugin.

**Read this part before choosing core AI.** Moodle core's AI subsystem, on every version from 4.5 through the current development branch, provides text actions only. It cannot transcribe audio and it cannot accept an image. That is not a configuration gap, there is no action class that takes a file or an image, and a plugin cannot add one without patching core.

So: choosing Moodle core AI chooses the back end for **rubric scoring and written feedback**, and it also keeps everything else inside core. On the core route there's no body language feedback, no slide design feedback and no second model checking the feedback, even when a Claude, OpenAI or Gemini key is also set: learners are scored on what they said and on the text of their slides (DECISIONS.md D26). The browser takes no still frames there, and nothing on the learner's page mentions frames or body language analysis. This applies whenever scoring ends up on core AI, including "Automatic" on a site with no vendor key for scoring. The settings page lists what's off. Transcription is the one exception: it always goes to a Whisper compatible speech to text endpoint you configure in this plugin, because core can't take audio. If you configure core AI and nothing else, the activity has no way to produce a transcript, so it has no way to produce a score, and it will tell you that on the settings page rather than failing when a learner submits.

On the other routes, body language and slide design feedback use a vision capable model you configure in this plugin.

Other things worth knowing:

- Core AI's rate limits are set per provider and shared with every other AI consumer on your site. This plugin cannot raise or bypass them, and it reports a rate limit as a retryable condition rather than a failed attempt.
- Core AI's per user policy acceptance is not enforced by core on the plugin's behalf. If you want that consent step, enable it in this plugin's settings.
- All AI work runs in a scheduled or adhoc task, never in the learner's web request.

Every AI call is logged with the route, provider, model, token counts, image count, audio seconds and an estimated cost, and the Submissions page shows each learner's estimated AI spend in the activity. There's no CSV export of the log and no site-wide spend cap. What bounds spend is per learner: each learner's AI calls are rate limited (scoring 20 an hour, transcription 12 and image analysis 10 per 10 minutes), the activity's attempt limit, at most 10 unfinished attempts open at once, and the length check: a recording longer than the activity allows is measured and refused before it's sent (see "Transcribing long recordings"). A site that needs a hard monthly ceiling should set one with its AI provider.

## Privacy

The plugin stores, per attempt: the media (until deleted), the separate audio track on video attempts, the slide deck, the still frame sheet on video attempts, the transcript, the per criterion scores and feedback, and the model's observation about body language. All of it is covered by the privacy API: exported on a subject access request, deleted on an erasure request, and removed with the course or the activity. Deleting a learner's data purges the storage objects before the database rows, in that order, so a deleted row never leaves an orphaned object.

Where the media leaves your site: to your chosen storage backend, to your chosen speech to text endpoint, and to your chosen AI provider. Nothing is sent to the plugin's authors.

Rendered slide images are cached on the server, in Moodle's local cache directory, for up to 24 hours after a deck is first shown, so the recorder and the playback page don't render it again on every request. They're keyed by the PDF's content, not by learner, and removed by the hourly cleanup task or by purging all caches.

## Relationship to the SOLA plugin

PresenterAI replaces SOLA's old speech tool, a feature inside `local_ai_course_assistant` (the SOLA course assistant plugin). SOLA's old speech tool is deprecated as of SOLA v7.5.2, its code is removed in v8.0, and its database tables are dropped later, per course, only once a migration has been verified for that course.

Since 0.5.0 the importer is built: `php mod/presenterai/cli/migrate_from_local.php`. It imports existing old SOLA speech tool assignments, topics, recordings, transcripts, scores and feedback into PresenterAI activities in the same courses, including attempts whose video has already been deleted. It's a dry run unless you pass `--apply`, it's safe to run again and resumes after an interruption, it can be rolled back, and it verifies its own work (`--verify`). It writes nothing to SOLA's tables, and it moves no recording: a site that keeps its recordings in S3 points the new activities at the same objects, so it needs PresenterAI's S3 bucket, region and prefix to match SOLA's. It needs SOLA 7.12.1 or later, whose nightly cleanup then leaves the recordings PresenterAI holds alone. Read [the runbook](docs/MIGRATION-RUNBOOK.md) before you run it on a real site.

PresenterAI works without SOLA installed. Only the importer looks at SOLA, and only through one reader class. It reads SOLA's old speech tool tables and settings. It checks for SOLA's cleanup interlock and asks SOLA's interlock helper for the shared site id. And it asks SOLA's rubric manager (`rubric_manager::speech_preset()` and its visual criteria) for the speaking-level presets it uses to rebuild old scores. Each SOLA class is called only when `class_exists()` or `defined()` says it's there. Nothing else in the plugin calls SOLA's code.

## Installation

Download `mod_presenterai.zip` from the [latest release](https://github.com/saylordotorg/moodle-mod_presenterai/releases/latest), then either unzip it into `mod/presenterai` and visit Site administration > Notifications, or install the ZIP through Site administration > Plugins > Install plugins. Then set up transcription and an AI back end under Site administration > Plugins > Activity modules > PresenterAI; the settings page lists anything still missing.

## Contributing

Issues and pull requests are welcome. CI runs `moodle-plugin-ci` (PHPUnit, phpcs, phpdoc, mustache lint, grunt, and its Behat step, though the plugin has no Behat features yet) on PostgreSQL against Moodle 4.5 (PHP 8.1 and 8.3), 5.0, 5.1 and 5.3 (PHP 8.3), and a pull request that does not pass it will not be merged. Every pull request that changes code also gets an automated Claude code review, and mentioning `@claude` in a comment asks Claude about the change; both need the repository's `ANTHROPIC_API_KEY` secret. New behavior needs a test; the test suite is the acceptance gate for every phase in the implementation plan, not a formality after it.

## Licence

GNU GPL v3 or later, the same as Moodle.
