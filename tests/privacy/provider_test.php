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

namespace local_plumglot\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use local_plumglot\local\job;

/**
 * Privacy provider tests.
 *
 * @package    local_plumglot
 * @category   test
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_plumglot\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * A course with a job started by one manager and an item ticked off by another.
     *
     * @return array [course, starter, ticker, job]
     */
    private function setup_job(): array {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $starter = $gen->create_user();
        $ticker = $gen->create_user();
        $this->setUser($starter);
        $job = job::create((object)['targetlang' => 'fr', 'sourcelang' => '', 'fullname' => 'Copy', 'shortname' => 'C1',
            'categoryid' => $course->category], $course->id);
        $this->setUser($ticker);
        job::tick($job, 'k1', true);
        $this->setUser();
        return [$course, $starter, $ticker, $DB->get_record(job::TABLE, ['id' => $job->id])];
    }

    public function test_contexts_and_users(): void {
        [$course, $starter, $ticker] = $this->setup_job();
        $context = \context_course::instance($course->id);
        $this->assertEquals([$context->id], provider::get_contexts_for_userid($starter->id)->get_contextids());
        $this->assertEquals([$context->id], provider::get_contexts_for_userid($ticker->id)->get_contextids());
        $other = $this->getDataGenerator()->create_user();
        $this->assertEmpty(provider::get_contexts_for_userid($other->id)->get_contextids());

        $userlist = new userlist($context, 'local_plumglot');
        provider::get_users_in_context($userlist);
        $ids = $userlist->get_userids();
        sort($ids);
        $expected = [$starter->id, $ticker->id];
        sort($expected);
        $this->assertEquals($expected, $ids);
    }

    public function test_export(): void {
        [$course, $starter] = $this->setup_job();
        $context = \context_course::instance($course->id);
        provider::export_user_data(new approved_contextlist($starter, 'local_plumglot', [$context->id]));
        $data = writer::with_context($context)->get_data([get_string('pluginname', 'local_plumglot')]);
        $this->assertCount(1, $data->jobs);
        $this->assertSame('Copy', $data->jobs[0]->newcourse);
    }

    public function test_delete_for_user_keeps_job(): void {
        global $DB;
        [$course, $starter, $ticker, $job] = $this->setup_job();
        $context = \context_course::instance($course->id);
        provider::delete_data_for_user(new approved_contextlist($ticker, 'local_plumglot', [$context->id]));
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertEquals($starter->id, $job->userid);
        $this->assertSame(0, json_decode($job->report, true)['ticks']['k1']['by']);

        provider::delete_data_for_users(new approved_userlist($context, 'local_plumglot', [$starter->id]));
        $this->assertEquals(0, $DB->get_field(job::TABLE, 'userid', ['id' => $job->id]));
    }

    public function test_delete_for_all_users(): void {
        global $DB;
        [$course, , , $job] = $this->setup_job();
        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertEquals(0, $job->userid);
        $this->assertSame(0, json_decode($job->report, true)['ticks']['k1']['by']);
    }
}
