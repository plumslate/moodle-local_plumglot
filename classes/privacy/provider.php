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

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 *
 * A job stores the user who started it, and the translation report stores who ticked off an item. Both are kept
 * in the context of the original course. Course texts (not user data: learner data is never copied) are sent to
 * the AI service through Moodle's AI subsystem, which keeps its own records of each request.
 *
 * Deleting a user's data keeps the job (it belongs to the course) but removes the link to the user.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_plumglot_job', [
            'userid' => 'privacy:metadata:job:userid',
            'courseid' => 'privacy:metadata:job:courseid',
            'fullname' => 'privacy:metadata:job:fullname',
            'targetlang' => 'privacy:metadata:job:targetlang',
            'report' => 'privacy:metadata:job:report',
            'costs' => 'privacy:metadata:job:costs',
            'timecreated' => 'privacy:metadata:job:timecreated',
            'timemodified' => 'privacy:metadata:job:timemodified',
        ], 'privacy:metadata:job');
        $collection->add_external_location_link('aisubsystem', [
            'coursetexts' => 'privacy:metadata:ai:coursetexts',
            'userid' => 'privacy:metadata:ai:userid',
        ], 'privacy:metadata:ai');
        return $collection;
    }

    /**
     * SQL condition for jobs linked to a user: started by them or with an item they ticked off.
     *
     * @param int $userid
     * @return array [sql, params]
     */
    private static function user_condition(int $userid): array {
        global $DB;
        $sql = '(j.userid = :userid OR ' . $DB->sql_like('j.report', ':tick1') . ' OR ' .
            $DB->sql_like('j.report', ':tick2') . ')';
        return [$sql, ['userid' => $userid, 'tick1' => '%"by":' . $userid . ',%', 'tick2' => '%"by":' . $userid . '}%']];
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        [$cond, $params] = self::user_condition($userid);
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            "SELECT ctx.id FROM {context} ctx
            JOIN {local_plumglot_job} j ON j.courseid = ctx.instanceid AND ctx.contextlevel = :level WHERE $cond",
            $params + ['level' => CONTEXT_COURSE]
        );
        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof \context_course) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {local_plumglot_job} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
        $ids = [];
        foreach ($DB->get_fieldset_select('local_plumglot_job', 'report', 'courseid = ?', [$context->instanceid]) as $json) {
            foreach (self::ticks($json) as $tick) {
                $ids[] = (int)$tick['by'];
            }
        }
        $userlist->add_users(array_unique(array_filter($ids)));
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }
            $jobs = [];
            foreach ($DB->get_records('local_plumglot_job', ['courseid' => $context->instanceid], 'id') as $job) {
                $ticked = array_filter(self::ticks($job->report), fn($t) => (int)$t['by'] === $userid);
                if ((int)$job->userid !== $userid && !$ticked) {
                    continue;
                }
                $jobs[] = (object)[
                    'startedbyyou' => transform::yesno((int)$job->userid === $userid),
                    'newcourse' => format_string($job->fullname),
                    'language' => $job->targetlang,
                    'status' => $job->status,
                    'aiuse' => (int)$job->userid === $userid ? (string)$job->costs : '',
                    'timecreated' => transform::datetime($job->timecreated),
                    'itemsyoutickedoff' => array_map(fn($t) => transform::datetime($t['at']), array_values($ticked)),
                ];
            }
            if ($jobs) {
                writer::with_context($context)->export_data(
                    [get_string('pluginname', 'local_plumglot')],
                    (object)['jobs' => $jobs]
                );
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if (!$context instanceof \context_course) {
            return;
        }
        foreach ($DB->get_records('local_plumglot_job', ['courseid' => $context->instanceid]) as $job) {
            self::forget($job, null);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                foreach ($DB->get_records('local_plumglot_job', ['courseid' => $context->instanceid]) as $job) {
                    self::forget($job, [$userid]);
                }
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if (!$context instanceof \context_course) {
            return;
        }
        foreach ($DB->get_records('local_plumglot_job', ['courseid' => $context->instanceid]) as $job) {
            self::forget($job, array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * Removes the link between a job and some users (or all users).
     *
     * @param \stdClass $job
     * @param int[]|null $userids null for everyone
     */
    private static function forget(\stdClass $job, ?array $userids): void {
        global $DB;
        $update = ['id' => $job->id];
        if ($userids === null || in_array((int)$job->userid, $userids, true)) {
            $update['userid'] = 0;
        }
        $report = json_decode((string)$job->report, true);
        if (!empty($report['ticks'])) {
            foreach ($report['ticks'] as $key => $tick) {
                if ($userids === null || in_array((int)$tick['by'], $userids, true)) {
                    $report['ticks'][$key]['by'] = 0;
                }
            }
            $update['report'] = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $DB->update_record('local_plumglot_job', (object)$update);
    }

    /**
     * Ticks stored in a report.
     *
     * @param string|null $json
     * @return array[] each with by and at
     */
    private static function ticks(?string $json): array {
        $report = json_decode((string)$json, true);
        return is_array($report['ticks'] ?? null) ? $report['ticks'] : [];
    }
}
