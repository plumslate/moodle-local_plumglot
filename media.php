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
 * A picture listed in the translation report: a small preview, or the picture itself.
 *
 * Only pictures that the report of this job lists can be shown, to people who may see the report.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.RequireLogin.Missing -- require_login() is called below, once the course is known.
require(__DIR__ . '/../../config.php');

use local_plumglot\local\job;
use local_plumglot\local\report;

$id = required_param('id', PARAM_INT);
$key = required_param('k', PARAM_ALPHANUM);
$full = optional_param('full', 0, PARAM_BOOL);

$job = $DB->get_record(job::TABLE, ['id' => $id], '*', MUST_EXIST);
[$course, $context] = job::access($job, ['local/plumglot:translate', 'local/plumglot:viewreport']);
require_login($course, false);
if (!has_any_capability(['local/plumglot:translate', 'local/plumglot:viewreport'], $context)) {
    require_capability('local/plumglot:viewreport', $context);
}
\core\session\manager::write_close();

$item = report::find_item($job, $key);
if (!$item || $item['kind'] !== 'image' || empty($item['src'])) {
    send_file_not_found();
}
$data = report::media_content($item['src']);
if ($data === null) {
    send_file_not_found();
}
$name = basename($item['name']);
$mime = mimeinfo('type', $name);
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
if ($mime === 'image/svg+xml') {
    // A picture from a package may hold scripts: never run them.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
}
if (!$full && ($thumb = report::thumbnail($data))) {
    header('Content-Type: image/png');
    echo $thumb;
    die;
}
header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . rawurlencode($name) . '"');
echo $data;
