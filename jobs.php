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
 * All course translations on the site.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_plumglot\local\job;
use local_plumglot\local\ui;

admin_externalpage_setup('local_plumglot_jobs');
$download = optional_param('download', '', PARAM_ALPHA);
$jobs = $DB->get_records(job::TABLE, null, 'timecreated DESC');

// Use of the AI service per original course, in each currency the prices were set in.
$bycourse = [];
$csv = [];
foreach ($jobs as $job) {
    $c = ui::costs($job);
    $raw = $c['raw'] ?? ['requests' => 0, 'in' => null, 'out' => null, 'cost' => null, 'currency' => '', 'model' => ''];
    $coursename = $DB->get_field('course', 'fullname', ['id' => $job->courseid]);
    $coursename = $coursename ? format_string($coursename) : get_string('job_coursegone', 'local_plumglot');
    $key = $job->courseid;
    $bycourse[$key] ??= ['course' => $coursename, 'n' => 0, 'requests' => 0, 'in' => 0, 'out' => 0, 'costs' => [], 'unknown' => 0];
    $b = &$bycourse[$key];
    $b['n']++;
    $b['requests'] += $raw['requests'];
    $b['in'] += (int)$raw['in'];
    $b['out'] += (int)$raw['out'];
    if ($raw['cost'] !== null) {
        $b['costs'][$raw['currency']] = ($b['costs'][$raw['currency']] ?? 0) + $raw['cost'];
    }
    // Translations whose service sent no counts are not in the figures.
    $b['unknown'] += $raw['in'] === null ? 1 : 0;
    unset($b);
    $csv[] = [$job->id, $coursename, $job->targetlang, format_string($job->fullname), $job->status,
        date('Y-m-d H:i', $job->timecreated), $raw['requests'], $raw['in'], $raw['out'], $raw['model'],
        $raw['cost'] === null ? '' : round($raw['cost'], 4), $raw['currency']];
}
if ($download === 'csv') {
    \core\dataformat::download_data('plumglot-translations-' . date('Y-m-d'), 'csv', [
        get_string('job_id', 'local_plumglot'),
        get_string('job_course', 'local_plumglot'),
        get_string('job_language', 'local_plumglot'),
        get_string('newcourse', 'local_plumglot'),
        get_string('job_status', 'local_plumglot'),
        get_string('job_started', 'local_plumglot'),
        get_string('costs_requestsshort', 'local_plumglot'),
        get_string('costs_in', 'local_plumglot'),
        get_string('costs_out', 'local_plumglot'),
        get_string('costs_modelname', 'local_plumglot'),
        get_string('costs_cost', 'local_plumglot'),
        get_string('currency', 'local_plumglot'),
    ], $csv);
    exit;
}
$money = fn(array $costs) => implode(' + ', array_map(fn($cur) => ui::money($costs[$cur], $cur), array_keys($costs)));
$summary = [];
$total = ['requests' => 0, 'in' => 0, 'out' => 0];
$sums = [];
foreach ($bycourse as $b) {
    $has = $b['requests'] > 0;
    $summary[] = ['course' => $b['course'], 'n' => $b['n'], 'requests' => $has ? ui::number($b['requests']) : '–',
        'in' => $has ? ui::number($b['in']) : '–', 'out' => $has ? ui::number($b['out']) : '–',
        'cost' => $money($b['costs']), 'unknown' => $b['unknown'], 'has' => $has, 'sort' => $b['in'] + $b['requests']];
    foreach ($total as $k => $v) {
        $total[$k] += $b[$k];
    }
    foreach ($b['costs'] as $cur => $amount) {
        $sums[$cur] = ($sums[$cur] ?? 0) + $amount;
    }
}
// Courses with figures first, the most used on top.
usort($summary, fn($x, $y) => $y['sort'] <=> $x['sort'] ?: strcmp($x['course'], $y['course']));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('alljobs', 'local_plumglot'));
echo $OUTPUT->render_from_template('local_plumglot/costsummary', [
    'courses' => $summary,
    'hascourses' => (bool)array_filter($bycourse, fn($b) => $b['requests'] > 0),
    'total' => ['requests' => ui::number($total['requests']), 'in' => ui::number($total['in']), 'out' => ui::number($total['out']),
        'cost' => $money($sums)],
    'csvurl' => (new moodle_url('/local/plumglot/jobs.php', ['download' => 'csv']))->out(false),
    'hasprices' => (bool)job::prices(),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'local_plumglot']))->out(false),
]);
echo $OUTPUT->render_from_template('local_plumglot/joblist', ['jobs' => ui::job_rows(array_slice($jobs, 0, 200), true),
    'withcourse' => true, 'hasjobs' => !empty($jobs)]);
echo $OUTPUT->footer();
