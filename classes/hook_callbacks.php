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

/**
 * Hook callbacks.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * In a translated course, shows a small card with the state of the translation report in the block drawer.
     *
     * @param \core\hook\output\before_http_headers $hook
     */
    public static function before_http_headers(\core\hook\output\before_http_headers $hook): void {
        global $PAGE, $DB;
        try {
            if (
                during_initial_install() || !isloggedin() || isguestuser() || empty($PAGE->course->id)
                    || $PAGE->course->id == SITEID || $PAGE->pagelayout === 'embedded' || !$PAGE->blocks
            ) {
                return;
            }
            $context = \context_course::instance($PAGE->course->id);
            if (!has_any_capability(['local/plumglot:translate', 'local/plumglot:viewreport'], $context)) {
                return;
            }
            $jobs = $DB->get_records(
                'local_plumglot_job',
                ['newcourseid' => $PAGE->course->id, 'status' => 'done'],
                'id DESC',
                '*',
                0,
                1
            );
            if (!$job = reset($jobs)) {
                return;
            }
            $region = $PAGE->blocks->get_default_region();
            if (!$region || !$PAGE->blocks->is_known_region($region)) {
                return;
            }
            $summary = local\report::summary($job);
            if (!$summary) {
                return;
            }
            $bc = new \block_contents();
            $bc->title = get_string('report_card', 'local_plumglot');
            $bc->attributes['class'] = 'block block_local_plumglot_report';
            $bc->content = $hook->renderer->render_from_template('local_plumglot/report_card', $summary + [
                'url' => (new \moodle_url('/local/plumglot/job.php', ['id' => $job->id]))->out(false),
            ]);
            $PAGE->blocks->add_fake_block($bc, $region);
        } catch (\Throwable $e) {
            // The card is a convenience; never break a course page for it.
            debugging($e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
