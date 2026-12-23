<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_plumglot;

use local_plumglot\local\checker;
use local_plumglot\local\job;
use local_plumglot\local\report;

/**
 * End-to-end test of a translation with the test service.
 *
 * @package    local_plumglot
 * @category   test
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_plumglot\local\job
 * @covers     \local_plumglot\local\backup_walker
 * @covers     \local_plumglot\local\report
 */
final class job_test extends \advanced_testcase {
    /**
     * Makes a small course and starts a job for it.
     *
     * @param int $review
     * @return array [course, job]
     */
    private function start(int $review): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('engine', 'test', 'local_plumglot');
        set_config('confirmestimate', 0, 'local_plumglot');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Online safety', 'summary' => '<p>Learn about strong passwords.</p>',
            'summaryformat' => FORMAT_HTML]);
        $gen->create_module('page', ['course' => $course->id, 'name' => 'Why passwords matter',
            'content' => '<p>Strong passwords protect accounts and data.</p>']);
        $forum = $gen->create_module('forum', ['course' => $course->id, 'name' => 'Questions']);
        $student = $gen->create_and_enrol($course, 'student');
        $gen->get_plugin_generator('mod_forum')->create_discussion(['course' => $course->id, 'forum' => $forum->id,
            'userid' => $student->id]);
        $job = job::create((object)['targetlang' => 'es', 'sourcelang' => '', 'fullname' => 'Online safety (Spanish)',
            'shortname' => 'SAFE_es', 'categoryid' => $course->category, 'review' => $review], $course->id);
        return [$course, $job];
    }

    /**
     * With the estimate switched on, the job waits after finding the texts, then counts what it used.
     */
    public function test_estimate_then_usage(): void {
        global $DB;
        [$course, $job] = $this->start(1);
        set_config('confirmestimate', 1, 'local_plumglot');
        set_config('priceinput', '1', 'local_plumglot');
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('estimate', $job->status, (string)$job->errormsg);
        $costs = json_decode($job->costs, true);
        $this->assertGreaterThan(0, $costs['est']['requests']);
        $this->assertNull($costs['prices'], 'Prices are taken when the job is created.');
        $this->assertFalse($DB->record_exists(job::STRTABLE, ['jobid' => $job->id, 'status' => 'ok']));

        job::start_translating($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('review', $job->status, (string)$job->errormsg);
        $costs = json_decode($job->costs, true);
        $this->assertSame($costs['est']['requests'], $costs['requests']);
        $this->assertGreaterThan(0, $costs['in']);
        $this->assertSame(['test' => $costs['requests']], $costs['models']);
        $view = \local_plumglot\local\ui::costs($job);
        $this->assertTrue($view['hasusage']);
        $this->assertFalse($view['hasprices']);
    }

    public function test_translate_without_review_creates_hidden_course(): void {
        global $DB;
        [$course, $job] = $this->start(0);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);

        $new = get_course($job->newcourseid);
        $this->assertEquals(0, $new->visible);
        $this->assertSame('Online safety (Spanish)', $new->fullname);
        $page = $DB->get_record('page', ['course' => $new->id]);
        $this->assertStringContainsString('⟪', $page->content);
        $this->assertStringContainsString('⟪', $page->name);

        // The original is unchanged.
        $this->assertSame(
            '<p>Strong passwords protect accounts and data.</p>',
            $DB->get_field('page', 'content', ['course' => $course->id])
        );

        // Learner data is not copied, and the report says so.
        $this->assertSame(0, $DB->count_records('forum_posts', ['discussion' => 0]) +
            $DB->count_records_sql('SELECT COUNT(1) FROM {forum_discussions} WHERE course = ?', [$new->id]));
        $report = json_decode($job->report, true);
        $this->assertContains('forumposts', array_column($report['missing'], 'kind'));
    }

    public function test_review_then_build_and_update_keeps_ignored(): void {
        global $DB;
        [, $job] = $this->start(1);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('review', $job->status);
        $this->assertGreaterThan(0, $job->total);

        job::start_build($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $newcourseid = $job->newcourseid;

        job::tick($job, 'abc123', true, true);
        job::tick($job, 'def456', true);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame([], job::learner_data($job));

        // The dialogue says what an update costs.
        $confirm = \local_plumglot\local\ui::update_confirm($job);
        $this->assertStringContainsString('including 1 thing you marked as done', $confirm['html']);
        $this->assertFalse($confirm['deletedata']);

        // Update the translated course: same course. What was ignored stays ignored; what was done there has to be done again.
        job::start_build($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->assertEquals($newcourseid, $job->newcourseid);
        $this->assertSame(['abc123'], array_keys(json_decode($job->report, true)['ticks']));
        $this->assertStringNotContainsString('marked as done', \local_plumglot\local\ui::update_confirm($job)['html']);
    }

    /**
     * What was ignored before the course exists is off its to-do list; the rest is counted until it is done.
     */
    public function test_choices_before_become_todo_list(): void {
        global $DB;
        [$course, $job] = $this->start(1);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $page = $DB->get_field('page', 'id', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('page', $page);
        $DB->insert_record('course_modules_completion', ['coursemoduleid' => $cm->id, 'userid' => $student->id,
            'completionstate' => 1, 'timemodified' => time()]);
        $glossary = $this->getDataGenerator()->create_module('glossary', ['course' => $course->id, 'name' => 'Safety words']);
        $this->getDataGenerator()->get_plugin_generator('mod_glossary')->create_content($glossary);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);

        $before = report::context($job);
        $this->assertGreaterThan(1, $before['total']);
        $this->assertSame(0, $before['ticked']);
        // Learner data is listed for information, not as something to do.
        $this->assertCount(2, $before['learnerdata']);
        $this->assertStringContainsString('2 to do', $before['missingprogress']);
        job::tick($job, $before['missing'][0]['key'], true, true);

        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        job::start_build($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $after = report::context($job);
        $this->assertTrue($after['missing'][0]['ignored']);
        $this->assertSame($before['total'] - 1, report::summary($job)['left']);
        $steps = \local_plumglot\local\ui::job_state($job)['steps'];
        $this->assertTrue(end($steps)['current']);

        // Back on the list, then everything done.
        job::tick($job, $before['missing'][0]['key'], false);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame($before['total'], report::summary($job)['left']);
        job::tick($job, array_column($after['missing'], 'key'), true);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertFalse(report::context($job)['missing'][0]['ignored']);
        $this->assertTrue(report::summary($job)['alldone']);
        $steps = \local_plumglot\local\ui::job_state($job)['steps'];
        $this->assertTrue(end($steps)['done']);
    }

    /**
     * The course name among the translations is the name of the new course, unless someone typed one.
     */
    public function test_name_of_the_new_course(): void {
        global $DB;
        [$course, $job] = $this->start(1);
        // Typed on the start page: kept, and shown as the translation of the course name.
        job::run($job->id);
        $select = "jobid = ? AND skey LIKE 'course/course.xml::%/fullname'";
        $row = $DB->get_record_select(job::STRTABLE, $select, [$job->id]);
        $this->assertSame(['Online safety (Spanish)', 'edited'], [$row->target, $row->status]);

        // Left empty: the translated name.
        $job = job::create((object)['targetlang' => 'es', 'sourcelang' => '', 'fullname' => '', 'shortname' => 'SAFE_es2',
            'categoryid' => $course->category, 'review' => 1], $course->id);
        $this->assertStringStartsWith('Online safety (', $job->fullname);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $row = $DB->get_record_select(job::STRTABLE, $select, [$job->id]);
        $this->assertStringContainsString('⟪', $row->target);
        $this->assertSame($row->target, $job->fullname);

        // Changed while checking: that name is used.
        $DB->update_record(job::STRTABLE, (object)['id' => $row->id, 'target' => 'Suelo sano', 'status' => 'edited']);
        job::sync_name($job);
        $this->assertNull(job::start_build($job));
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->assertSame('Suelo sano', get_course($job->newcourseid)->fullname);
    }

    /**
     * A name that does not fit is named before the course is created, not a database error afterwards.
     */
    public function test_name_that_is_too_long(): void {
        global $DB;
        [, $job] = $this->start(1);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $row = $DB->get_record_select(job::STRTABLE, "jobid = ? AND skey LIKE 'activities/page%/name'", [$job->id]);
        // 255 characters in Moodle 4.5, 1333 in later versions.
        $max = checker::max_length($row->skey);
        $this->assertSame((int)$DB->get_columns('page')['name']->max_length, $max);
        $DB->set_field(job::STRTABLE, 'target', str_repeat('x', $max + 1), ['id' => $row->id]);

        $this->assertNotNull(job::start_build($job));
        $this->assertSame('review', $DB->get_field(job::TABLE, 'status', ['id' => $job->id]));
        $row = $DB->get_record(job::STRTABLE, ['id' => $row->id]);
        $this->assertSame('check', $row->status);
        $this->assertStringContainsString((string)($max + 1), $row->notes);
        $this->assertTrue(checker::too_long($row));

        $DB->update_record(job::STRTABLE, (object)['id' => $row->id, 'target' => 'Corto', 'status' => 'edited', 'notes' => null]);
        $this->assertNull(job::start_build($job));
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->assertTrue($DB->record_exists('page', ['course' => $job->newcourseid, 'name' => 'Corto']));
    }

    /**
     * When creating the course fails, the translations can still be looked at.
     */
    public function test_translations_stay_open_after_a_failure(): void {
        global $DB;
        [, $job] = $this->start(1);
        $this->assertFalse(job::can_review($job));
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $job->status = 'failed';
        $this->assertTrue(job::can_review($job));
        $this->assertSame(get_string('failed_build', 'local_plumglot'), \local_plumglot\local\ui::job_state($job)['message']);
    }

    /**
     * Changes made after the course exists are counted until they are in the course.
     */
    public function test_changes_waiting_for_an_update(): void {
        global $DB;
        [, $job] = $this->start(1);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $row = $DB->get_record_select(job::STRTABLE, "jobid = ? AND skey LIKE 'activities/page%/name'", [$job->id]);
        $this->assertNull(job::course_hash($job, $row, 'Anything'), 'Without a course there is nothing to update.');
        job::start_build($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame(0, job::counts($job->id)['changed']);

        $first = $row->target;
        $row->coursehash = job::course_hash($job, $row, 'Otro nombre');
        $row->target = 'Otro nombre';
        $DB->update_record(job::STRTABLE, $row);
        $this->assertSame(1, job::counts($job->id)['changed']);
        // Changed back: nothing to bring over any more.
        $this->assertNull(job::course_hash($job, $row, $first));

        job::start_build($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->assertSame(0, job::counts($job->id)['changed']);
        $this->assertTrue($DB->record_exists('page', ['course' => $job->newcourseid, 'name' => 'Otro nombre']));
    }

    /**
     * The name Moodle makes from the text of a text and media area follows the text.
     */
    public function test_automatic_label_name_is_no_text_of_its_own(): void {
        global $DB;
        [$course, $job] = $this->start(0);
        $this->getDataGenerator()->create_module('label', ['course' => $course->id,
            'intro' => '<p>Lock your screen before you leave the <b>room</b>, even for a short time.</p>']);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $where = "jobid = ? AND skey LIKE 'activities/label%/name'";
        $this->assertFalse($DB->record_exists_select(job::STRTABLE, $where, [$job->id]));
        $label = $DB->get_record('label', ['course' => $job->newcourseid]);
        $this->assertStringContainsString('⟪', $label->intro);
        $this->assertStringStartsWith('⟪', $label->name);
        $this->assertStringEndsWith('...', $label->name);
    }

    /**
     * An H5P file is part of its activity, not a second entry.
     */
    public function test_h5p_file_belongs_to_its_activity(): void {
        $areas = ['H5P: Fruit', 'H5P: Fruit (fruit.h5p)', 'Content bank (other.h5p)'];
        $this->assertSame('H5P: Fruit', report::place($areas[1], $areas));
        $this->assertSame($areas[2], report::place($areas[2], $areas));
    }

    public function test_learner_data_in_translated_course_is_listed(): void {
        global $DB;
        [, $job] = $this->start(0);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol(get_course($job->newcourseid), 'student');
        $forum = $DB->get_record('forum', ['course' => $job->newcourseid, 'type' => 'general'], '*', IGNORE_MULTIPLE);
        $gen->get_plugin_generator('mod_forum')->create_discussion(['course' => $job->newcourseid, 'forum' => $forum->id,
            'userid' => $student->id]);
        $this->assertCount(1, job::learner_data($job));
    }

    /**
     * Replacing the contents of the translated course needs a right in that course, not only in the original.
     */
    public function test_update_needs_right_in_translated_course(): void {
        global $DB;
        [$course, $job] = $this->start(1);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $gen = $this->getDataGenerator();
        $manager = $gen->create_and_enrol($course, 'manager');
        $this->setUser($manager);
        $this->assertTrue(job::may_update($job), 'There is no translated course yet.');
        $this->assertNull(job::start_build($job));
        $this->setAdminUser();
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->setUser($manager);
        $this->assertSame(get_string('error_updatenotallowed', 'local_plumglot'), job::start_build($job));
        $this->assertSame('done', $DB->get_field(job::TABLE, 'status', ['id' => $job->id]));
        $gen->enrol_user($manager->id, $job->newcourseid, 'manager');
        $this->assertNull(job::start_build($job));
    }

    public function test_media_links_and_files(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('engine', 'test', 'local_plumglot');
        set_config('confirmestimate', 0, 'local_plumglot');
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $otherpage = $gen->create_module('page', ['course' => $other->id]);
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id, 'name' => 'Links',
            'content' => '<p><a href="' . $CFG->wwwroot . '/mod/page/view.php?id=' . $otherpage->cmid . '">Other</a> ' .
                '<a href="' . $CFG->wwwroot . '/course/view.php?id=' . $course->id . '">This course</a></p>']);
        $fs = get_file_storage();
        $fs->create_file_from_string(['contextid' => \context_module::instance($page->cmid)->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'field.mp4'], str_repeat('v', 5000));
        $gen->create_module('h5pactivity', ['course' => $course->id, 'name' => 'Guess',
            'packagefilepath' => 'h5p/tests/fixtures/guess-the-answer.h5p']);
        $job = job::create((object)['targetlang' => 'es', 'sourcelang' => 'en', 'fullname' => 'Links (es)',
            'shortname' => 'LINKS_es', 'categoryid' => $course->category, 'extra' => 'Keep sentences short.'], $course->id);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);
        $this->assertSame('Keep sentences short.', $job->extra);

        $kept = json_decode($job->report, true)['kept'];
        $names = array_map(fn($i) => $i['kind'] . ':' . $i['name'], $kept);
        // A picture inside the H5P package, with its file name.
        $this->assertContains('image:guess-the-answer.h5p: images/solutionImage-55487f41b3f85.jpg', $names);
        // A link to another course is listed; the link to the course itself is pointed to the new course.
        $this->assertContains('sitelink:' . $CFG->wwwroot . '/mod/page/view.php?id=' . $otherpage->cmid, $names);
        $this->assertNotContains('sitelink:' . $CFG->wwwroot . '/course/view.php?id=' . $course->id, $names);

        // The working copy keeps no copies of the files; the new course still has them.
        $this->assertFalse(is_file(job::dir($job) . '/files/' . substr(sha1(str_repeat('v', 5000)), 0, 2) . '/' .
            sha1(str_repeat('v', 5000))));
        $newpage = $DB->get_record('page', ['course' => $job->newcourseid]);
        $newcm = get_coursemodule_from_instance('page', $newpage->id);
        $file = $fs->get_file(\context_module::instance($newcm->id)->id, 'mod_page', 'content', 0, '/', 'field.mp4');
        $this->assertSame(str_repeat('v', 5000), $file->get_content());
        $this->assertStringContainsString('/course/view.php?id=' . $job->newcourseid, $newpage->content);
    }
}
