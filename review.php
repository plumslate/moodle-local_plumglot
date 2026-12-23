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
 * Review and edit the translations before the course is created.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_plumglot\local\checker;
use local_plumglot\local\h5p_labels;
use local_plumglot\local\job;
use local_plumglot\local\report;
use local_plumglot\local\ui;

$id = required_param('id', PARAM_INT);
$job = $DB->get_record(job::TABLE, ['id' => $id], '*', MUST_EXIST);
[$course, $context] = job::access($job);
require_login($course);
require_capability('local/plumglot:translate', $context);

$url = new moodle_url('/local/plumglot/review.php', ['id' => $job->id]);
if (!job::can_review($job)) {
    redirect(new moodle_url('/local/plumglot/job.php', ['id' => $job->id]));
}
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('reviewtitle', 'local_plumglot'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->add_body_class('local-plumglot');
$PAGE->navbar->add(
    get_string('translatecourse', 'local_plumglot'),
    new moodle_url('/local/plumglot/index.php', ['courseid' => $course->id])
);
$PAGE->navbar->add(job::language_name($job->targetlang), new moodle_url('/local/plumglot/job.php', ['id' => $job->id]));
$PAGE->navbar->add(get_string('reviewtitle', 'local_plumglot'));

$rows = $DB->get_records_select(job::STRTABLE, "jobid = ? AND (hint IS NULL OR hint <> 'restore')", [$job->id], 'sortorder');
$areas = [];
$riselabels = get_string('rise_labels', 'local_plumglot');
$allareas = array_unique(array_column($rows, 'area'));
foreach ($rows as $r) {
    $key = report::place($r->area, $allareas);
    if (!isset($areas[$key])) {
        $areas[$key] = ['area' => $key, 'items' => [], 'uiitems' => [], 'checkcount' => 0, 'uicheck' => 0,
            'experimental' => false];
    }
    $needscheck = in_array($r->status, ['check', 'failed']);
    $areas[$key]['experimental'] = $areas[$key]['experimental'] || $r->hint === 'rise';
    $areas[$key]['checkcount'] += $needscheck ? 1 : 0;
    $plain = $r->format === 'html';
    // H5P content and Rise packages: texts of buttons come last, folded, and places have names people understand.
    [$label, $isui] = str_starts_with((string)$r->hint, 'h5p') ? h5p_labels::get($r->field)
        : [$r->field, $r->hint === 'rise' && $r->field === $riselabels];
    $areas[$key]['uicheck'] += $needscheck && $isui ? 1 : 0;
    $areas[$key][$isui ? 'uiitems' : 'items'][] = [
        'id' => $r->id,
        'field' => $label,
        'source' => $r->source,
        'sourcehtml' => $plain ? ui::preview($r->source, $context) : s($r->source),
        'ishtml' => $r->format === 'html',
        'target' => (string)$r->target,
        'targethtml' => $plain ? ui::preview((string)$r->target, $context) : '',
        'status' => $r->status,
        'needscheck' => $needscheck,
        'edited' => $r->status === 'edited',
        'max' => checker::max_length($r->skey),
        'toolong' => $toolong = checker::too_long($r),
        'canmark' => $needscheck && !$toolong,
        'notes' => $r->notes ? explode("\n", $r->notes) : [],
        'rows' => max(2, min(12, (int)ceil(core_text::strlen((string)$r->target) / 70) + substr_count((string)$r->target, "\n"))),
    ];
}
$counts = job::counts($job->id);
// Whether someone has checked texts already; a name typed on the start page does not count.
$checked = array_filter($rows, fn($r) => $r->status === 'edited' && !preg_match('~^course/course\.xml::.*name$~', $r->skey));
$PAGE->requires->js_call_amd('local_plumglot/review', 'init', [$job->id]);
$PAGE->requires->js_call_amd('local_plumglot/build', 'init');

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_plumglot/review', [
    'title' => get_string('reviewtitle', 'local_plumglot'),
    'subtitle' => format_string($course->fullname) . ' → ' . job::language_name($job->targetlang),
    'areas' => array_values(array_map(fn($a) => $a + ['hascheck' => $a['checkcount'] > 0,
        'n' => count($a['items']) + count($a['uiitems']),
        'one' => count($a['items']) + count($a['uiitems']) === 1,
        'hasui' => (bool)$a['uiitems'], 'nui' => count($a['uiitems']), 'oneui' => count($a['uiitems']) === 1,
        'uiopen' => $a['uicheck'] > 0 || !$a['items'],
        'collapsed' => $a['checkcount'] == 0, 'uid' => 'ct-area-' . md5($a['area'])], $areas)),
    'check' => $counts['check'] + $counts['failed'],
    'haschecked' => (bool)$checked,
    'language' => job::language_name($job->targetlang),
    'jobid' => $job->id,
    'overviewurl' => (new moodle_url('/local/plumglot/job.php', ['id' => $job->id]))->out(false),
    'build' => ui::build_button($job, $counts['changed']),
    'failed' => $counts['failed'], 'onefailed' => $counts['failed'] === 1,
    'retryfailedurl' => (new moodle_url('/local/plumglot/job.php', ['id' => $job->id, 'action' => 'retryfailed',
        'sesskey' => sesskey()]))->out(false),
]);
echo $OUTPUT->footer();
