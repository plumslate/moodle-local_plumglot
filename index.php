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
 * Start page: translate this course.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_plumglot\local\job;
use local_plumglot\local\ui;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/plumglot:translate', $context);
require_capability('moodle/backup:backupcourse', $context);

$url = new moodle_url('/local/plumglot/index.php', ['courseid' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('translatecourse', 'local_plumglot') . ': ' . format_string($course->fullname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->add_body_class('local-plumglot');

$unavailable = (bool)local_plumglot\engine\base::make()->unavailable();
$form = new local_plumglot\form\start_form($url, ['course' => $course]);
if ($form->is_cancelled()) {
    redirect(new moodle_url('/course/view.php', ['id' => $course->id]));
}
if (!$unavailable && ($data = $form->get_data())) {
    $data->shortname = trim($data->shortname);
    $data->review = get_config('local_plumglot', 'defaultreview') === '0' ? 0 : 1;
    $job = job::create($data, $course->id);
    redirect(new moodle_url('/local/plumglot/job.php', ['id' => $job->id]));
}

// Short names already taken that start like this course's, so the suggestion can avoid them.
$taken = $DB->get_fieldset_select(
    'course',
    'shortname',
    $DB->sql_like('shortname', ':p', false),
    ['p' => $DB->sql_like_escape($course->shortname) . '%']
);
if (!$unavailable) {
    $PAGE->requires->js_call_amd('local_plumglot/start', 'init');
}

$jobs = $DB->get_records(job::TABLE, ['courseid' => $course->id], 'timecreated DESC', '*', 0, 10);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_plumglot/start', [
    'intro' => get_string('intro', 'local_plumglot'),
    'form' => $unavailable ? '' : $form->render(),
    'takenjson' => json_encode(array_values($taken)),
    'summary' => ui::course_summary($course),
    'jobs' => ui::job_rows($jobs),
    'hasjobs' => !empty($jobs),
    'testmode' => get_config('local_plumglot', 'engine') === 'test',
    'unavailable' => $unavailable,
    // Only site administrators can open the page where AI services are set up.
    'setupurl' => has_capability('moodle/site:config', context_system::instance())
        ? (new moodle_url('/admin/settings.php', ['section' => 'aiprovider']))->out(false) : null,
]);
echo $OUTPUT->footer();
