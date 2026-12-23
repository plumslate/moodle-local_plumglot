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

/**
 * Navigation hooks.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds "Translate course" to the course's More menu.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 */
function local_plumglot_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context) {
    global $DB;
    if ($course->id == SITEID) {
        return;
    }
    $job = false;
    // In a translated course: its translation report.
    if (has_any_capability(['local/plumglot:translate', 'local/plumglot:viewreport'], $context)) {
        $jobs = $DB->get_records('local_plumglot_job', ['newcourseid' => $course->id], 'id DESC', 'id', 0, 1);
        if ($job = reset($jobs)) {
            $navigation->add(
                get_string('report_nav', 'local_plumglot'),
                new moodle_url('/local/plumglot/job.php', ['id' => $job->id]),
                navigation_node::TYPE_SETTING,
                null,
                'local_plumglot_report',
                new pix_icon('i/report', '')
            );
        }
    }
    if (!has_capability('local/plumglot:translate', $context)) {
        return;
    }
    $url = new moodle_url('/local/plumglot/index.php', ['courseid' => $course->id]);
    $navigation->add(
        get_string($job ? 'translateother' : 'translatecourse', 'local_plumglot'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'local_plumglot',
        new pix_icon('i/language', '')
    );
}
