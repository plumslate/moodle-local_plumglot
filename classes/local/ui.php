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

namespace local_plumglot\local;

/**
 * Data for the plugin's pages.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui {
    /** Steps of the progress bar, with the job statuses that belong to them. */
    const STEPS = [
        'copy' => ['queued', 'copying'],
        'extract' => ['extracting'],
        'translate' => ['estimate', 'translating'],
        'review' => ['review'],
        'build' => ['building'],
        'finish' => ['done'],
    ];

    /**
     * What the course contains, for the start page.
     *
     * @param \stdClass $course
     * @return array
     */
    public static function course_summary(\stdClass $course): array {
        global $DB;
        $modinfo = get_fast_modinfo($course);
        $activities = 0;
        $h5p = 0;
        $contextids = [\context_course::instance($course->id)->id];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress) {
                continue;
            }
            $activities++;
            $contextids[] = $cm->context->id;
            if (in_array($cm->modname, ['h5pactivity', 'hvp'])) {
                $h5p++;
            }
        }
        $sections = 0;
        foreach ($modinfo->get_section_info_all() as $s) {
            if ($s->section > 0 && $s->component === null) {
                $sections++;
            }
        }
        [$in, $params] = $DB->get_in_or_equal($contextids);
        $questions = $DB->count_records_sql("SELECT COUNT(DISTINCT e.id) FROM {question_bank_entries} e
            JOIN {question_categories} qc ON qc.id = e.questioncategoryid WHERE qc.contextid $in", $params);
        $h5p += $DB->count_records_select(
            'contentbank_content',
            "contextid = ? AND contenttype = 'contenttype_h5p'",
            [$contextids[0]]
        );
        $blocks = $DB->count_records('block_instances', ['blockname' => 'html', 'parentcontextid' => $contextids[0]]);
        $items = [];
        foreach (
            ['sections' => $sections, 'activities' => $activities, 'questions' => $questions, 'h5p' => $h5p,
                'blocks' => $blocks] as $key => $n
        ) {
            if ($n) {
                $items[] = ['key' => $key, 'count' => $n, 'label' => get_string("count_$key", 'local_plumglot')];
            }
        }
        return $items;
    }

    /**
     * Everything the progress page and its JavaScript need.
     *
     * @param \stdClass $job
     * @return array
     */
    public static function job_state(\stdClass $job): array {
        global $DB;
        $job = clone $job;
        $current = null;
        foreach (self::STEPS as $step => $statuses) {
            if (in_array($job->status, $statuses)) {
                $current = $step;
            }
        }
        if ($job->status === 'failed') {
            if (!$job->backupid) {
                $current = 'copy';
            } else if (!$job->total) {
                $current = 'extract';
            } else if ($DB->record_exists(job::STRTABLE, ['jobid' => $job->id, 'status' => 'new'])) {
                $current = 'translate';
            } else {
                $current = 'build';
            }
        }
        $names = array_keys(self::STEPS);
        if (!$job->review) {
            $names = array_values(array_diff($names, ['review']));
        }
        $currentindex = array_search($current, $names);
        $left = $job->status === 'done' ? (report::summary($job)['left'] ?? 0) : 0;
        $steps = [];
        foreach ($names as $i => $step) {
            // The course exists, but the last step is only done when nothing is left on the to-do list.
            $alldone = $job->status === 'done' && !$left;
            $steps[] = [
                'name' => get_string("step_$step", 'local_plumglot'),
                'number' => $i + 1,
                'done' => $alldone || $i < $currentindex,
                'current' => !$alldone && $i === $currentindex && $job->status !== 'failed',
                'failed' => $job->status === 'failed' && $i === $currentindex,
            ];
        }
        $percent = match ($job->status) {
            'queued' => 2, 'copying' => 8, 'extracting' => 15, 'estimate' => 15,
            'translating' => 15 + (int)round(75 * ($job->total ? $job->done / $job->total : 0)),
            'review' => 90, 'building' => 95, 'done' => 100, default => 0,
        };
        $running = !in_array($job->status, ['review', 'done', 'failed', 'estimate']);
        $task = $running ? self::task_info($job) : null;
        $hint = null;
        if ($task && $task['stuck']) {
            // The background task died for good (for example the process ran out of memory): let the user retry.
            $job->status = 'failed';
            $job->errormsg = $task['error'] ?: get_string('task_gone', 'local_plumglot');
            $running = false;
            foreach ($steps as &$s) {
                if ($s['current']) {
                    $s['current'] = false;
                    $s['failed'] = true;
                }
            }
            unset($s);
        } else if ($task) {
            $hint = $task['hint'];
        }
        $idle = $running && job::idle((int)$job->id);
        if ($running && !$idle) {
            // A worker (this or another open page, or cron) is on it right now.
            $hint = null;
        }
        $message = self::status_text($job);
        if ($running && $job->status === 'translating' && $job->retryat) {
            $wait = $job->retryat - time();
            $message = $wait > 0 ? get_string('status_retrying', 'local_plumglot', $wait)
                : get_string('status_retryingnow', 'local_plumglot');
        } else if ($job->status === 'failed') {
            $message = get_string("failed_$current", 'local_plumglot');
        }
        return [
            'id' => $job->id,
            'status' => $job->status,
            'message' => $message,
            'percent' => $percent,
            'steps' => $steps,
            'running' => $running,
            'hint' => $hint,
            'idle' => $idle,
            'stuck' => !empty($task['stuck']),
            'waiting' => $running && $job->status === 'translating' && $job->retryat > 0,
            'canreview' => job::can_review($job),
            'isreview' => $job->status === 'review',
            'left' => $left,
            'hasleft' => $left > 0,
            'oneleft' => $left === 1,
            'isestimate' => $job->status === 'estimate',
            'isdone' => $job->status === 'done',
            'isfailed' => $job->status === 'failed',
            'error' => $job->errormsg,
        ];
    }

    /**
     * The status of a job in words.
     *
     * @param \stdClass $job
     * @return string
     */
    private static function status_text(\stdClass $job): string {
        if ($job->status !== 'translating') {
            return get_string('status_' . $job->status, 'local_plumglot');
        }
        // Texts that only label the backup are left out, here as everywhere else.
        $counts = job::counts((int)$job->id);
        $total = $counts['ok'] + $counts['check'] + $counts['failed'] + $counts['edited'] + $counts['new'];
        return get_string('status_translating', 'local_plumglot', ['done' => $total - $counts['new'], 'total' => $total]);
    }

    /**
     * What the "Create the course" or "Update the course" button needs.
     *
     * @param \stdClass $job
     * @param int $changed texts that differ from the ones in the translated course
     * @return array
     */
    public static function build_button(\stdClass $job, int $changed): array {
        global $DB;
        $update = $job->newcourseid && $DB->record_exists('course', ['id' => $job->newcourseid]);
        return [
            'jobid' => $job->id,
            'isupdate' => $update,
            'hidden' => $update && !$changed,
            'label' => !$update ? get_string('createcourse', 'local_plumglot') : self::update_label($changed),
        ];
    }

    /**
     * What an update of the translated course does to it, for the dialogue that asks first.
     *
     * @param \stdClass $job
     * @return array html, deletedata (whether learner data would be deleted)
     */
    public static function update_confirm(\stdClass $job): array {
        $p = fn(string $html, string $class = '') => \html_writer::tag('p', $html, ['class' => $class]);
        $report = json_decode((string)$job->report, true) ?: [];
        $done = count(array_filter($report['ticks'] ?? [], fn($t) => empty($t['skip'])));
        $lost = get_string('updatecourse_lost' . ($done ? ($done === 1 ? '_done1' : '_done') : ''), 'local_plumglot', $done);
        $html = $p(get_string('updatecourse_confirm', 'local_plumglot', format_string($job->fullname)))
            . $p(\html_writer::tag('strong', $lost) . ($done ? ' ' . get_string('updatecourse_todoagain', 'local_plumglot') : ''));
        // Updating deletes what learners did, so the dialogue says exactly what that is.
        $learnerdata = job::learner_data($job);
        if ($learnerdata) {
            $html .= $p(get_string('updatecourse_learnerdata', 'local_plumglot'), 'mb-1')
                . \html_writer::alist(array_map('s', $learnerdata))
                . $p(get_string('updatecourse_learnerdata_help', 'local_plumglot'), 'mb-0');
        } else {
            $html .= $p(get_string('updatecourse_stay', 'local_plumglot'), 'mb-0');
        }
        return ['html' => $html, 'deletedata' => (bool)$learnerdata];
    }

    /**
     * "Update the course (3 changes)".
     *
     * @param int $changed
     * @return string
     */
    public static function update_label(int $changed): string {
        return get_string($changed === 1 ? 'updatecourse1' : 'updatecourse', 'local_plumglot', $changed);
    }

    /**
     * Rows for a list of jobs.
     *
     * @param array $jobs
     * @param bool $withcourse
     * @return array
     */
    public static function job_rows(array $jobs, bool $withcourse = false): array {
        global $DB;
        $rows = [];
        foreach ($jobs as $job) {
            $user = $DB->get_record('user', ['id' => $job->userid]);
            $badge = match ($job->status) {
                'done' => 'success', 'failed' => 'danger', 'review', 'estimate' => 'warning', default => 'info',
            };
            $costs = self::costs($job);
            $rows[] = [
                'tokens' => $costs['hasusage'] && $costs['usage']['in'] !== null
                    ? $costs['usage']['in'] . ' / ' . $costs['usage']['out'] : '',
                'cost' => $costs['hasusage'] ? (string)$costs['usage']['cost'] : '',
                'id' => $job->id,
                'course' => $withcourse ? format_string($DB->get_field('course', 'fullname', ['id' => $job->courseid])) : '',
                'language' => job::language_name($job->targetlang),
                'name' => format_string($job->fullname),
                'status' => $job->status === 'review' && !$job->newcourseid
                    ? get_string('job_notcreated', 'local_plumglot') : self::status_text($job),
                'badge' => $badge,
                'by' => $user ? fullname($user) : '',
                'started' => userdate($job->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'url' => (new \moodle_url('/local/plumglot/job.php', ['id' => $job->id]))->out(false),
                'newcourseurl' => $job->newcourseid
                    ? (new \moodle_url('/course/view.php', ['id' => $job->newcourseid]))->out(false) : null,
            ];
        }
        return $rows;
    }

    /**
     * What Moodle's task queue says about this job's background task.
     *
     * @param \stdClass $job
     * @return array|null hint (string|null), stuck (bool), error (string|null); null when nothing is known
     */
    public static function task_info(\stdClass $job): ?array {
        global $DB;
        $classname = '\\' . \local_plumglot\task\run_job::class;
        $tasks = $DB->get_records_select(
            'task_adhoc',
            'classname = ? AND ' . $DB->sql_like('customdata', '?'),
            [$classname, '%"jobid":' . (int)$job->id . '}%'],
            'id DESC'
        );
        $error = self::last_task_error($job);
        if (!$tasks) {
            // A job record changes status inside the task, so a moment without a queued task is normal right after a step.
            $stuck = time() - $job->timemodified > 300;
            return ['hint' => null, 'stuck' => $stuck, 'error' => $error];
        }
        $task = reset($tasks);
        $fmt = get_string('strftimedatetimeshort', 'langconfig');
        if (!empty($task->timestarted)) {
            return ['hint' => get_string('task_running', 'local_plumglot', userdate($task->timestarted, $fmt)),
                'stuck' => false, 'error' => null];
        }
        if (isset($task->attemptsavailable) && (int)$task->attemptsavailable === 0) {
            return ['hint' => null, 'stuck' => true, 'error' => $error];
        }
        if (!empty($task->faildelay)) {
            $a = (object)['time' => userdate($task->nextruntime, $fmt), 'error' => $error ?: '-'];
            return ['hint' => get_string('task_retrying', 'local_plumglot', $a), 'stuck' => false, 'error' => $error];
        }
        if ($task->nextruntime < time() - 120) {
            return ['hint' => get_string('task_waiting', 'local_plumglot', userdate($task->timecreated, $fmt)),
                'stuck' => false, 'error' => null];
        }
        return ['hint' => null, 'stuck' => false, 'error' => null];
    }

    /**
     * The end of the output of the last failed run of this plugin's task, if Moodle logged one.
     *
     * @param \stdClass $job
     * @return string|null
     */
    private static function last_task_error(\stdClass $job): ?string {
        global $DB;
        $classname = \local_plumglot\task\run_job::class;
        $logs = $DB->get_records_select(
            'task_log',
            'classname IN (?, ?) AND result = 1 AND timestart >= ?',
            [$classname, '\\' . $classname, $job->timecreated],
            'timestart DESC',
            'id, output',
            0,
            1
        );
        if (!$log = reset($logs)) {
            return null;
        }
        $lines = array_filter(
            array_map('trim', explode("\n", $log->output)),
            fn($l) => $l !== '' && !str_starts_with($l, '... ') && !str_starts_with($l, 'Execute adhoc task')
        );
        return \core_text::substr(implode("\n", array_slice($lines, -6)), -800) ?: null;
    }

    /**
     * Renders stored HTML for the review page.
     *
     * Images that point into the backup (@@PLUGINFILE@@) cannot be shown here, so they become a small label with their alt text.
     *
     * @param string $html
     * @param \context $context
     * @return string
     */
    public static function preview(string $html, \context $context): string {
        $html = preg_replace_callback('~<img\b[^>]*\bsrc="@@PLUGINFILE@@[^"]*"[^>]*>~i', function ($m) {
            $alt = preg_match('~\balt="([^"]*)"~i', $m[0], $a) ? $a[1] : '';
            return '<span class="ct-img">' . get_string('image', 'local_plumglot') . ($alt !== '' ? ': ' . $alt : '') . '</span>';
        }, $html);
        // Media of the course are named, not loaded: their addresses only work once the course is restored.
        $html = preg_replace_callback('~<(video|audio)\b.*?</\1>~is', function ($m) {
            if (!str_contains($m[0], '@@PLUGINFILE@@')) {
                return $m[0];
            }
            $name = preg_match('~@@PLUGINFILE@@/([^"\'?#]+)~', $m[0], $f) ? rawurldecode(basename($f[1])) : '';
            $label = get_string('media', 'local_plumglot') . ($name !== '' ? ': ' . s($name) : '');
            return '<span class="ct-img">' . $label . '</span>';
        }, $html);
        $html = preg_replace('~\b(src|poster|data)="@@PLUGINFILE@@[^"]*"~i', '$1=""', $html);
        return format_text($html, FORMAT_HTML, ['context' => $context, 'filter' => false]);
    }

    /**
     * A whole number with the language's thousands separator.
     *
     * @param float|int $n
     * @return string
     */
    public static function number($n): string {
        return number_format((float)$n, 0, get_string('decsep', 'langconfig'), get_string('thousandssep', 'langconfig'));
    }

    /**
     * An amount of money.
     *
     * @param float $amount
     * @param string $currency
     * @return string
     */
    public static function money(float $amount, string $currency): string {
        if ($amount > 0 && $amount < 0.01) {
            return get_string('costs_lessthan', 'local_plumglot', format_float(0.01, 2) . ' ' . $currency);
        }
        return format_float($amount, $amount < 100 ? 2 : 0) . ' ' . $currency;
    }

    /**
     * A range of money, such as "0.01 USD – 0.03 USD", in the shortest way that is true.
     *
     * @param float $low
     * @param float $high
     * @param string $currency
     * @return string
     */
    private static function money_range(float $low, float $high, string $currency): string {
        $from = self::money($low, $currency);
        $to = self::money($high, $currency);
        if ($from === $to) {
            return $to;
        }
        return $low < 0.01 ? get_string('costs_upto', 'local_plumglot', $to) : "$from – $to";
    }

    /**
     * Estimate and use of a translation, for the progress page and the list of translations.
     *
     * Tokens are counted by the AI service; the estimate assumes 2.5 to 4 characters a token.
     *
     * @param \stdClass $job
     * @return array
     */
    public static function costs(\stdClass $job): array {
        $c = json_decode((string)($job->costs ?? ''), true) ?: [];
        $prices = $c['prices'] ?? null;
        $cost = fn($in, $out) => $prices ? ($in * $prices['in'] + $out * $prices['out']) / 1000000 : null;
        $out = ['hasprices' => (bool)$prices, 'cansetprices' => !$prices && is_siteadmin(),
            'hasestimate' => false, 'hasusage' => false];
        if (!empty($c['est']['requests'])) {
            $e = $c['est'];
            $inlow = ($e['chars'] + $e['prompt']) / 4;
            $inhigh = ($e['chars'] + $e['prompt']) / 2.5 * 1.1;
            $outlow = $e['chars'] / 4;
            $outhigh = $e['chars'] / 2.5 * 1.4;
            $out = [
                'hasestimate' => true,
                'est' => [
                    'texts' => self::number($e['texts']), 'words' => self::number($e['words']),
                    'requests' => self::number($e['requests']),
                    'inrange' => self::number(round($inlow, -2)) . ' – ' . self::number(round($inhigh, -2)),
                    'outrange' => self::number(round($outlow, -2)) . ' – ' . self::number(round($outhigh, -2)),
                    'summary' => get_string('estimate_summary', 'local_plumglot', ['texts' => self::number($e['texts']),
                        'words' => self::number($e['words'])]),
                    'cost' => $prices
                        ? self::money_range($cost($inlow, $outlow), $cost($inhigh, $outhigh), $prices['currency']) : null,
                ],
                'estinhigh' => $inhigh, 'estouthigh' => $outhigh,
            ] + $out;
        }
        if (!empty($c['requests'])) {
            $reported = $c['requests'] - ($c['unreported'] ?? 0);
            $models = array_keys($c['models'] ?? []);
            $amount = $reported ? $cost($c['in'] ?? 0, $c['out'] ?? 0) : null;
            $out = [
                'hasusage' => true,
                'usage' => [
                    'requests' => self::number($c['requests']),
                    'in' => $reported ? self::number($c['in'] ?? 0) : null,
                    'out' => $reported ? self::number($c['out'] ?? 0) : null,
                    'unreported' => $c['unreported'] ?? 0,
                    'model' => $models ? implode(', ', $models) : null,
                    'cost' => $amount !== null ? self::money($amount, $prices['currency']) : null,
                ],
                'raw' => ['requests' => $c['requests'], 'in' => $reported ? ($c['in'] ?? 0) : null,
                    'out' => $reported ? ($c['out'] ?? 0) : null, 'cost' => $amount,
                    'currency' => $prices['currency'] ?? '', 'model' => implode(', ', $models)],
            ] + $out;
        }
        return $out;
    }
}
