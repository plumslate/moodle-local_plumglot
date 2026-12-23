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
 * Small JSON endpoint for the progress and review pages.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require(__DIR__ . '/../../config.php');

use local_plumglot\local\checker;
use local_plumglot\local\job;
use local_plumglot\local\ui;

$action = required_param('action', PARAM_ALPHA);
$jobid = required_param('jobid', PARAM_INT);
$job = $DB->get_record(job::TABLE, ['id' => $jobid], '*', MUST_EXIST);
[$course, $context] = job::access($job, ['local/plumglot:translate', 'local/plumglot:viewreport']);
require_login($course, false, null, false, true);
if ($action !== 'tick') {
    require_capability('local/plumglot:translate', $context);
} else {
    if (!has_any_capability(['local/plumglot:translate', 'local/plumglot:viewreport'], $context)) {
        throw new required_capability_exception($context, 'local/plumglot:viewreport', 'nopermissions', '');
    }
}
header('Content-Type: application/json; charset=utf-8');

if ($action === 'status') {
    echo json_encode(ui::job_state($job));
    exit;
}

require_sesskey();
if ($action === 'run') {
    // The open progress page does the work itself, so it does not have to wait for cron.
    // If the page is closed, the request carries on; if it is cut off, the queued task picks the job up.
    \core\session\manager::write_close();
    ignore_user_abort(true);
    core_php_time_limit::raise();
    raise_memory_limit(MEMORY_HUGE);
    register_shutdown_function(function () use ($job) {
        global $DB;
        // A fatal error (such as running out of memory) skips the job's own error handling: record it.
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
            $status = $DB->get_field(job::TABLE, 'status', ['id' => $job->id]);
            if (!in_array($status, ['review', 'done', 'failed'])) {
                $DB->update_record(job::TABLE, (object)['id' => $job->id, 'status' => 'failed',
                    'errormsg' => $error['message'], 'timemodified' => time()]);
            }
        }
    });
    job::run($job->id, true);
    $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
    if (in_array($job->status, ['review', 'done', 'failed', 'estimate'])) {
        // Nothing left for cron to do.
        $DB->delete_records_select(
            'task_adhoc',
            'classname = ? AND timestarted IS NULL AND ' . $DB->sql_like('customdata', '?'),
            ['\\' . \local_plumglot\task\run_job::class, '%"jobid":' . (int)$job->id . '}%']
        );
    }
    echo json_encode(ui::job_state($job));
    exit;
}

if (in_array($action, ['save', 'markok', 'revert', 'undo', 'again'])) {
    if (!job::can_review($job)) {
        throw new moodle_exception('invalidaction');
    }
    // Several texts with the same problem can be marked as good at once.
    $ids = array_filter(array_map('intval', explode(',', required_param('strid', PARAM_SEQUENCE))));
    if ($action === 'markok' && count($ids) > 1) {
        [$insql, $params] = $DB->get_in_or_equal($ids);
        // A name that is too long has to be shortened: it cannot be kept.
        foreach ($DB->get_records_select(job::STRTABLE, "jobid = ? AND id $insql", array_merge([$job->id], $params)) as $row) {
            if (checker::too_long($row)) {
                throw new moodle_exception('invalidaction');
            }
        }
        $DB->execute(
            "UPDATE {" . job::STRTABLE . "} SET status = 'edited', notes = NULL WHERE jobid = ? AND id $insql",
            array_merge([$job->id], $params)
        );
        $counts = job::counts($job->id);
        echo json_encode(['counts' => $counts, 'updatelabel' => ui::update_label($counts['changed'])]);
        exit;
    }
    $str = $DB->get_record(job::STRTABLE, ['id' => reset($ids), 'jobid' => $job->id], '*', MUST_EXIST);
    $max = checker::max_length($str->skey);
    $before = clone $str;
    if ($action === 'again') {
        try {
            $str = job::translate_again($job, $str);
        } catch (moodle_exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
            exit;
        }
    } else if ($action === 'undo') {
        // Back to what the text was before the last action on it.
        $str->target = required_param('target', PARAM_RAW);
        $status = required_param('status', PARAM_ALPHA);
        $str->status = in_array($status, ['ok', 'check', 'failed', 'edited']) ? $status : 'check';
        $problems = checker::check($str->source, (string)$str->target, (string)$str->hint, $max);
        $str->notes = $problems && $str->status !== 'ok' ? implode("\n", $problems) : null;
    } else if ($action === 'save') {
        $str->target = required_param('target', PARAM_RAW);
        $problems = checker::check($str->source, $str->target, (string)$str->hint, $max);
        $str->status = checker::too_long($str) ? 'check' : 'edited';
        $str->notes = $problems ? implode("\n", $problems) : null;
    } else if ($action === 'markok') {
        $str->status = 'edited';
        $str->notes = null;
        if (checker::too_long($str)) {
            $str->status = 'check';
            $str->notes = implode("\n", checker::check($str->source, (string)$str->target, (string)$str->hint, $max));
        }
    }
    if ($action !== 'again') {
        $str->coursehash = job::course_hash($job, $before, $str->target);
        $DB->update_record(job::STRTABLE, $str);
        job::sync_name($job);
    }
    $preview = $str->format === 'html' ? ui::preview((string)$str->target, $context) : '';
    echo json_encode(['status' => $str->status, 'target' => (string)$str->target,
        'notes' => $str->notes ? explode("\n", $str->notes) : [], 'preview' => $preview,
        'toolong' => checker::too_long($str),
        'counts' => $counts = job::counts($job->id), 'updatelabel' => ui::update_label($counts['changed'])]);
    exit;
}
if ($action === 'tick') {
    // One key, or several separated by commas (when all pictures of a group are ticked at once).
    $keys = array_filter(explode(',', required_param('key', PARAM_TEXT)), fn($k) => preg_match('~^\w+$~', $k));
    job::tick(
        $job,
        array_values($keys),
        (bool)required_param('done', PARAM_BOOL),
        (bool)optional_param('ignored', false, PARAM_BOOL)
    );
    echo json_encode(['ok' => true]);
    exit;
}
if ($action === 'confirm') {
    // Asked for when the dialogue opens, so that it is right after changes on the same page.
    echo json_encode(ui::update_confirm($job));
    exit;
}
if ($action === 'build') {
    if (job::learner_data($job) && !optional_param('deletedata', false, PARAM_BOOL)) {
        \core\notification::error(get_string('updatecourse_learnerdata_blocked', 'local_plumglot'));
        echo json_encode(['url' => (new moodle_url('/local/plumglot/job.php', ['id' => $job->id]))->out(false)]);
        exit;
    }
    if (job::can_review($job) && ($problem = job::start_build($job))) {
        \core\notification::error($problem);
        echo json_encode(['url' => (new moodle_url('/local/plumglot/review.php', ['id' => $job->id]))->out(false)]);
        exit;
    }
    echo json_encode(['url' => (new moodle_url('/local/plumglot/job.php', ['id' => $job->id]))->out(false)]);
    exit;
}
throw new moodle_exception('invalidaction');
