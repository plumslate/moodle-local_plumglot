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
 * Uninstall steps for local_plumglot.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Removes the working copies and queued tasks. Translated courses are ordinary courses and stay.
 *
 * @return bool
 */
function xmldb_local_plumglot_uninstall() {
    global $CFG, $DB;
    remove_dir($CFG->dataroot . '/local_plumglot');
    $DB->delete_records('task_adhoc', ['classname' => '\\local_plumglot\\task\\run_job']);
    return true;
}
