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

use backup;
use backup_controller;
use mod_presenterai\local\ai\route_resolver;
use mod_presenterai\local\calibration;
use mod_presenterai\local\topic_manager;
use restore_controller;
use restore_dbops;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/scorer_test.php');

/**
 * Course backup and restore of an activity, its topics, rubrics and, with user data, its attempts.
 *
 * Until phase 1 the module declared FEATURE_BACKUP_MOODLE2 with no backup
 * classes behind it, so any course backup containing the activity failed. This
 * is the test that says it no longer does, and that what comes back is the
 * same activity: settings, topics in order, each topic's file under that
 * topic's new id, and links in the intro pointing at the new course module.
 *
 * From phase 2 a backup with user data also carries attempts and scores, and
 * every restored attempt either has media this site can reach or says
 * honestly that it does not ('notbackedup', plan 4.7).
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_presenterai_activity_task
 * @covers     \backup_presenterai_activity_structure_step
 * @covers     \restore_presenterai_activity_task
 * @covers     \restore_presenterai_activity_structure_step
 */
final class backup_restore_test extends \advanced_testcase {
    /**
     * Load the backup and restore libraries.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        parent::setUpBeforeClass();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
    }

    /**
     * Back a course up and restore it as a new course, without user data.
     *
     * @param \stdClass $course The course to back up.
     * @return int The new course id.
     */
    private function backup_and_restore(\stdClass $course): int {
        global $CFG, $USER;

        // File logging off, or the log file cannot be removed on some platforms.
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        // MODE_IMPORT leaves the backup unzipped in the temp directory, which is
        // all a same site restore needs.
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = restore_dbops::create_new_course($course->fullname, $course->shortname . '_2', $course->category);
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return (int) $newcourseid;
    }

    /**
     * A draft area for the current user holding one PDF.
     *
     * @param string $filename The file's name.
     * @param string $content The file's content.
     * @return int The draft item id.
     */
    private function draft_with_pdf(string $filename, string $content): int {
        global $USER;
        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
        return $draftitemid;
    }

    /**
     * The activity, its settings, its topics and the topic file all arrive in the new course.
     *
     * @return void
     */
    public function test_backup_and_restore_carries_instance_topics_and_file(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);

        $DB->update_record('presenterai', (object) [
            'id' => $instance->id,
            'intro' => '<p>See <a href="' . $CFG->wwwroot . '/mod/presenterai/view.php?id=' . $instance->cmid .
                '">this activity</a>.</p>',
            'mode' => 'audio',
            'minseconds' => 120,
            'maxseconds' => 240,
            'maxattempts' => 4,
            'storedattempts' => 3,
            'slidesenabled' => 1,
            'retentiondays' => 14,
            'legacyassignid' => 77,
            'rubricid' => 5,
        ]);

        $data = (object) [
            'topicid' => [0, 0],
            'topictitle' => ['Opening topic', 'Case study'],
            'topicinstructions' => [
                ['text' => '<p>Introduce yourself.</p>', 'format' => FORMAT_HTML],
                ['text' => '<p>Read the case.</p>', 'format' => FORMAT_HTML],
            ],
            'topicfile' => [0, $this->draft_with_pdf('case.pdf', "%PDF-1.4\n% case study\n")],
        ];
        topic_manager::save_from_form($data, (int) $instance->id, $context);
        $oldtopics = array_values(topic_manager::get_topics((int) $instance->id));

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertNotEquals((int) $instance->id, (int) $restored->id);
        $this->assertSame('audio', $restored->mode);
        $this->assertSame(120, (int) $restored->minseconds);
        $this->assertSame(240, (int) $restored->maxseconds);
        $this->assertSame(4, (int) $restored->maxattempts);
        $this->assertSame(3, (int) $restored->storedattempts);
        $this->assertSame(1, (int) $restored->slidesenabled);
        $this->assertSame(14, (int) $restored->retentiondays);
        $this->assertSame(77, (int) $restored->legacyassignid);
        // Rubric 5 is not a rubric of this activity's context, so it is not in
        // the backup, and the restored activity must not point at it.
        $this->assertNull($restored->rubricid);

        $newcm = get_coursemodule_from_instance('presenterai', $restored->id, $newcourseid, false, MUST_EXIST);
        $newcontext = \context_module::instance($newcm->id);
        $this->assertStringContainsString('/mod/presenterai/view.php?id=' . $newcm->id . '"', $restored->intro);

        $newtopics = array_values(topic_manager::get_topics((int) $restored->id));
        $this->assertCount(2, $newtopics);
        $this->assertSame('Opening topic', $newtopics[0]->title);
        $this->assertSame('Case study', $newtopics[1]->title);
        $this->assertSame((int) $oldtopics[0]->sortorder, (int) $newtopics[0]->sortorder);
        $this->assertSame((int) $oldtopics[1]->sortorder, (int) $newtopics[1]->sortorder);
        $this->assertSame('<p>Read the case.</p>', $newtopics[1]->instructions);
        $this->assertNotEquals((int) $oldtopics[1]->id, (int) $newtopics[1]->id);

        // The file sits under the new topic id in the new context, with its content.
        $fs = get_file_storage();
        $file = $fs->get_file($newcontext->id, 'mod_presenterai', topic_manager::FILEAREA, $newtopics[1]->id, '/', 'case.pdf');
        $this->assertNotFalse($file);
        $this->assertSame("%PDF-1.4\n% case study\n", $file->get_content());
        $this->assertTrue($fs->is_area_empty($newcontext->id, 'mod_presenterai', topic_manager::FILEAREA, $newtopics[0]->id));

        // And the original is untouched.
        $this->assertNotFalse(
            $fs->get_file($context->id, 'mod_presenterai', topic_manager::FILEAREA, $oldtopics[1]->id, '/', 'case.pdf')
        );
        $this->assertTrue(topic_manager::topic_belongs_to_context((int) $newtopics[1]->id, $newcontext));
    }

    /**
     * An activity with no topics backs up and restores too, which is the case that failed outright before phase 1.
     *
     * @return void
     */
    public function test_backup_and_restore_without_topics(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id, 'name' => 'Lonely']);

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame('Lonely', $restored->name);
        $this->assertSame([], topic_manager::get_topics((int) $restored->id));
    }

    /**
     * Back a course up with user data, then restore it as a new course on this site.
     *
     * @param \stdClass $course The course to back up.
     * @param bool $othersite Pretend the backup came from another site, by changing its site hash.
     * @param bool $activityuserinfo False to restore the users but not this activity's user data.
     * @param callable|null $edit Given the extracted backup's directory, to change it before the restore.
     * @return int The new course id.
     */
    private function backup_and_restore_with_users(
        \stdClass $course,
        bool $othersite = false,
        bool $activityuserinfo = true,
        ?callable $edit = null
    ): int {
        global $CFG, $USER;

        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $backupid = 'presenterai_' . random_string(10);
        $path = make_backup_temp_directory($backupid);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);
        if ($othersite) {
            $xml = file_get_contents($path . '/moodle_backup.xml');
            $xml = preg_replace(
                '~<original_site_identifier_hash>[^<]*</original_site_identifier_hash>~',
                '<original_site_identifier_hash>' . md5('another site') . '</original_site_identifier_hash>',
                $xml
            );
            file_put_contents($path . '/moodle_backup.xml', $xml);
        }
        if ($edit !== null) {
            $edit($path);
        }

        $newcourseid = restore_dbops::create_new_course($course->fullname, $course->shortname . '_u', $course->category);
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value(true);
        if (!$activityuserinfo) {
            // Users come back with the course, but this activity's user data doesn't.
            foreach ($rc->get_plan()->get_settings() as $name => $setting) {
                if (str_starts_with($name, 'presenterai_') && str_ends_with($name, '_userinfo')) {
                    $setting->set_value(false);
                }
            }
        }
        $rc->execute_precheck();
        $this->assertArrayNotHasKey('errors', $rc->get_precheck_results());
        $rc->execute_plan();
        $rc->destroy();

        return (int) $newcourseid;
    }

    /**
     * A file in one of a recording's media areas.
     *
     * @param \context_module $context The module context.
     * @param string $area recording, deck or frames.
     * @param int $itemid The recording id.
     * @param string $filename The key.
     * @param string $content The bytes.
     * @return void
     */
    private function media_file(\context_module $context, string $area, int $itemid, string $filename, string $content): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_presenterai',
            'filearea' => $area,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }

    /**
     * A score row, straight to the table.
     *
     * @param int $recordingid The recording.
     * @param int $userid The learner.
     * @param string $origin 'ai' or 'teacher'.
     * @param int $graderid The grader, or 0.
     * @param int $rubricid The rubric, or 0 for the in-code default.
     * @return int The score id.
     */
    private function score_row(int $recordingid, int $userid, string $origin, int $graderid, int $rubricid): int {
        global $DB;

        return (int) $DB->insert_record('presenterai_score', (object) [
            'recordingid' => $recordingid,
            'userid' => $userid,
            'rubricid' => $rubricid,
            'origin' => $origin,
            'scores' => json_encode([['name' => 'Clarity', 'score' => 4, 'max_score' => 5]]),
            'rawsum' => 4,
            'rawmax' => 5,
            'overallpct' => 80,
            'feedback' => 'From ' . $origin,
            'graderid' => $graderid,
            'timecreated' => time(),
        ]);
    }

    /**
     * An activity with learner work in every media state, for the user data tests.
     *
     * @return array [course, instance, context, alice, bob, teacher, rubricid, topic, fsrec, s3rec, missingrec, teacherscoreid]
     */
    private function course_with_learner_work(): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $plugin = $generator->get_plugin_generator('mod_presenterai');
        $course = $generator->create_course();
        $instance = $generator->create_module('presenterai', ['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);
        $alice = $generator->create_and_enrol($course, 'student');
        $bob = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');

        $rubricid = (int) $DB->insert_record('presenterai_rubric', (object) [
            'contextid' => $context->id,
            'type' => 'speech',
            'title' => 'Our rubric',
            'criteria' => json_encode([['name' => 'Clarity', 'max_score' => 5]]),
            'active' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $DB->set_field('presenterai', 'rubricid', $rubricid, ['id' => $instance->id]);
        $topic = $plugin->create_topic(['presenteraiid' => $instance->id, 'title' => 'Pitch']);

        $fsrec = $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $alice->id,
            'topicid' => $topic->id,
            'storagekey' => 'original-recording-key.webm',
            'deckkey' => 'original-deck-key.pdf',
            'transcript' => 'Hello there.',
            'expiresat' => time() + 30 * DAYSECS,
        ]);
        $this->media_file($context, 'recording', (int) $fsrec->id, $fsrec->storagekey, 'the video bytes');
        $this->media_file($context, 'deck', (int) $fsrec->id, $fsrec->deckkey, '%PDF-1.4 the deck');
        $this->score_row((int) $fsrec->id, (int) $alice->id, 'ai', 0, 0);
        $teacherscoreid = $this->score_row((int) $fsrec->id, (int) $alice->id, 'teacher', (int) $teacher->id, $rubricid);
        $DB->set_field('presenterai_recording', 'scoreid', $teacherscoreid, ['id' => $fsrec->id]);

        $s3rec = $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $alice->id,
            'attemptnumber' => 2,
            'backend' => 's3',
            'storagekey' => 'presenterai/' . $course->id . '/' . $alice->id . '/s3-object.webm',
        ]);

        // A row whose file is not there to be backed up.
        $missingrec = $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $bob->id,
            'storagekey' => 'no-file-for-this-key.webm',
            'visualevidence' => 'A note about a video this course will not have.',
        ]);

        // An unfinished attempt is never backed up.
        $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $alice->id,
            'status' => 'uploading',
            'attemptnumber' => 0,
            'clienttoken' => random_string(32),
        ]);

        return [$course, $instance, $context, $alice, $bob, $teacher, $rubricid, $topic, $fsrec, $s3rec, $missingrec,
            $teacherscoreid];
    }

    /**
     * Without user data: rubrics come back and the activity points at its own copy, but no attempts do.
     *
     * @return void
     */
    public function test_without_userinfo_rubrics_come_back_and_attempts_do_not(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course] = $this->course_with_learner_work();

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $newcm = get_coursemodule_from_instance('presenterai', $restored->id, $newcourseid, false, MUST_EXIST);
        $newcontext = \context_module::instance($newcm->id);
        $rubric = $DB->get_record('presenterai_rubric', ['contextid' => $newcontext->id], '*', MUST_EXIST);
        $this->assertSame('Our rubric', $rubric->title);
        $this->assertSame((int) $rubric->id, (int) $restored->rubricid);

        $this->assertSame(0, $DB->count_records('presenterai_recording', ['presenteraiid' => $restored->id]));
    }

    /**
     * With user data: attempts and scores come back mapped, fs bytes arrive under new keys, and the gaps are honest.
     *
     * @return void
     */
    public function test_with_userinfo_attempts_scores_and_fs_media_are_restored(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, , $alice, $bob, $teacher, , , $fsrec, $s3rec] = $this->course_with_learner_work();

        $newcourseid = $this->backup_and_restore_with_users($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $newcm = get_coursemodule_from_instance('presenterai', $restored->id, $newcourseid, false, MUST_EXIST);
        $newcontext = \context_module::instance($newcm->id);
        $newrubric = $DB->get_record('presenterai_rubric', ['contextid' => $newcontext->id], '*', MUST_EXIST);
        $this->assertSame((int) $newrubric->id, (int) $restored->rubricid);
        $newtopic = $DB->get_record('presenterai_topic', ['presenteraiid' => $restored->id], '*', MUST_EXIST);

        $rows = $DB->get_records('presenterai_recording', ['presenteraiid' => $restored->id], 'id');
        $this->assertCount(3, $rows, 'The uploading attempt was restored, or a finished one was not.');
        foreach ($rows as $row) {
            $this->assertNotSame('uploading', $row->status);
            $this->assertNull($row->clienttoken);
            $this->assertNull($row->uploadid);
        }

        // The fs attempt: mapped ids, both scores, and its bytes under a fresh key.
        $fsrows = array_filter($rows, fn($r) => $r->backend === 'fs' && (int) $r->userid === (int) $alice->id);
        $this->assertCount(1, $fsrows);
        $newfs = reset($fsrows);
        $this->assertSame((int) $newtopic->id, (int) $newfs->topicid);
        $this->assertSame('Hello there.', $newfs->transcript);
        $this->assertSame((int) $fsrec->expiresat, (int) $newfs->expiresat);
        $scores = $DB->get_records('presenterai_score', ['recordingid' => $newfs->id], 'id');
        $this->assertCount(2, $scores);
        $teacherscore = null;
        foreach ($scores as $score) {
            $this->assertSame((int) $alice->id, (int) $score->userid);
            if ($score->origin === 'teacher') {
                $teacherscore = $score;
            }
        }
        $this->assertNotNull($teacherscore);
        $this->assertSame((int) $teacher->id, (int) $teacherscore->graderid);
        $this->assertSame((int) $newrubric->id, (int) $teacherscore->rubricid);
        $this->assertSame((int) $teacherscore->id, (int) $newfs->scoreid);

        $this->assertNotSame($fsrec->storagekey, $newfs->storagekey, 'Two rows now name one fs filename.');
        $fs = get_file_storage();
        $video = $fs->get_file($newcontext->id, 'mod_presenterai', 'recording', $newfs->id, '/', $newfs->storagekey);
        $this->assertNotFalse($video);
        $this->assertSame('the video bytes', $video->get_content());
        $deck = $fs->get_file($newcontext->id, 'mod_presenterai', 'deck', $newfs->id, '/', $newfs->deckkey);
        $this->assertNotFalse($deck);

        // The original still has its own file, untouched.
        $oldcontext = \context_module::instance($instance->cmid);
        $this->assertNotFalse($fs->get_file($oldcontext->id, 'mod_presenterai', 'recording', $fsrec->id, '/', $fsrec->storagekey));

        // The S3 attempt on this same site keeps its key.
        $s3rows = array_filter($rows, fn($r) => $r->backend === 's3');
        $this->assertSame($s3rec->storagekey, reset($s3rows)->storagekey);

        // Bob's file was not there, so his attempt arrives honestly without media.
        $bobrows = array_filter($rows, fn($r) => (int) $r->userid === (int) $bob->id);
        $bobrow = reset($bobrows);
        $this->assertNull($bobrow->storagekey);
        $this->assertSame('notbackedup', $bobrow->mediagonereason);
        $this->assertGreaterThan(0, (int) $bobrow->mediadeletedat);
        $this->assertNull($bobrow->visualevidence);
    }

    /**
     * After a same-site restore the shared S3 object survives either copy's deletion.
     *
     * The bucket is unreachable, so a delete that was attempted would fail and
     * drop_media() would return false. True proves the shared object was left alone.
     *
     * @return void
     */
    public function test_same_site_s3_restore_is_protected_by_the_shared_key_guard(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, , , , , , , , , $s3rec] = $this->course_with_learner_work();
        $newcourseid = $this->backup_and_restore_with_users($course);
        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $copy = $DB->get_record('presenterai_recording', ['presenteraiid' => $restored->id, 'backend' => 's3'], '*', MUST_EXIST);
        $this->assertSame($s3rec->storagekey, $copy->storagekey);

        set_config('s3key', 'AKIAIOSFODNN7EXAMPLE', 'mod_presenterai');
        set_config('s3secret', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'mod_presenterai');
        set_config('s3bucket', 'presenterai-test', 'mod_presenterai');
        set_config('s3region', 'us-east-1', 'mod_presenterai');
        set_config('s3endpoint', 'http://127.0.0.1:1', 'mod_presenterai');
        set_config('s3pathstyle', 1, 'mod_presenterai');

        $original = $DB->get_record('presenterai_recording', ['id' => $s3rec->id], '*', MUST_EXIST);
        $this->assertTrue(\mod_presenterai\local\recording_manager::drop_media($original, 'learner'));
        $this->assertSame(
            $s3rec->storagekey,
            $DB->get_field('presenterai_recording', 'storagekey', ['id' => $copy->id]),
            'The restored copy lost media its learner still has.'
        );
    }

    /**
     * A same-site restore drops the S3 keys whose objects are gone, and keeps the rest.
     *
     * The recycle bin is the common path: deleting the activity deletes its bucket
     * objects, and restoring the item brings back rows naming them. A local PHP
     * server stands in for the bucket, answering 404 for any key with "gone-" in
     * it and 200 for the others.
     *
     * @return void
     */
    public function test_same_site_s3_restore_drops_keys_to_deleted_objects(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, , $alice] = $this->course_with_learner_work();
        $plugin = $this->getDataGenerator()->get_plugin_generator('mod_presenterai');
        $prefix = 'presenterai/' . $course->id . '/' . $alice->id . '/';
        $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $alice->id,
            'attemptnumber' => 3,
            'backend' => 's3',
            'storagekey' => $prefix . 'gone-recording.webm',
            'deckkey' => $prefix . 'present-deck.pdf',
        ]);
        $plugin->create_recording([
            'presenteraiid' => $instance->id,
            'userid' => $alice->id,
            'attemptnumber' => 4,
            'backend' => 's3',
            'storagekey' => $prefix . 'present-recording.webm',
            'frameskey' => $prefix . 'gone-frames.zip',
        ]);

        $server = $this->start_fake_bucket();
        try {
            $newcourseid = $this->backup_and_restore_with_users($course);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $rows = $DB->get_records(
            'presenterai_recording',
            ['presenteraiid' => $restored->id, 'backend' => 's3'],
            '',
            'attemptnumber, storagekey, deckkey, frameskey, mediagonereason'
        );

        $this->assertSame($prefix . 's3-object.webm', $rows[2]->storagekey, 'An object that is there keeps its key.');

        $this->assertNull($rows[3]->storagekey);
        $this->assertNull($rows[3]->deckkey, 'Without its recording the deck is not an attempt\'s media.');
        $this->assertSame('notbackedup', $rows[3]->mediagonereason);

        $this->assertSame($prefix . 'present-recording.webm', $rows[4]->storagekey);
        $this->assertNull($rows[4]->frameskey, 'A key to a deleted object goes.');
        $this->assertNull($rows[4]->mediagonereason);
    }

    /**
     * Start a PHP server that answers S3 HEAD requests, and point the S3 settings at it.
     *
     * @return resource The server process.
     */
    private function start_fake_bucket() {
        $dir = make_request_directory();
        file_put_contents($dir . '/router.php', '<?php
            if (strpos($_SERVER["REQUEST_URI"], "gone-") !== false) {
                http_response_code(404);
            } else {
                header("Content-Length: 5");
            }
        ');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->markTestSkipped('Could not start a local PHP server.');
        }
        $ready = false;
        for ($i = 0; $i < 50 && !$ready; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($conn) {
                fclose($conn);
                $ready = true;
            } else {
                usleep(100000);
            }
        }
        if (!$ready) {
            proc_terminate($process);
            proc_close($process);
            $this->markTestSkipped('The local PHP server did not start.');
        }

        // Moodle's curl refuses local hosts and unusual ports by default.
        set_config('curlsecurityblockedhosts', '');
        set_config('curlsecurityallowedport', '');
        set_config('s3key', 'AKIAIOSFODNN7EXAMPLE', 'mod_presenterai');
        set_config('s3secret', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'mod_presenterai');
        set_config('s3bucket', 'presenterai-test', 'mod_presenterai');
        set_config('s3region', 'us-east-1', 'mod_presenterai');
        set_config('s3endpoint', 'http://127.0.0.1:' . $port, 'mod_presenterai');
        set_config('s3pathstyle', 1, 'mod_presenterai');
        return $process;
    }

    /**
     * From another site, S3 attempts arrive without media, because the bucket is not this site's.
     *
     * @return void
     */
    public function test_other_site_s3_restore_is_not_backed_up(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course] = $this->course_with_learner_work();
        $newcourseid = $this->backup_and_restore_with_users($course, true);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $s3rows = $DB->get_records('presenterai_recording', ['presenteraiid' => $restored->id, 'backend' => 's3']);
        $this->assertCount(1, $s3rows);
        $row = reset($s3rows);
        $this->assertNull($row->storagekey);
        $this->assertSame('notbackedup', $row->mediagonereason);
    }

    /**
     * The events about a recording map their object to the restored recording.
     *
     * @return void
     */
    public function test_recording_events_map_on_restore(): void {
        $expected = ['db' => 'presenterai_recording', 'restore' => 'presenterai_recording'];
        $this->assertSame($expected, \mod_presenterai\event\recording_deleted::get_objectid_mapping());
        $this->assertSame($expected, \mod_presenterai\event\recording_downloaded::get_objectid_mapping());
    }

    /**
     * The phase 3 fields come back, and the gate log never travels.
     *
     * @return void
     */
    public function test_phase3_fields_round_trip_and_gatelog_does_not(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, , $alice, , , , , $fsrec] = $this->course_with_learner_work();
        $DB->update_record('presenterai', (object) [
            'id' => $instance->id,
            'videovision' => 1,
            'visualscored' => 1,
            'allowvisualoptout' => 1,
            'reviewbeforerelease' => 1,
        ]);
        $DB->set_field('presenterai_recording', 'visualoptout', 1, ['id' => $fsrec->id]);
        $DB->set_field('presenterai_recording', 'visualevidence', '{"note":"Hands below the desk."}', ['id' => $fsrec->id]);
        $DB->set_field('presenterai_recording', 'visualevidenceat', time(), ['id' => $fsrec->id]);
        $aiid = (int) $DB->get_field('presenterai_score', 'id', ['recordingid' => $fsrec->id, 'origin' => 'ai']);
        $DB->update_record('presenterai_score', (object) [
            'id' => $aiid,
            'visualsummary' => 'Your hands stayed in view.',
            'visualstatus' => 'summary',
            'tips' => json_encode(['Pause between points.']),
            'released' => 0,
        ]);
        $DB->insert_record('presenterai_gatelog', (object) [
            'recordingid' => $fsrec->id,
            'target' => 'summary',
            'layer' => 2,
            'gaterule' => 'deny_appearance',
            'rejectedtext' => 'Text the gate refused.',
            'timecreated' => time(),
        ]);

        $newcourseid = $this->backup_and_restore_with_users($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame(1, (int) $restored->visualscored);
        $this->assertSame(1, (int) $restored->allowvisualoptout);
        $this->assertSame(1, (int) $restored->reviewbeforerelease, 'D28: the review setting was lost.');
        $newfs = $DB->get_record_select(
            'presenterai_recording',
            'presenteraiid = ? AND userid = ? AND backend = ?',
            [$restored->id, $alice->id, 'fs'],
            '*',
            MUST_EXIST
        );
        $this->assertSame(1, (int) $newfs->visualoptout);
        $this->assertNull($newfs->visualevidence, 'The raw body language note outlived its clock in a backup.');
        $this->assertSame(0, (int) $newfs->visualevidenceat);
        $ai = $DB->get_record('presenterai_score', ['recordingid' => $newfs->id, 'origin' => 'ai'], '*', MUST_EXIST);
        $this->assertSame('Your hands stayed in view.', $ai->visualsummary);
        $this->assertSame('summary', $ai->visualstatus);
        $this->assertSame(['Pause between points.'], json_decode($ai->tips, true));
        $this->assertSame(0, (int) $ai->released, 'D28: a held score came back released.');
        $teacher = $DB->get_record('presenterai_score', ['recordingid' => $newfs->id, 'origin' => 'teacher'], '*', MUST_EXIST);
        $this->assertSame('', $teacher->visualstatus);
        $this->assertSame(1, (int) $teacher->released);

        $this->assertSame(1, $DB->count_records('presenterai_gatelog'), 'The gate log was copied by the restore.');
        $this->assertFalse($DB->record_exists('presenterai_gatelog', ['recordingid' => $newfs->id]));
    }

    /**
     * The separate audio track travels with the recording on the File API, under a fresh key,
     * and a track whose file didn't arrive is forgotten.
     *
     * @return void
     */
    public function test_audio_track_round_trips(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, , $context, $alice, $bob, , , , $fsrec, , $missingrec] = $this->course_with_learner_work();
        $DB->set_field('presenterai_recording', 'audiokey', 'original-audio-key.ogg', ['id' => $fsrec->id]);
        $this->media_file($context, 'audio', (int) $fsrec->id, 'original-audio-key.ogg', 'OggS the audio track');
        $DB->set_field('presenterai_recording', 'audiokey', 'no-file-for-this-audio.ogg', ['id' => $missingrec->id]);

        $newcourseid = $this->backup_and_restore_with_users($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $newcm = get_coursemodule_from_instance('presenterai', $restored->id, $newcourseid, false, MUST_EXIST);
        $newcontext = \context_module::instance($newcm->id);
        $newfs = $DB->get_record_select(
            'presenterai_recording',
            'presenteraiid = ? AND userid = ? AND backend = ?',
            [$restored->id, $alice->id, 'fs'],
            '*',
            MUST_EXIST
        );
        $this->assertNotEmpty($newfs->audiokey);
        $this->assertNotSame('original-audio-key.ogg', $newfs->audiokey, 'Two rows now name one fs filename.');
        $this->assertStringEndsWith('.ogg', $newfs->audiokey);
        $file = get_file_storage()->get_file($newcontext->id, 'mod_presenterai', 'audio', $newfs->id, '/', $newfs->audiokey);
        $this->assertNotFalse($file, 'The audio track was left out of the backup.');
        $this->assertSame('OggS the audio track', $file->get_content());

        $bobrow = $DB->get_record(
            'presenterai_recording',
            ['presenteraiid' => $restored->id, 'userid' => $bob->id],
            '*',
            MUST_EXIST
        );
        $this->assertNull($bobrow->audiokey);
    }

    /**
     * The preset (0.6.0) travels with a duplicate, and an activity without one stays without one.
     *
     * @return void
     */
    public function test_duplicate_keeps_preset(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $course = $this->getDataGenerator()->create_course();
        foreach (['practice' => 'practice', 'none' => null] as $label => $preset) {
            $fields = ['course' => $course->id];
            if ($preset !== null) {
                $fields['presentationtype'] = $preset;
            }
            $instance = $this->getDataGenerator()->create_module('presenterai', $fields);
            $cm = get_coursemodule_from_id('presenterai', $instance->cmid, 0, false, MUST_EXIST);
            $newcm = duplicate_module($course, $cm);
            $copy = $DB->get_record('presenterai', ['id' => $newcm->instance], '*', MUST_EXIST);
            $this->assertSame($preset, $copy->preset, $label);
        }
    }

    /**
     * Duplicating an activity that chose a course level rubric keeps that choice.
     *
     * The course rubric isn't in the activity's backup, so there is no
     * mapping for it. Without the same site fallback the copy would resolve
     * to the newest course rubric instead, a rubric the teacher didn't choose.
     *
     * @return void
     */
    public function test_duplicate_keeps_course_level_rubric(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $course = $this->getDataGenerator()->create_course();
        $coursectx = \context_course::instance($course->id);
        $criteria = [['name' => 'Content', 'description' => 'What was said.', 'max_score' => 5, 'visual' => false]];
        $chosen = \mod_presenterai\local\rubric_manager::create((int) $coursectx->id, 'speech', 'Chosen B', $criteria);
        $this->waitForSecond();
        $newer = \mod_presenterai\local\rubric_manager::create((int) $coursectx->id, 'speech', 'Newer A', $criteria);
        $instance = $this->getDataGenerator()->create_module('presenterai', ['course' => $course->id, 'rubricid' => $chosen]);
        $this->assertSame($chosen, (int) $DB->get_field('presenterai', 'rubricid', ['id' => $instance->id]));

        $cm = get_coursemodule_from_id('presenterai', $instance->cmid, 0, false, MUST_EXIST);
        $newcm = duplicate_module($course, $cm);

        $copy = $DB->get_record('presenterai', ['id' => $newcm->instance], '*', MUST_EXIST);
        $this->assertSame($chosen, (int) $copy->rubricid);
        $resolved = \mod_presenterai\local\rubric_manager::resolve($copy, \context_module::instance($newcm->id));
        $this->assertSame($chosen, (int) $resolved['rubricid']);
        $this->assertNotSame($newer, (int) $resolved['rubricid']);
    }

    /**
     * Calibration rows for the course_with_learner_work() activity, written straight to the tables.
     *
     * @param \stdClass $instance The activity.
     * @param \context_module $context Its context.
     * @param \stdClass $teacher The instructor.
     * @param \stdClass $fsrec Alice's finished attempt.
     * @return array [oldcalibrationid, activecalibrationid, generatedsampleid, attemptsampleid, uploadingsampleid,
     *     pendingsampleid, writingsampleid]
     */
    private function calibration_rows(\stdClass $instance, \context_module $context, \stdClass $teacher, \stdClass $fsrec): array {
        global $DB;

        route_resolver::reset_test_doubles();
        route_resolver::set_test_client(route_resolver::PURPOSE_SCORE, scorer_test::fake_client([]));
        $first = calibration::save($instance, $context, ['clarity' => [4 => 3]], ['n' => 1], (int) $teacher->id);
        $second = calibration::save($instance, $context, ['clarity' => [5 => 4]], ['n' => 2], (int) $teacher->id);

        $sample = function (string $kind, ?int $recordingid, string $status = 'scored') use ($instance, $teacher, $DB): int {
            return (int) $DB->insert_record('presenterai_calsample', (object) [
                'presenteraiid' => $instance->id,
                'kind' => $kind,
                'recordingid' => $recordingid,
                'transcript' => $kind === 'generated' ? 'A made up talk.' : null,
                'durationseconds' => 60,
                'aiscores' => '[]',
                'aistatus' => $status,
                'airoute' => 'claude',
                'aimodel' => 'a-model',
                'rubrichash' => sha1('the rubric it was scored under'),
                'audiomodel' => $kind === 'attempt' ? 'gemini:audio-one' : null,
                'visualkey' => $kind === 'attempt' ? 'openai:vision-one:' . sha1('the visual criteria') : null,
                'createdby' => $teacher->id,
                'timecreated' => time(),
            ]);
        };
        $uploading = $DB->get_record('presenterai_recording', ['presenteraiid' => $instance->id, 'status' => 'uploading']);
        $generated = $sample('generated', null);
        $attempt = $sample('attempt', (int) $fsrec->id);
        $gone = $sample('attempt', (int) $uploading->id);
        $pending = $sample('generated', null, 'pending');
        $writing = $sample('generated', null, 'generating');
        foreach ([$generated, $attempt, $gone] as $sampleid) {
            $DB->insert_record('presenterai_calmark', (object) [
                'sampleid' => $sampleid,
                'userid' => $teacher->id,
                'scores' => '{"clarity":4}',
                'ratercomment' => 'Mark ' . $sampleid,
                'timemodified' => time(),
            ]);
        }
        return [$first, $second, $generated, $attempt, $gone, $pending, $writing];
    }

    /**
     * Without user data: the active calibration and generated samples travel, with no user id, marks or attempt samples.
     *
     * @return void
     */
    public function test_calibration_and_generated_samples_restore_without_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        $this->calibration_rows($instance, $context, $teacher, $fsrec);

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $newcm = get_coursemodule_from_instance('presenterai', $restored->id, $newcourseid, false, MUST_EXIST);
        $newcontext = \context_module::instance($newcm->id);

        $cals = $DB->get_records('presenterai_calibration', ['presenteraiid' => $restored->id]);
        $this->assertCount(1, $cals, 'Only the active calibration travels.');
        $cal = reset($cals);
        $this->assertSame(1, (int) $cal->active);
        $this->assertSame(0, (int) $cal->appliedby);
        $stats = json_decode($cal->stats, true);
        $this->assertSame(2, $stats['n']);
        $this->assertSame(['route' => '', 'model' => ''], $stats[calibration::STATS_AUDIO]);
        $state = calibration::state($restored, $newcontext);
        $this->assertTrue($state['applies'], 'The restored calibration does not apply in the copy: ' . $state['reason']);

        // The sample still being written is dropped; the one waiting to be scored comes back failed, with
        // nothing queued, for "Score the samples again" to pick up.
        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $restored->id], 'id');
        $this->assertCount(2, $samples);
        [$sample, $waiting] = array_values($samples);
        $this->assertSame('generated', $sample->kind);
        $this->assertSame('scored', $sample->aistatus);
        $this->assertSame('A made up talk.', $sample->transcript);
        $this->assertSame(sha1('the rubric it was scored under'), $sample->rubrichash);
        $this->assertSame(0, (int) $sample->createdby);
        $this->assertSame(0, $DB->count_records('presenterai_calmark', ['sampleid' => $sample->id]));
        $this->assertSame('failed', $waiting->aistatus);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks(\mod_presenterai\task\score_calibration_sample::class));
        $this->assertContains(
            (int) $waiting->id,
            \mod_presenterai\local\calibration_samples::rescorable($restored, $newcontext)
        );
    }

    /**
     * A backup without user data holds no mark, no attempt sample and no user id from the calibration.
     *
     * @return void
     */
    public function test_backup_without_user_data_holds_no_calibration_user_data(): void {
        global $CFG, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        $this->calibration_rows($instance, $context, $teacher, $fsrec);

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $file = make_backup_temp_directory($backupid) . '/activities/presenterai_' . $instance->cmid . '/presenterai.xml';
        $this->assertFileExists($file);
        $xml = file_get_contents($file);
        $this->assertStringContainsString('<calsample ', $xml);
        $this->assertStringNotContainsString('<calmark', $xml);
        $this->assertStringNotContainsString('<kind>attempt</kind>', $xml);
        preg_match_all('~<(createdby|appliedby)>([^<]*)</\1>~', $xml, $ids);
        $this->assertNotEmpty($ids[2]);
        $this->assertSame(['0'], array_values(array_unique($ids[2])));
    }

    /**
     * Restoring with the users but not this activity's user data leaves createdby and appliedby at 0.
     *
     * @return void
     */
    public function test_restore_without_activity_user_data_drops_calibration_user_ids(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        $this->calibration_rows($instance, $context, $teacher, $fsrec);

        $newcourseid = $this->backup_and_restore_with_users($course, false, false);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertTrue($DB->record_exists('user_enrolments', ['userid' => $teacher->id]));
        $cal = $DB->get_record('presenterai_calibration', ['presenteraiid' => $restored->id], '*', MUST_EXIST);
        $this->assertSame(0, (int) $cal->appliedby);
        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $restored->id]);
        $this->assertNotEmpty($samples);
        foreach ($samples as $sample) {
            $this->assertSame('generated', $sample->kind);
            $this->assertSame(0, (int) $sample->createdby);
        }
        $this->assertSame(0, $DB->count_records_select(
            'presenterai_calmark',
            'sampleid IN (' . implode(',', array_keys($samples)) . ')'
        ));
    }

    /**
     * A duplicated activity keeps an active calibration that still applies, and its written samples.
     *
     * @return void
     */
    public function test_duplicate_keeps_an_applying_calibration_and_its_samples(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        [, $activecal] = $this->calibration_rows($instance, $context, $teacher, $fsrec);
        $this->assertTrue(calibration::state($instance, $context)['applies']);

        $cm = get_coursemodule_from_id('presenterai', $instance->cmid, 0, false, MUST_EXIST);
        $newcm = duplicate_module($course, $cm);
        $copy = $DB->get_record('presenterai', ['id' => $newcm->instance], '*', MUST_EXIST);
        $copyctx = \context_module::instance($newcm->id);

        $state = calibration::state($copy, $copyctx);
        $this->assertTrue($state['applies'], 'The copy\'s calibration does not apply: ' . $state['reason']);
        $this->assertNotSame($activecal, (int) $state['row']->id);
        $out = calibration::apply_to_criteria([
            ['name' => 'Clarity', 'score' => 5, 'max_score' => 5, 'feedback' => '', 'assessed' => true],
        ], $copy, $copyctx);
        $this->assertSame(4, $out[0]['score']);
        $this->assertSame((int) $state['row']->id, $out[0]['calibrationid']);

        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $copy->id]);
        $this->assertNotEmpty($samples);
        foreach ($samples as $sample) {
            $this->assertSame('generated', $sample->kind);
        }
    }

    /**
     * With user data: marks and attempt samples arrive with their ids remapped, and a score's calibrationid follows.
     *
     * @return void
     */
    public function test_marks_and_attempt_samples_restore_with_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        [$oldcal, $activecal] = $this->calibration_rows($instance, $context, $teacher, $fsrec);
        // One score adjusted by the active calibration, one by an older calibration that doesn't travel.
        $scoreids = [];
        foreach ([$activecal, $oldcal] as $calid) {
            $id = $this->score_row((int) $fsrec->id, (int) $fsrec->userid, 'ai', 0, 0);
            $DB->set_field('presenterai_score', 'scores', json_encode([[
                'name' => 'Clarity', 'score' => 4, 'max_score' => 5, 'ai_score' => 5, 'calibrated' => true,
                'calibrationid' => $calid,
            ]]), ['id' => $id]);
            $scoreids[$calid] = $id;
        }

        $newcourseid = $this->backup_and_restore_with_users($course);

        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $newcal = $DB->get_record('presenterai_calibration', ['presenteraiid' => $restored->id], '*', MUST_EXIST);
        $this->assertSame((int) $teacher->id, (int) $newcal->appliedby);

        // The generated, the attempt and the waiting samples: not the one being written, nor the one whose
        // recording is not in the backup.
        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $restored->id], 'id');
        $this->assertCount(3, $samples, 'The sample of a recording that is not in the backup was restored.');
        $newrec = $DB->get_record('presenterai_recording', [
            'presenteraiid' => $restored->id, 'userid' => $fsrec->userid, 'backend' => 'fs',
        ], '*', MUST_EXIST);
        $attempts = array_filter($samples, fn($row) => $row->kind === 'attempt');
        $this->assertCount(1, $attempts);
        $attempt = reset($attempts);
        $this->assertSame((int) $newrec->id, (int) $attempt->recordingid);
        $this->assertNotSame((int) $fsrec->id, (int) $attempt->recordingid);
        $this->assertSame((int) $teacher->id, (int) $attempt->createdby);
        $this->assertSame('gemini:audio-one', $attempt->audiomodel);
        $this->assertSame('openai:vision-one:' . sha1('the visual criteria'), $attempt->visualkey);

        $this->assertSame(2, $DB->count_records_select(
            'presenterai_calmark',
            'sampleid IN (' . implode(',', array_keys($samples)) . ')'
        ));
        $mark = $DB->get_record('presenterai_calmark', ['sampleid' => $attempt->id], '*', MUST_EXIST);
        $this->assertSame((int) $teacher->id, (int) $mark->userid);
        $this->assertSame('{"clarity":4}', $mark->scores);

        // The restored scores: one points at the restored calibration, the other loses only the dangling id.
        $newscores = $DB->get_records('presenterai_score', ['recordingid' => $newrec->id, 'origin' => 'ai']);
        $seen = [];
        foreach ($newscores as $score) {
            $criterion = json_decode($score->scores, true)[0];
            if (array_key_exists('calibrationid', $criterion)) {
                $this->assertSame((int) $newcal->id, (int) $criterion['calibrationid']);
                $seen['mapped'] = true;
            } else if (!empty($criterion['calibrated'])) {
                $this->assertSame(5, $criterion['ai_score']);
                $this->assertSame(4, $criterion['score']);
                $seen['stripped'] = true;
            }
        }
        $this->assertEqualsCanonicalizing(['mapped', 'stripped'], array_keys($seen));
    }

    /**
     * A backup whose calibration rows lack the route and model elements still restores, with '' in those
     * NOT NULL columns, which have no default, and null for a missing audiomodel or visualkey.
     *
     * @return void
     */
    public function test_restore_without_route_and_model_elements_inserts_empty_strings(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$course, $instance, $context, , , $teacher, , , $fsrec] = $this->course_with_learner_work();
        $this->calibration_rows($instance, $context, $teacher, $fsrec);
        $stripped = 0;
        $edit = function (string $path) use (&$stripped): void {
            foreach (glob($path . '/activities/presenterai_*/presenterai.xml') as $file) {
                $xml = preg_replace(
                    '~\s*<(airoute|aimodel|audiomodel|visualkey|route|model)>[^<]*</\1>~',
                    '',
                    file_get_contents($file),
                    -1,
                    $count
                );
                $stripped += $count;
                file_put_contents($file, $xml);
            }
        };

        $newcourseid = $this->backup_and_restore_with_users($course, false, true, $edit);

        $this->assertGreaterThan(0, $stripped);
        $restored = $DB->get_record('presenterai', ['course' => $newcourseid], '*', MUST_EXIST);
        $cal = $DB->get_record('presenterai_calibration', ['presenteraiid' => $restored->id], '*', MUST_EXIST);
        $this->assertSame('', $cal->route);
        $this->assertSame('', $cal->model);
        $samples = $DB->get_records('presenterai_calsample', ['presenteraiid' => $restored->id]);
        $this->assertNotEmpty($samples);
        foreach ($samples as $sample) {
            $this->assertSame('', $sample->airoute);
            $this->assertSame('', $sample->aimodel);
            $this->assertNull($sample->audiomodel);
            $this->assertNull($sample->visualkey);
        }
    }
}
