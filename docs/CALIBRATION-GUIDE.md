# Calibrating PresenterAI's scoring with a subject expert

This guide is for a course lead or administrator who wants PresenterAI's AI scores on one activity to sit closer to a subject expert's (SME's) scores. The page-by-page reference is the "Calibrate scoring" section of the README. This guide covers how to plan the work, how to run it with an SME who scores outside Moodle, and how to move a calibration from a test site to a production site.

[Watch the three-minute video of the steps on YouTube](https://youtu.be/toDYI4E9MM8). It shows the Calibrate scoring page on a test site running 0.11.0: adding eight practice recordings as samples, entering an SME's levels for one of them, reading the comparison and applying the two adjustments it offers. The speeches and the scores in it are test data.

## What calibration does and doesn't do

- It compares the AI's level on each rubric criterion with the levels your SME gave the same speeches, and where the AI leans one way it proposes a table that moves the AI's future levels on that criterion by at most one level.
- It belongs to one activity. Another activity, even one with the same rubric, needs its own calibration or a copy of this one (see "Moving a calibration to another site").
- It corrects a lean, not noise. If the AI gives the same level to speeches your SME scored differently, no adjustment can tell them apart.
- It doesn't change scores already given, and it doesn't rewrite the AI's written feedback.

## Before you start

- **Roles.** You need `mod/presenterai:calibrate` (editing teachers and managers have it by default), `mod/presenterai:useai` to score samples, and `mod/presenterai:viewallattempts` to add real attempts.
- **Scoring route.** Calibration needs scoring on Claude, OpenAI or Gemini. It isn't available while scoring runs on Moodle core AI, which doesn't report which model scored.
- **Settle the rubric first.** A calibration is tied to the rubric (each criterion's name, maximum, description and level text), the activity's scoring settings (scoring guidance, speaking level, presentation type, time limits and sources) and the AI models. Changing any of them later stops the calibration for the criteria affected.

## 1. Choose the samples

- **How many:** 8 to 10 speeches. An adjustment is offered for a criterion only once it has at least 7 scored samples, with at least 3 at each level the adjustment changes.
- **Spread:** from weak to strong, and weak or strong in different ways (for example, strong content read from notes, or good delivery with too few sources), so every criterion sees a range of levels.
- **Real attempts are best.** Recordings from a pilot behave like the speeches the activity will score. Add them under "Add real attempts".
- **Practice recordings work on a test site.** If you have no learner attempts yet, record practice speeches as a test learner and add those. Criteria judged from audio (Delivery) and from video (Gesture and Eye Contact) can only be calibrated on recordings with audio and video.
- **Written samples** from "Generate sample speeches" are text only. They help with the spoken criteria but not with Delivery or criteria judged from video.

## 2. Have the SME score blind

- Give the SME the recordings (on the activity, or as video files in a shared folder) and the rubric with its level descriptions.
- Ask them to score every criterion from 1 to 5 for each speech, before seeing the AI's scores. A spreadsheet with one row per speech and one column per criterion works well, plus a comments column.
- Keep a clear key between the speech numbers the SME sees and the samples on the Calibrate scoring page, because the page lists samples in the order they were added.

## 3. Enter the SME's scores

1. Open the activity and choose "Calibrate scoring" in its settings menu.
2. Press "Score" on a sample, choose the SME's level for each criterion and press "Save my scores". Leave any criterion they didn't score on "Not scored".
3. Repeat for each sample. Scores are saved under the account that enters them, so note in the comment box whose scores they are when you enter them for someone else.

The AI's level for a criterion appears once you've saved a level for it.

## 4. Read the comparison and apply

- The Comparison table shows, per criterion, the number of samples, the average gap (above 0 means the AI scores higher), exact matches, the error before and after, and the proposed adjustment. "No reliable adjustment yet" means the criterion didn't meet the rules above.
- An adjustment is offered only when it lowers the error on samples left out of the fit.
- Untick any criterion you don't want adjusted and press "Apply". New AI scores on the activity use the adjusted levels. To update an existing attempt, open its grading page and press "Rescore with AI" (offered only while no teacher has scored it).
- "Remove calibration" turns it off.

## 5. Keep it current

- If the rubric, the activity's scoring settings or a model changes, the "Current calibration" box says which criteria stopped and why. Press "Score the samples again", check the comparison and apply again.
- A change to the site's scoring temperature doesn't stop a calibration. That's a known limit, so recalibrate by hand if you change it.
- Recalibrate when you have a new batch of real attempts that the SME has scored. More samples give a steadier adjustment.

## Moving a calibration to another site

A calibration doesn't copy itself to another activity or site. There are two ways to set it up on a production site:

- **Copy it.** Back up the calibrated activity on the test site and restore it on the production site. The applied calibration travels with the backup even without user data, and so do rubrics defined in the activity itself (a rubric kept at course or category level travels with that course's or category's backup instead). On the new site it applies only while the rubric, the activity settings and the site's scoring, audio and vision models match the ones it was measured with. Samples taken from attempts, and the SME's scores, travel only in a backup with user data.
- **Redo it.** Run the steps above on the production activity once there are enough real attempts, with the SME scoring them.

Copying gives the production activity the same adjustment from the start. Redoing it with real attempts checks that the adjustment still fits real learners.

## Cost and limits

Scoring a sample is an AI call, logged against the instructor who asks for it and rate limited at 40 scoring calls and 2 writing runs (of up to 20 samples) per instructor per hour. For a criterion judged from video, each sample also uses the still frames pass. On real attempts the learner's recording is only read; nothing is stored on it.
