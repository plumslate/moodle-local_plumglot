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
 * Progress of one translation.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_plumglot\local\job;
use local_plumglot\local\ui;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$job = $DB->get_record(job::TABLE, ['id' => $id], '*', MUST_EXIST);
[$course, $context] = job::access($job, ['local/plumglot:translate', 'local/plumglot:viewreport']);
require_login($course);
$canmanage = has_capability('local/plumglot:translate', $context);
if (!$canmanage) {
    require_capability('local/plumglot:viewreport', $context);
    $action = $action === 'show' ? $action : '';
}

$url = new moodle_url('/local/plumglot/job.php', ['id' => $job->id]);
if ($action === 'retry' && confirm_sesskey() && ($job->status === 'failed' || ui::job_state($job)['stuck'])) {
    if (!job::may_update($job)) {
        redirect($url, get_string('error_updatenotallowed', 'local_plumglot'), null, \core\output\notification::NOTIFY_ERROR);
    }
    job::retry($job);
    redirect($url);
}
if ($action === 'retryfailed' && confirm_sesskey() && job::can_review($job)) {
    job::retry_failed($job);
    redirect($url);
}
if ($action === 'start' && confirm_sesskey()) {
    job::start_translating($job);
    redirect($url);
}
if ($action === 'delete' && confirm_sesskey()) {
    job::delete($job);
    redirect(
        new moodle_url('/local/plumglot/index.php', ['courseid' => $course->id]),
        get_string('estimate_cancelled', 'local_plumglot'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}
if ($action === 'show' && confirm_sesskey() && $job->newcourseid) {
    // Making the finished course visible is the last step of a translation.
    require_capability('moodle/course:visibility', context_course::instance($job->newcourseid));
    require_once($CFG->dirroot . '/course/lib.php');
    course_change_visibility($job->newcourseid);
    redirect($url, get_string('showcourse_done', 'local_plumglot'), null, \core\output\notification::NOTIFY_SUCCESS);
}
$working = !in_array($job->status, ['review', 'done', 'failed']);
$title = $working ? get_string('progresstitle', 'local_plumglot', (object)[
    'course' => format_string($course->fullname),
    'language' => job::language_name($job->targetlang),
]) : format_string($job->fullname);

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->add_body_class('local-plumglot');
$PAGE->navbar->add(
    get_string('translatecourse', 'local_plumglot'),
    new moodle_url('/local/plumglot/index.php', ['courseid' => $course->id])
);
$PAGE->navbar->add(job::language_name($job->targetlang));

$state = ui::job_state($job);
$counts = job::counts($job->id);
$newcourse = $job->newcourseid ? $DB->get_record('course', ['id' => $job->newcourseid], 'id, visible') : false;
$tocheck = $counts['check'] + $counts['failed'];
$report = \local_plumglot\local\report::context($job);
$keptleft = $report['keptleft'] ?? 0;
$PAGE->requires->js_call_amd('local_plumglot/progress', 'init', [$job->id, $state['running']]);
$PAGE->requires->js_call_amd('local_plumglot/report', 'init');
$PAGE->requires->js_call_amd('local_plumglot/build', 'init');

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_plumglot/progress', $state + [
    'title' => $title,
    'original' => $working ? null : format_string($course->fullname),
    'language' => job::language_name($job->targetlang),
    'sesskey' => sesskey(),
    'reviewurl' => (new moodle_url('/local/plumglot/review.php', ['id' => $job->id]))->out(false),
    'newcourseurl' => $job->newcourseid ? (new moodle_url('/course/view.php', ['id' => $job->newcourseid]))->out(false) : '',
    'retryurl' => (new moodle_url($url, ['action' => 'retry', 'sesskey' => sesskey()]))->out(false),
    'courseurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    'build' => ui::build_button($job, $counts['changed']),
    'changed' => $counts['changed'], 'onechanged' => $counts['changed'] === 1,
    'check' => $tocheck, 'manycheck' => $tocheck > 1, 'onecheck' => $tocheck === 1,
    'testmode' => get_config('local_plumglot', 'engine') === 'test',
    'report' => $report,
    'keptleft' => $keptleft, 'manykept' => $keptleft > 1, 'onekept' => $keptleft === 1,
    'canmanage' => $canmanage,
    'isupdate' => (bool)$newcourse,
    'coursevisible' => $newcourse && $newcourse->visible,
    'showurl' => $newcourse && has_capability('moodle/course:visibility', context_course::instance($newcourse->id))
        ? (new moodle_url($url, ['action' => 'show', 'sesskey' => sesskey()]))->out(false) : null,
    'showconfirm' => get_string('showcourse_confirm', 'local_plumglot', format_string($job->fullname)),
    // Costs are for the people who start translations, not for those who only see the report.
    'costs' => $canmanage ? ui::costs($job) : null,
    'starturl' => (new moodle_url($url, ['action' => 'start']))->out(false),
    'cancelurl' => (new moodle_url($url, ['action' => 'delete']))->out(false),
]);
echo $OUTPUT->footer();
