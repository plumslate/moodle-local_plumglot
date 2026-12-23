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
 * The translation report: what was translated, what stays in the original language, and what the new course does not have.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {
    /** Learner data that a translated course never gets: shown for information, there is nothing to do about it. */
    const LEARNER_DATA = ['enrolments', 'submissions', 'quizattempts', 'h5pattempts', 'scormattempts', 'choiceanswers',
        'feedbackresponses', 'grades', 'completions'];

    /**
     * Learner data per activity type that a copy without user data leaves out: modname => [kind, SQL counting per cm].
     * Each query takes the course id and returns cmid, n.
     */
    const PER_ACTIVITY = [
        'forum' => ['forumposts', 'forum_posts', "SELECT cm.id AS cmid, COUNT(p.id) AS n FROM {course_modules} cm
            JOIN {forum_discussions} d ON d.forum = cm.instance JOIN {forum_posts} p ON p.discussion = d.id
            WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'glossary' => ['glossaryentries', 'glossary_entries', "SELECT cm.id AS cmid, COUNT(e.id) AS n FROM {course_modules} cm
            JOIN {glossary_entries} e ON e.glossaryid = cm.instance WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'data' => ['dataentries', 'data_records', "SELECT cm.id AS cmid, COUNT(r.id) AS n FROM {course_modules} cm
            JOIN {data_records} r ON r.dataid = cm.instance WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'wiki' => ['wikipages', 'wiki_pages', "SELECT cm.id AS cmid, COUNT(p.id) AS n FROM {course_modules} cm
            JOIN {wiki_subwikis} s ON s.wikiid = cm.instance JOIN {wiki_pages} p ON p.subwikiid = s.id
            WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'assign' => ['submissions', 'assign_submission', "SELECT cm.id AS cmid, COUNT(s.id) AS n FROM {course_modules} cm
            JOIN {assign_submission} s ON s.assignment = cm.instance
            WHERE cm.course = :c AND cm.module = :m AND s.status = 'submitted' AND s.latest = 1 GROUP BY cm.id"],
        'quiz' => ['quizattempts', 'quiz_attempts', "SELECT cm.id AS cmid, COUNT(a.id) AS n FROM {course_modules} cm
            JOIN {quiz_attempts} a ON a.quiz = cm.instance WHERE cm.course = :c AND cm.module = :m AND a.preview = 0
            GROUP BY cm.id"],
        'h5pactivity' => ['h5pattempts', 'h5pactivity_attempts', "SELECT cm.id AS cmid, COUNT(a.id) AS n
            FROM {course_modules} cm JOIN {h5pactivity_attempts} a ON a.h5pactivityid = cm.instance
            WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'scorm' => ['scormattempts', 'scorm_attempt', "SELECT cm.id AS cmid, COUNT(a.id) AS n FROM {course_modules} cm
            JOIN {scorm_attempt} a ON a.scormid = cm.instance WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'choice' => ['choiceanswers', 'choice_answers', "SELECT cm.id AS cmid, COUNT(a.id) AS n FROM {course_modules} cm
            JOIN {choice_answers} a ON a.choiceid = cm.instance WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
        'feedback' => ['feedbackresponses', 'feedback_completed', "SELECT cm.id AS cmid, COUNT(f.id) AS n
            FROM {course_modules} cm JOIN {feedback_completed} f ON f.feedback = cm.instance
            WHERE cm.course = :c AND cm.module = :m GROUP BY cm.id"],
    ];

    /**
     * Collects what the report needs from the extracted backup and the original course.
     *
     * @param \stdClass $job
     * @param backup_walker $walker
     * @return array
     */
    public static function collect(\stdClass $job, backup_walker $walker): array {
        return ['kept' => $walker->inventory(), 'order' => $walker->activity_order(),
            'missing' => self::missing((int)$job->courseid), 'cmmap' => [],
            'sharedquestions' => question_scope::info(job::dir($job))];
    }

    /**
     * Learner data in the original course that the new course does not get.
     *
     * @param int $courseid
     * @return array[] each with cm (activity folder or null), area, kind, n
     */
    public static function missing(int $courseid): array {
        global $DB;
        $out = [];
        $context = \context_course::instance($courseid);
        if ($n = count_enrolled_users($context)) {
            $out[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'enrolments', 'n' => $n];
        }
        // Activities whose plugin cannot be backed up are not copied at all.
        foreach (get_fast_modinfo($courseid)->get_cms() as $cm) {
            if (!$cm->deletioninprogress && !plugin_supports('mod', $cm->modname, FEATURE_BACKUP_MOODLE2)) {
                $out[] = ['cm' => null, 'area' => $cm->get_module_type_name() . ': ' . $cm->get_formatted_name(),
                    'kind' => 'nobackup', 'n' => $cm->modname];
            }
        }
        // A backup without users leaves out enrolment methods: the new course gets the site defaults.
        foreach (enrol_get_instances($courseid, true) as $instance) {
            if ($instance->enrol === 'manual' || !$plugin = enrol_get_plugin($instance->enrol)) {
                continue;
            }
            $out[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'enrolmethod',
                'n' => $plugin->get_instance_name($instance)];
        }
        $modinfo = get_fast_modinfo($courseid);
        $dbman = $DB->get_manager();
        foreach (self::PER_ACTIVITY as $modname => [$kind, $table, $sql]) {
            $moduleid = $DB->get_field('modules', 'id', ['name' => $modname]);
            if (!$moduleid || !$dbman->table_exists($table)) {
                continue;
            }
            foreach ($DB->get_records_sql($sql, ['c' => $courseid, 'm' => $moduleid]) as $r) {
                if (!$r->n || !isset($modinfo->cms[$r->cmid])) {
                    continue;
                }
                $cm = $modinfo->cms[$r->cmid];
                $out[] = ['cm' => "{$modname}_{$cm->id}", 'area' => $cm->get_module_type_name() . ': ' . $cm->get_name(),
                    'kind' => $kind, 'n' => (int)$r->n];
            }
        }
        $n = $DB->count_records_sql("SELECT COUNT(g.id) FROM {grade_grades} g JOIN {grade_items} i ON i.id = g.itemid
            WHERE i.courseid = ? AND g.finalgrade IS NOT NULL", [$courseid]);
        if ($n) {
            $out[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'grades', 'n' => $n];
        }
        $n = $DB->count_records_sql("SELECT COUNT(c.id) FROM {course_modules_completion} c
            JOIN {course_modules} cm ON cm.id = c.coursemoduleid WHERE cm.course = ? AND c.completionstate > 0", [$courseid]);
        if ($n) {
            $out[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'completions', 'n' => $n];
        }
        return $out;
    }

    /**
     * Matches the activities of the backup with those of the new course, which the restore keeps in the same order.
     *
     * @param array $order from backup_walker::activity_order()
     * @param int $courseid the new course
     * @return int[] activity folder => new course module id
     */
    public static function map_cms(array $order, int $courseid): array {
        $new = [];
        $modinfo = get_fast_modinfo($courseid);
        foreach ($modinfo->get_section_info_all() as $section) {
            foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
                $new[$modinfo->cms[$cmid]->modname][] = (int)$cmid;
            }
        }
        $map = [];
        $seen = [];
        foreach ($order as $a) {
            $i = $seen[$a['modname']] = ($seen[$a['modname']] ?? -1) + 1;
            if (isset($new[$a['modname']][$i]) && $a['cm'] !== '') {
                $map[$a['cm']] = $new[$a['modname']][$i];
            }
        }
        return $map;
    }

    /**
     * Counts for the card in a translated course.
     *
     * @param \stdClass $job
     * @return array|null
     */
    public static function summary(\stdClass $job): ?array {
        $c = self::context($job);
        if (!$c) {
            return null;
        }
        // Texts that still want a look are something to do as well. Those that failed have their own line in the report.
        $check = job::counts((int)$job->id)['check'];
        $total = $c['total'] + $check;
        $done = $c['ticked'];
        return ['ntranslated' => $c['ntranslated'], 'total' => $total, 'done' => $done, 'left' => $total - $done, 'check' => $check,
            'oneleft' => $total - $done === 1,
            'alldone' => $total === $done, 'percent' => $total ? round(100 * $done / $total) : 100];
    }

    /**
     * The place a text belongs to: an H5P file counts as part of the activity it is in.
     *
     * @param string $area for example "H5P: Fruit (fruit.h5p)"
     * @param string[] $areas all areas of the course
     * @return string for example "H5P: Fruit"
     */
    public static function place(string $area, array $areas): string {
        $short = preg_replace('~ \([^()]*\.h5p\)$~iu', '', $area);
        return in_array($short, $areas) ? $short : $area;
    }

    /**
     * Template data for the report, or null before the texts are known.
     *
     * @param \stdClass $job
     * @return array|null
     */
    public static function context(\stdClass $job): ?array {
        global $DB;
        $data = $job->report ? json_decode($job->report, true) : null;
        if (!$data || !in_array($job->status, ['review', 'done'])) {
            return null;
        }
        // While an existing translated course is reviewed again, its report stays the to-do list of that course.
        $isdone = (bool)$job->newcourseid;
        $link = function (?string $cm) use ($data, $isdone) {
            if (!$cm || !$isdone || empty($data['cmmap'][$cm])) {
                return null;
            }
            $modname = explode('_', $cm)[0];
            return (new \moodle_url("/mod/$modname/view.php", ['id' => $data['cmmap'][$cm]]))->out(false);
        };
        // The page where a place can be changed, for those who may change it.
        $canedit = $isdone && ($newcontext = \context_course::instance($job->newcourseid, IGNORE_MISSING))
            && has_capability('moodle/course:manageactivities', $newcontext);
        $editlink = fn(?string $cm) => $cm && $canedit && !empty($data['cmmap'][$cm])
            ? (new \moodle_url('/course/modedit.php', ['update' => $data['cmmap'][$cm]]))->out(false) : null;
        $courselink = $isdone ? (new \moodle_url('/course/view.php', ['id' => $job->newcourseid]))->out(false) : null;

        // Translated.
        $areas = $DB->get_records_sql(
            "SELECT area, COUNT(1) AS n, MIN(sortorder) AS o,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
            FROM {" . job::STRTABLE . "} WHERE jobid = ? AND (hint IS NULL OR hint <> 'restore') GROUP BY area ORDER BY o",
            [$job->id]
        );
        $translated = [];
        $failed = 0;
        foreach ($areas as $a) {
            $place = self::place($a->area, array_keys($areas));
            $translated[$place] ??= ['area' => $place, 'n' => 0];
            $translated[$place]['n'] += (int)$a->n - (int)$a->failed;
            $failed += (int)$a->failed;
        }
        $translated = array_values(array_map(fn($t) => $t + ['one' => $t['n'] === 1], $translated));
        $subtitlefiles = (int)$DB->count_records_sql("SELECT COUNT(DISTINCT area) FROM {" . job::STRTABLE . "}
            WHERE jobid = ? AND (hint = 'subtitle' OR field LIKE ?)", [$job->id, '%' . get_string('subtitles', 'local_plumglot')]);
        $h5p = (int)$DB->count_records_sql("SELECT COUNT(DISTINCT area) FROM {" . job::STRTABLE . "}
            WHERE jobid = ? AND hint LIKE 'h5p%'", [$job->id]);

        // Each line can be ticked off; its key stays the same when the course is updated.
        $ticks = $data['ticks'] ?? [];
        $ntick = 0;
        $nlines = 0;
        $line = function (string $key, string $text) use ($ticks, $isdone, &$ntick, &$nlines) {
            $key = substr(md5($key), 0, 16);
            $nlines++;
            $checked = isset($ticks[$key]);
            $ntick += $checked ? 1 : 0;
            // Before the course exists, there is nothing to have done yet: what is ticked is ignored.
            return ['key' => $key, 'text' => $text, 'name' => $text, 'checked' => $checked,
                'ignored' => $ignored = $checked && (!$isdone || !empty($ticks[$key]['skip'])),
                'ticked' => $checked && !$ignored];
        };

        // Kept in the original language, grouped by place.
        $kept = [];
        if ($failed) {
            $kept['_failed'] = ['area' => get_string('report_failedtexts', 'local_plumglot', $failed), 'url' => null,
                'lines' => [$line('failed', get_string('report_failedtexts_help', 'local_plumglot'))]];
        }
        // Translated SCORM packages have their own part: someone has to try each of them, once the new course exists.
        $scorm = [];
        foreach ($data['kept'] as $item) {
            $key = $item['cm'] ?? '_course';
            if ($item['kind'] === 'risetest') {
                $scorm[] = ['area' => $item['area'], 'url' => $link($item['cm'])]
                    + ($isdone ? $line("$key|risetest|", '') : ['checked' => false]);
                continue;
            }
            $kept[$key] ??= ['area' => $item['area'], 'url' => $item['cm'] ? $link($item['cm']) : $courselink,
                'editurl' => $editlink($item['cm']), 'lines' => [], 'links' => [], 'images' => []];
            $raw = "$key|{$item['kind']}|{$item['name']}";
            if ($item['kind'] === 'image') {
                $l = $line($raw, '');
                $media = new \moodle_url('/local/plumglot/media.php', ['id' => $job->id, 'k' => $l['key']]);
                $caption = trim($item['where'] ?? '') ?: (trim($item['alt'] ?? '') ?: basename($item['name']));
                $kept[$key]['images'][] = ['name' => $caption] + $l + ['thumb' => $media->out(false),
                    'full' => (new \moodle_url($media, ['full' => 1]))->out(false), 'caption' => $caption,
                    'alt' => trim($item['alt'] ?? '') ?: $caption, 'filename' => basename($item['name']),
                    'showfilename' => $caption !== basename($item['name']), 'decorative' => !empty($item['decorative'])];
                continue;
            }
            if (in_array($item['kind'], ['link', 'sitelink'])) {
                $l = $line($raw, '');
                $short = preg_replace('~^https?://(www\.)?~', '', $item['name']);
                $kept[$key]['links'][] = ['name' => $short] + $l + ['href' => clean_param($item['name'], PARAM_URL),
                    'short' => shorten_text($short, 70, true), 'sitelink' => $item['kind'] === 'sitelink'];
                continue;
            }
            $string = 'report_kind_' . $item['kind'] . ($item['kind'] === 'riseleft' && $item['name'] === '1' ? '1' : '');
            $kept[$key]['lines'][] = $line($raw, get_string($string, 'local_plumglot', s($item['name'])));
        }
        foreach ($kept as &$place) {
            $done = count(array_filter($place['images'] ?? [], fn($i) => $i['checked']));
            // Pictures marked as decorative come last, in a group of their own.
            $all = $place['images'] ?? [];
            $place['images'] = array_values(array_filter($all, fn($i) => !$i['decorative']));
            $place['decoimages'] = array_values(array_filter($all, fn($i) => $i['decorative']));
            $place['hasdeco'] = !empty($place['decoimages']);
            $place['decosummary'] = $place['hasdeco']
                ? get_string('report_decorative', 'local_plumglot', count($place['decoimages'])) : '';
            $place['images'] = $place['images'] ?: [];
            $place['hasimages'] = !empty($all);
            // A few pictures are shown at once; many would push the rest of the list out of sight.
            // With nothing but pictures, the button of the whole place does the same.
            $place['manyimages'] = count($place['images']) > 1
                && ($place['lines'] || !empty($place['links']) || $place['decoimages']);
            $place['openimages'] = $isdone && count($all) <= 6;
            $place['imagesummary'] = $place['hasimages'] ? get_string(
                count($all) === 1 ? 'report_imagesummary1' : 'report_imagesummary',
                'local_plumglot',
                ['n' => count($all), 'progress' => self::progress($done, count($all), $isdone)]
            ) : '';
            $place['haslinks'] = !empty($place['links']);
            $open = array_filter(array_merge($place['lines'], $place['links'] ?? [], $all), fn($l) => !$l['checked']);
            $place['nopen'] = count($open);
            $place['manyopen'] = count($open) > 1;
        }
        unset($place);
        $nscormtick = count(array_filter($scorm, fn($s) => $s['checked']));
        $nkeptlines = $nlines - ($isdone ? count($scorm) : 0);
        $nkepttick = $ntick - $nscormtick;

        // Not in the new course: what someone may want to bring over, and learner data, which is only for information.
        $missing = [];
        $learnerdata = [];
        foreach ($data['missing'] as $item) {
            $entry = ['area' => $item['area'], 'url' => $item['cm'] ? $link($item['cm']) : null];
            $text = get_string('report_missing_' . $item['kind'], 'local_plumglot', $item['n']);
            if (in_array($item['kind'], self::LEARNER_DATA)) {
                $learnerdata[] = $entry + ['text' => $text];
                continue;
            }
            $missing[] = $entry + ['manual' => $item['kind'] !== 'enrolmethod']
                + ['name' => $item['area'] . ': ' . $text] + $line("missing|{$item['cm']}|{$item['kind']}", $text);
        }

        $kept = array_values($kept);
        return [
            'translated' => $translated,
            'ntranslated' => array_sum(array_column($translated, 'n')),
            'nareas' => count($translated),
            'subtitlefiles' => $subtitlefiles,
            'h5p' => $h5p,
            'sharedquestions' => !empty($data['sharedquestions']['shared']) || !empty($data['sharedquestions']['left'])
                ? get_string('report_sharedquestions', 'local_plumglot', (object)($data['sharedquestions'] + ['shared' => 0,
                    'left' => 0])) : null,
            'kept' => $kept,
            'haskept' => (bool)$kept,
            'keptopen' => $isdone && $nkepttick < $nkeptlines,
            'missingopen' => $isdone && $ntick - $nkepttick - $nscormtick < count($missing),
            'keptleft' => $nkeptlines - $nkepttick,
            'keptfinished' => $nkepttick === $nkeptlines,
            'missingfinished' => $ntick - $nkepttick - $nscormtick === count($missing),
            'scormfinished' => $isdone && $nscormtick === count($scorm),
            'missing' => $missing,
            'scorm' => $scorm,
            'hasscorm' => (bool)$scorm,
            'scormprogress' => $isdone && $scorm ? self::progress($nscormtick, count($scorm), true) : '',
            'learnerdata' => $learnerdata,
            'haslearnerdata' => (bool)$learnerdata,
            'keptprogress' => $nkeptlines ? self::progress($nkepttick, $nkeptlines, $isdone) : '',
            'missingprogress' => $missing ? self::progress($ntick - $nkepttick - $nscormtick, count($missing), $isdone) : '',
            'total' => $nlines,
            'ticked' => $ntick,
            'jobid' => (int)$job->id,
            'hasmissing' => (bool)$missing,
            'hasmissingpart' => $missing || $learnerdata,
            'isdone' => (bool)$isdone,
        ];
    }

    /**
     * How much of a part of the report is left to do.
     *
     * @param int $ticked
     * @param int $total
     * @param bool $isdone whether the new course exists
     * @return string
     */
    private static function progress(int $ticked, int $total, bool $isdone): string {
        return $ticked < $total ? get_string('report_todo', 'local_plumglot', $total - $ticked)
            : get_string($isdone ? 'report_alldone' : 'report_nothing', 'local_plumglot');
    }

    /**
     * Key of a line of the report, the same each time the report is shown and when the course is updated.
     *
     * @param array $item an item of what is kept
     * @return string
     */
    public static function item_key(array $item): string {
        return substr(md5(($item['cm'] ?? '_course') . "|{$item['kind']}|{$item['name']}"), 0, 16);
    }

    /**
     * The item of a job's report with this key.
     *
     * @param \stdClass $job
     * @param string $key
     * @return array|null
     */
    public static function find_item(\stdClass $job, string $key): ?array {
        $data = json_decode((string)$job->report, true) ?: [];
        foreach ($data['kept'] ?? [] as $item) {
            if (self::item_key($item) === $key) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Content of a file of the site, or of a file inside an H5P package of the site.
     *
     * @param array $src ['file', contenthash] or ['h5p', contenthash of the package, path inside it]
     * @return string|null
     */
    public static function media_content(array $src): ?string {
        global $DB;
        $recs = $DB->get_records_select(
            'files',
            'contenthash = ? AND referencefileid IS NULL AND filesize > 0',
            [$src[1]],
            'id',
            '*',
            0,
            1
        );
        if (!$rec = reset($recs)) {
            return null;
        }
        $fs = get_file_storage();
        $file = $fs->get_file_instance($rec);
        if ($src[0] === 'file') {
            return $file->get_content();
        }
        $system = $fs->get_file_system();
        if ($system->is_file_readable_locally_by_storedfile($file)) {
            $path = $system->get_local_path_from_storedfile($file);
        } else {
            $path = make_request_directory() . '/package.h5p';
            $file->copy_content_to($path);
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $data = $zip->getFromName($src[2]);
        $zip->close();
        return $data === false ? null : $data;
    }

    /**
     * A small PNG preview of a picture, or null when PHP cannot read it (then the picture itself is used).
     *
     * @param string $data
     * @return string|null
     */
    public static function thumbnail(string $data): ?string {
        if (!function_exists('imagecreatefromstring') || strlen($data) > 30 * 1024 * 1024) {
            return null;
        }
        $im = @imagecreatefromstring($data);
        if (!$im) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $scale = min(1, 320 / max(1, $w), 240 / max(1, $h));
        $tw = max(1, (int)round($w * $scale));
        $th = max(1, (int)round($h * $scale));
        $thumb = imagecreatetruecolor($tw, $th);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagecopyresampled($thumb, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagepng($thumb, null, 6);
        return ob_get_clean();
    }
}
