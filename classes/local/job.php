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

use local_plumglot\engine\base as engine;

/**
 * One translation of a course: copy, find texts, translate, (review), create the new course.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class job {
    /** Job table. */
    const TABLE = 'local_plumglot_job';
    /** Strings table. */
    const STRTABLE = 'local_plumglot_str';

    /** Instructions for the translation service. */
    const INSTRUCTIONS = <<<'TXT'
You are a professional translator who localises e-learning courses in Moodle.
Translate every item from {SRC} into {TGT}.{TONE}

The items come from the course "{COURSE}". Each item has an id, a format ("html" or "text"),
a "where" field that says where the text appears, and the text itself.

Rules:
1. Return every id exactly once, with the full translation of its text. Never skip, merge,
   summarise or explain. If a text is already in {TGT} or is a proper name, return it unchanged.
2. HTML: keep every tag, attribute and entity exactly as it is and in the same order. Translate only
   the human-readable text between tags, and the values of alt and title attributes. Do not add or
   remove tags. For "text" items, return plain text without HTML.
3. Keep these unchanged, character for character: URLs, file names, e-mail addresses, @@PLUGINFILE@@
   links, {$a} and {$a->name}, words starting with @ or : that are placeholders (@score, @total,
   :num, :total, :ans), %s, {{name}}, [[1]], {#1}, {mlang xx} tags, and HTML entities such as &#039;.
4. Answer markers in fill-in-the-blank, drag-the-words and mark-the-words texts look like *word*,
   *word1/word2* (alternatives) or *word:tip* (with a tip). Keep the asterisks, slashes and colon
   and translate the words inside them. The number of asterisks must stay the same.
5. Moodle Cloze codes such as {1:MULTICHOICE:=right#Well done~wrong#Try again}: keep the braces,
   numbers, type, and the = ~ # % separators; translate only the answer and feedback words.
6. Texts with "r>>>>>", "c>>>>>" or "d>>>>>" prefixes and | separators are survey options: keep the
   prefix and the same number of | separators, translate each option.
7. Short texts such as "Check", "Retry" or "Show solution" are button labels: use the usual wording
   of a software interface in {TGT}.
8. Write clear, natural {TGT} for adult learners. Use the same term for the same concept throughout.
{GLOSSARY}{EXTRA}
TXT;

    /**
     * Starts a new translation.
     *
     * @param \stdClass $data form data
     * @param int $courseid
     * @return \stdClass job record
     */
    public static function create(\stdClass $data, int $courseid): \stdClass {
        global $DB, $USER;
        // Without a name of its own, the course gets the translated name of the original once that is known.
        $name = trim($data->fullname ?? '');
        $job = (object)[
            'courseid' => $courseid,
            'userid' => $USER->id,
            'sourcelang' => $data->sourcelang ?: null,
            'targetlang' => $data->targetlang,
            'fullname' => $name !== '' ? $name : self::default_name($courseid, $data->targetlang),
            'autoname' => $name === '' ? 1 : 0,
            'shortname' => $data->shortname,
            'categoryid' => $data->categoryid,
            'tone' => $data->tone ?? '',
            'glossary' => $data->glossary ?? '',
            'extra' => trim($data->extra ?? ''),
            'review' => empty($data->review) ? 0 : 1,
            'setlang' => empty($data->setlang) ? 0 : 1,
            // The choice stays with the translation, so that updating it later gives the same kind of course.
            'scorm' => get_config('local_plumglot', 'rise') && !empty($data->scorm) ? 1 : 0,
            'status' => 'queued',
            // Prices are kept with the job, so later price changes do not change what it cost.
            'costs' => json_encode(['prices' => self::prices()]),
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $job->id = $DB->insert_record(self::TABLE, $job);
        self::queue($job->id);
        return $job;
    }

    /**
     * Name of a translated course as long as the translated name is not known: "Passwords (Spanish)".
     *
     * @param int $courseid
     * @param string $lang
     * @return string
     */
    private static function default_name(int $courseid, string $lang): string {
        global $DB;
        return $DB->get_field('course', 'fullname', ['id' => $courseid], MUST_EXIST) . ' (' . self::language_name($lang) . ')';
    }

    /**
     * Keeps the name of the new course the same as the course name among the translations.
     *
     * @param \stdClass $job
     */
    public static function sync_name(\stdClass $job): void {
        global $DB;
        $rows = $DB->get_records_select(
            self::STRTABLE,
            'jobid = ? AND ' . $DB->sql_like('skey', '?'),
            [$job->id, 'course/course.xml::%/fullname'],
            '',
            '*',
            0,
            1
        );
        $row = reset($rows);
        $name = $row ? trim((string)$row->target) : '';
        // A name typed on the start page counts until someone changes the course name among the translations.
        if ($name === '' || (!$job->autoname && $row->status !== 'edited')) {
            return;
        }
        if ($job->autoname && $row->status !== 'edited' && $name === trim($row->source)) {
            // A name that stays the same in both languages would leave two courses with one name.
            $name = self::default_name($job->courseid, $job->targetlang);
        }
        if ($name !== $job->fullname) {
            self::update($job, ['fullname' => $name]);
        }
    }

    /**
     * Notes whether a text differs from the one in the translated course, so that people know what an update brings.
     *
     * @param \stdClass $job
     * @param \stdClass $str the text as it is stored now
     * @param string|null $new its new translation
     * @return string|null value for the coursehash field
     */
    public static function course_hash(\stdClass $job, \stdClass $str, ?string $new): ?string {
        if (!$job->newcourseid) {
            return null;
        }
        $built = $str->coursehash ?: sha1((string)$str->target);
        return sha1((string)$new) === $built ? null : $built;
    }

    /**
     * Whether the translations can be looked at and changed: after translating, also when creating the course failed.
     *
     * @param \stdClass $job
     * @return bool
     */
    public static function can_review(\stdClass $job): bool {
        global $DB;
        return in_array($job->status, ['review', 'done']) || ($job->status === 'failed' && $job->backupid && $job->total
            && !$DB->record_exists(self::STRTABLE, ['jobid' => $job->id, 'status' => 'new']));
    }

    /**
     * Marks the names that are too long for Moodle, which would stop the course from being created.
     *
     * @param \stdClass $job
     * @return int how many there are
     */
    private static function mark_too_long(\stdClass $job): int {
        global $DB;
        $n = 0;
        $rows = $DB->get_records_select(
            self::STRTABLE,
            "jobid = ? AND status <> 'failed' AND target IS NOT NULL AND " . $DB->sql_length('target') . ' > 50',
            [$job->id]
        );
        foreach ($rows as $row) {
            $max = checker::max_length($row->skey);
            if ($max && \core_text::strlen($row->target) > $max) {
                if ($row->hint === 'restore') {
                    // Only labels the backup and is never shown, so nobody has to shorten it.
                    $DB->set_field(self::STRTABLE, 'target', \core_text::substr($row->target, 0, $max), ['id' => $row->id]);
                    continue;
                }
                $n++;
                $DB->update_record(self::STRTABLE, (object)['id' => $row->id, 'status' => 'check',
                    'notes' => implode("\n", checker::check($row->source, $row->target, (string)$row->hint, $max))]);
            }
        }
        return $n;
    }

    /**
     * Queues the background task.
     *
     * @param int $jobid
     */
    public static function queue(int $jobid): void {
        $task = new \local_plumglot\task\run_job();
        $task->set_custom_data(['jobid' => $jobid]);
        global $DB;
        $task->set_userid((int)$DB->get_field(self::TABLE, 'userid', ['id' => $jobid], MUST_EXIST));
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Updates the job record.
     *
     * @param \stdClass $job
     * @param array $fields
     */
    private static function update(\stdClass $job, array $fields): void {
        global $DB;
        foreach ($fields as $k => $v) {
            $job->$k = $v;
        }
        $job->timemodified = time();
        $DB->update_record(self::TABLE, (object)(['id' => $job->id, 'timemodified' => $job->timemodified] + $fields));
    }

    /**
     * Runs the job as far as it can go (called by the background task).
     *
     * @param int $jobid
     * @param bool $web Whether an open progress page runs it.
     */
    public static function run(int $jobid, bool $web = false): void {
        global $DB, $USER;
        // Only one worker at a time: the background task and an open progress page can both try.
        $lock = self::lock($jobid);
        if (!$lock) {
            return;
        }
        try {
            $job = $DB->get_record(self::TABLE, ['id' => $jobid]);
            if (!$job || in_array($job->status, ['done', 'failed', 'review', 'estimate'])) {
                return;
            }
            if (!$web || $USER->id != $job->userid) {
                \core\cron::setup_user($DB->get_record('user', ['id' => $job->userid, 'deleted' => 0]) ?: get_admin());
            }
            self::steps($job);
        } finally {
            $lock->release();
        }
    }

    /**
     * Tries to take the lock that one worker holds while it runs a job.
     *
     * @param int $jobid
     * @return \core\lock\lock|false
     */
    public static function lock(int $jobid) {
        $factory = \core\lock\lock_config::get_lock_factory('local_plumglot');
        return $factory->get_lock('job' . $jobid, 0, 86400);
    }

    /**
     * Whether no worker is running this job right now.
     *
     * @param int $jobid
     * @return bool
     */
    public static function idle(int $jobid): bool {
        if (!$lock = self::lock($jobid)) {
            return false;
        }
        $lock->release();
        return true;
    }

    /**
     * Runs the steps from the job's current status on.
     *
     * @param \stdClass $job
     */
    private static function steps(\stdClass $job): void {
        try {
            if ($job->status === 'queued' || $job->status === 'copying') {
                self::copy($job);
            }
            if ($job->status === 'extracting') {
                self::extract($job);
            }
            if ($job->status === 'translating') {
                self::translate($job);
            }
            if ($job->status === 'building') {
                self::build($job);
            }
        } catch (\Throwable $e) {
            self::update($job, ['status' => 'failed', 'errormsg' => $e->getMessage()]);
            mtrace('Course translation failed: ' . $e->getMessage());
            debugging($e->getMessage() . "\n" . $e->getTraceAsString(), DEBUG_DEVELOPER);
        }
    }

    /** Seconds to wait before each try of a translation request. */
    const RETRY_WAITS = [0, 10, 30, 60];

    /**
     * Folder of the extracted original backup.
     *
     * It is kept in the data folder, because Moodle deletes files in the temp folder after a week, and a job may be
     * reviewed and updated much later.
     *
     * @param \stdClass $job
     * @return string
     */
    public static function dir(\stdClass $job): string {
        global $CFG;
        return "$CFG->dataroot/local_plumglot/$job->backupid";
    }

    /**
     * Makes a backup of the course (without user data) and extracts it.
     *
     * @param \stdClass $job
     */
    private static function copy(\stdClass $job): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        self::update($job, ['status' => 'copying']);
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $job->courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            // Same site: the backup lists the files but leaves out their content, which stays in the site's files.
            // Only H5P packages and subtitles are read from there to be translated.
            \backup::MODE_SAMESITE,
            $job->userid
        );
        $plan = $bc->get_plan();
        $settings = ['users' => 0, 'anonymize' => 0, 'role_assignments' => 0, 'comments' => 0, 'userscompletion' => 0,
            'logs' => 0, 'grade_histories' => 0, 'activities' => 1, 'blocks' => 1, 'filters' => 1, 'badges' => 1,
            'calendarevents' => 1, 'questionbank' => 1, 'files' => 1, 'contentbankcontent' => 1];
        foreach ($settings as $name => $value) {
            if ($plan->setting_exists($name)) {
                $setting = $plan->get_setting($name);
                if ($setting->get_status() == \base_setting::NOT_LOCKED) {
                    $setting->set_value($value);
                }
            }
        }
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'] ?? null;
        $bc->destroy();
        if (!$file) {
            throw new \moodle_exception('error_backup', 'local_plumglot', '', 'no backup file');
        }
        $backupid = 'plumglot_' . $job->id . '_' . random_string(8);
        $dir = make_writable_directory("$CFG->dataroot/local_plumglot/$backupid");
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($file, $dir);
        $file->delete();
        question_scope::apply($dir);
        self::update($job, ['status' => 'extracting', 'backupid' => $backupid]);
    }

    /**
     * Finds all texts and stores them.
     *
     * @param \stdClass $job
     */
    private static function extract(\stdClass $job): void {
        global $DB;
        $DB->delete_records(self::STRTABLE, ['jobid' => $job->id]);
        $walker = new backup_walker(self::dir($job), !empty($job->scorm));
        $rows = [];
        $order = 0;
        $walker->walk(function ($key, $text, $format, $area, $field, $hint) use (&$rows, &$order, $job) {
            $rows[$key] = (object)['jobid' => $job->id, 'skey' => $key, 'area' => \core_text::substr($area, 0, 250),
                'field' => \core_text::substr($field, 0, 250), 'format' => $format, 'hint' => $hint,
                'source' => $text, 'target' => null, 'status' => 'new', 'notes' => null, 'sortorder' => $order++];
            return null;
        });
        if (!$job->autoname) {
            // The name someone typed for the new course is its translation.
            foreach ($rows as $key => $row) {
                if (preg_match('~^course/course\.xml::[^/]+/fullname$~', $key)) {
                    $row->target = $job->fullname;
                    $row->status = 'edited';
                }
            }
        }
        $DB->insert_records(self::STRTABLE, array_values($rows));
        $report = report::collect($job, $walker);
        // Keep what people already ticked off when a job is extracted again.
        $report['ticks'] = (json_decode((string)$job->report, true) ?: [])['ticks'] ?? [];
        self::update($job, ['total' => count($rows), 'done' => 0,
            'report' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        // The estimate is kept next to what the translation really used.
        $costs = json_decode((string)$job->costs, true) ?: [];
        $costs['est'] = self::estimate($job);
        $wait = get_config('local_plumglot', 'confirmestimate') !== '0' && $costs['est']['requests'] > 0;
        self::update($job, ['costs' => json_encode($costs), 'status' => $wait ? 'estimate' : 'translating']);
    }

    /**
     * Learner data in the translated course that updating it would delete.
     *
     * Enrolments and groups are kept on update, so they are not listed.
     *
     * @param \stdClass $job
     * @return string[] One line per activity and kind, e.g. "Quiz: Final test: Quiz attempts: 3".
     */
    public static function learner_data(\stdClass $job): array {
        global $DB;
        if (!$job->newcourseid || !$DB->record_exists('course', ['id' => $job->newcourseid])) {
            return [];
        }
        $out = [];
        foreach (report::missing((int)$job->newcourseid) as $item) {
            if (!in_array($item['kind'], ['enrolments', 'enrolmethod'])) {
                $out[] = $item['area'] . ': ' . get_string('report_missing_' . $item['kind'], 'local_plumglot', $item['n']);
            }
        }
        return $out;
    }

    /**
     * Language name for the instructions.
     *
     * @param string|null $code
     * @return string
     */
    public static function language_name(?string $code): string {
        if (!$code) {
            return 'the language of the text';
        }
        $names = self::installed_names();
        if (isset($names[$code])) {
            return $names[$code];
        }
        $all = get_string_manager()->get_list_of_languages('en');
        return preg_replace('~;.*$~', '', $all[$code] ?? $all[self::base_language($code)] ?? $all[explode('_', $code)[0]] ?? $code);
    }

    /**
     * Names of the installed language packs, told apart where two have the same name
     * (for example "Deutsch (de)" and "Deutsch (de_wp)").
     *
     * @return array code => name
     */
    public static function installed_names(): array {
        $names = [];
        foreach (get_string_manager()->get_list_of_translations() as $code => $name) {
            $names[$code] = trim(preg_replace('~\s*\x{200E}?\(.*\)\x{200E}?$~u', '', $name));
        }
        $counts = array_count_values(array_map('mb_strtolower', $names));
        foreach ($names as $code => $name) {
            if ($counts[mb_strtolower($name)] > 1) {
                $names[$code] = "$name ($code)";
            }
        }
        // Alphabetical; packs with the same name stay together, the main pack first.
        $codes = array_keys($names);
        $plain = array_map(fn($n) => preg_replace('~ \([a-z_]+\)$~', '', $n), $names);
        usort($codes, fn($a, $b) => strcoll($plain[$a], $plain[$b]) ?: strcmp($a, $b));
        return array_combine($codes, array_map(fn($c) => $names[$c], $codes));
    }

    /**
     * The language a pack is written in: the parent of a variant such as de_wp or de_kids, else the code itself.
     *
     * @param string $code
     * @return string
     */
    public static function base_language(string $code): string {
        $sm = get_string_manager();
        if (isset($sm->get_list_of_translations()[$code])) {
            $parent = $sm->get_string('parentlanguage', 'langconfig', null, $code);
            if ($parent && $parent !== $code && !str_starts_with($parent, '[[')) {
                return self::base_language($parent);
            }
        }
        return $code;
    }

    /**
     * The language as the AI service should read it: its English name, with the pack's own name for variants.
     *
     * @param string|null $code
     * @return string
     */
    public static function prompt_language(?string $code): string {
        if (!$code) {
            return 'the language of the text';
        }
        $all = get_string_manager()->get_list_of_languages('en');
        $base = self::base_language($code);
        $english = preg_replace('~;.*$~', '', $all[$base] ?? $all[explode('_', $base)[0]] ?? $base);
        $own = trim(preg_replace(
            '~\s*\x{200E}?\(.*\)\x{200E}?$~u',
            '',
            get_string_manager()->get_list_of_translations()[$code] ?? ''
        ));
        // Variants (de_wp, de_kids) and regional packs (pt_br, zh_tw) carry what sets them apart in their own name.
        return $own !== '' && str_contains($code, '_') ? "$english ($own)" : $english;
    }

    /**
     * The language code H5P content uses: lower case with a hyphen, variants as their parent.
     *
     * @param string $code
     * @return string
     */
    public static function h5p_language(string $code): string {
        return str_replace('_', '-', strtolower(self::base_language($code)));
    }

    /**
     * The site glossary for the target language, then the translation's own; the translation's own wins.
     *
     * The site glossary has lines "term = translation"; a line "[de]" starts the entries for one language
     * (and its variants), lines before the first such line are for every language.
     *
     * @param \stdClass $job
     * @return array list of [term, translation]; an empty translation means "keep the term"
     */
    public static function glossary_terms(\stdClass $job): array {
        $terms = [];
        $add = function (string $line) use (&$terms) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                return;
            }
            [$term, $tr] = array_map('trim', explode('=', $line, 2) + [1 => '']);
            if ($term !== '') {
                $terms[mb_strtolower($term)] = [$term, $tr];
            }
        };
        $target = $job->targetlang;
        $base = self::base_language($target);
        $section = '*';
        foreach (preg_split('~\R~', (string)get_config('local_plumglot', 'siteglossary')) as $line) {
            if (preg_match('~^\s*\[([a-z_]+)\]\s*$~i', $line, $m)) {
                $section = strtolower($m[1]);
                continue;
            }
            if ($section === '*' || $section === $target || $section === $base) {
                $add($line);
            }
        }
        foreach (preg_split('~\R~', (string)$job->glossary) as $line) {
            $add($line);
        }
        return array_values($terms);
    }

    /**
     * Instructions for this job.
     *
     * @param \stdClass $job
     * @return string
     */
    private static function instructions(\stdClass $job): string {
        global $DB;
        $tone = match ($job->tone) {
            'formal' => ' Address the learner formally (for example vous, Sie, usted).',
            'informal' => ' Address the learner informally (for example tu, du, tú).',
            default => '',
        };
        $glossary = '';
        $terms = self::glossary_terms($job);
        if ($terms) {
            $glossary = "\nGlossary (always use these translations):\n";
            foreach ($terms as [$term, $tr]) {
                $glossary .= $tr !== '' ? "- \"$term\" → \"$tr\"\n" : "- \"$term\" → keep \"$term\" untranslated\n";
            }
        }
        $extra = trim((string)($job->extra ?? ''));
        if ($extra !== '') {
            $extra = "\nMore wishes from the course team. Follow them, except where they go against rules 1 to 7:\n$extra\n";
        }
        $course = $DB->get_field('course', 'fullname', ['id' => $job->courseid]);
        return strtr(self::INSTRUCTIONS, ['{SRC}' => self::prompt_language($job->sourcelang),
            '{TGT}' => self::prompt_language($job->targetlang), '{TONE}' => $tone, '{COURSE}' => $course,
            '{GLOSSARY}' => $glossary, '{EXTRA}' => $extra]);
    }

    /**
     * Translates all texts that have no translation yet.
     *
     * @param \stdClass $job
     * @param int[] $waits seconds to wait before each try of a request
     */
    private static function translate(\stdClass $job, array $waits = self::RETRY_WAITS): void {
        global $DB;
        $engine = engine::make();
        if ($engine->unavailable()) {
            throw new \moodle_exception('noaiprovider', 'local_plumglot');
        }
        $instructions = self::instructions($job);
        $contextid = \context_course::instance($job->courseid)->id;
        [$groups, $items, $batches, $parts] = self::plan($job);
        $done = $job->total - array_sum(array_map('count', $groups));

        // One request, tried again after a pause if it fails (for example when the service limits the rate).
        $call = function (array $batch) use ($engine, $instructions, $contextid, $job, $waits) {
            $last = null;
            foreach ($waits as $wait) {
                if ($wait) {
                    mtrace("Trying again in {$wait} seconds.");
                    self::update($job, ['retryat' => time() + $wait]);
                    sleep($wait);
                }
                try {
                    $result = $engine->translate($batch, $instructions, '', $contextid, $job->userid);
                    if ($job->retryat) {
                        self::update($job, ['retryat' => 0]);
                    }
                    return $result;
                } catch (\Throwable $e) {
                    mtrace('Request failed: ' . $e->getMessage());
                    $last = $e;
                }
            }
            self::update($job, ['retryat' => 0]);
            throw $last;
        };

        $failedinarow = 0;
        foreach ($batches as $batch) {
            $result = [];
            try {
                $gid = array_key_first($batch);
                if (isset($parts[$gid])) {
                    $joined = '';
                    foreach ($parts[$gid] as $n => $part) {
                        $pid = "$gid-$n";
                        $out = $call([$pid => ['id' => $pid, 'text' => $part] + $batch[$gid]]);
                        if (!isset($out[$pid])) {
                            $joined = null;
                            break;
                        }
                        $joined .= $out[$pid];
                    }
                    if ($joined !== null) {
                        $result[$gid] = $joined;
                    }
                } else {
                    $result = $call($batch);
                }
                $failedinarow = 0;
            } catch (\Throwable $e) {
                if (count($batch) === count($items) || ++$failedinarow >= 3) {
                    throw $e; // The service does not work at all right now; the texts translated so far are kept.
                }
            }
            foreach ($batch as $gid => $item) {
                $translation = $result[$gid] ?? null;
                // The shortest of the places this text is for counts.
                $limits = array_filter(array_map(fn($row) => checker::max_length($row->skey), $groups[$gid]));
                $max = $limits ? min($limits) : null;
                $problems = $translation === null ? [get_string('problem_notranslation', 'local_plumglot')] : checker::check(
                    $item['text'],
                    $translation,
                    (string)$groups[$gid][0]->hint,
                    $max
                );
                if ($problems) {
                    // One more try, telling the service what went wrong.
                    try {
                        $retry = $engine->translate(
                            [$gid => $item],
                            $instructions,
                            'A previous translation of this item had these problems: ' . implode(' ', $problems) .
                            ' Fix them: keep all tags, placeholders and markers exactly.',
                            $contextid,
                            $job->userid
                        );
                        if (isset($retry[$gid])) {
                            $again = checker::check($item['text'], $retry[$gid], (string)$groups[$gid][0]->hint, $max);
                            if ($translation === null || count($again) <= count($problems)) {
                                $translation = $retry[$gid];
                                $problems = $again;
                            }
                        }
                    } catch (\Throwable $e) {
                        mtrace('Retry failed: ' . $e->getMessage());
                    }
                }
                $mlang = stripos($item['text'], '{mlang') !== false;
                if ($mlang) {
                    $problems[] = get_string('problem_mlang', 'local_plumglot');
                }
                foreach ($groups[$gid] as $row) {
                    $DB->update_record(self::STRTABLE, (object)[
                        'id' => $row->id,
                        'target' => $translation,
                        'status' => $translation === null ? 'failed' : ($problems ? 'check' : 'ok'),
                        'notes' => $problems ? implode("\n", $problems) : null,
                        'coursehash' => self::course_hash($job, $row, $translation),
                    ]);
                }
                $done += count($groups[$gid]);
            }
            self::update($job, ['done' => $done]);
            self::add_usage($job, $engine);
        }
        self::add_usage($job, $engine);
        self::sync_name($job);
        if (!$job->review && self::mark_too_long($job)) {
            // Someone has to shorten these names before the course can be created.
            self::update($job, ['review' => 1]);
        }
        self::update($job, ['status' => $job->review ? 'review' : 'building', 'done' => $job->total]);
    }

    /**
     * Groups the texts still to translate into requests.
     *
     * @param \stdClass $job
     * @return array [groups of identical texts, items to send, batches, parts of very long texts]
     */
    private static function plan(\stdClass $job): array {
        global $DB;
        $batchsize = max(1, (int)get_config('local_plumglot', 'batchsize') ?: 40);

        // Identical texts are translated once.
        $groups = [];
        foreach ($DB->get_records(self::STRTABLE, ['jobid' => $job->id, 'status' => 'new'], 'sortorder') as $r) {
            $groups[sha1($r->format . "\0" . $r->source)][] = $r;
        }
        $items = [];
        foreach ($groups as $gid => $rows) {
            $items[$gid] = ['id' => $gid, 'format' => $rows[0]->format,
                'where' => $rows[0]->area . ' › ' . $rows[0]->field, 'text' => $rows[0]->source];
        }
        $batches = [];
        $current = [];
        $chars = 0;
        $parts = [];
        foreach ($items as $gid => $item) {
            // Very long texts are cut into parts, each translated on its own.
            $split = splitter::split($item['text'], $item['format']);
            if (count($split) > 1) {
                $parts[$gid] = $split;
                $batches[] = [$gid => $item];
                continue;
            }
            if ($current && (count($current) >= $batchsize || $chars + strlen($item['text']) > 8000)) {
                $batches[] = $current;
                $current = [];
                $chars = 0;
            }
            $current[$gid] = $item;
            $chars += strlen($item['text']);
        }
        if ($current) {
            $batches[] = $current;
        }
        return [$groups, $items, $batches, $parts];
    }

    /**
     * What translating the texts will roughly take: requests and characters sent.
     *
     * @param \stdClass $job
     * @return array ['texts', 'words', 'requests', 'chars', 'prompt']
     */
    public static function estimate(\stdClass $job): array {
        [$groups, $items, $batches, $parts] = self::plan($job);
        $requests = 0;
        foreach ($batches as $batch) {
            $gid = array_key_first($batch);
            $requests += isset($parts[$gid]) ? count($parts[$gid]) : 1;
        }
        $chars = 0;
        $words = 0;
        foreach ($items as $item) {
            $chars += strlen($item['text']);
            $words += count(preg_split('~\s+~u', trim(strip_tags($item['text'])), -1, PREG_SPLIT_NO_EMPTY));
        }
        // Each request also carries the instructions, and each text its place in the course.
        $prompt = $requests * strlen(self::instructions($job)) + array_sum(array_map(fn($i) => strlen($i['where']) + 60, $items));
        // Texts that only label the backup are translated along, but nobody gets to see them.
        $texts = array_sum(array_map(fn($rows) => count(array_filter($rows, fn($r) => $r->hint !== 'restore')), $groups));
        return ['texts' => $texts, 'words' => $words, 'requests' => $requests,
            'chars' => $chars, 'prompt' => $prompt];
    }

    /**
     * The prices the administrator set, per million tokens.
     *
     * @return array|null ['in' => float, 'out' => float, 'currency' => string], or null when none are set
     */
    public static function prices(): ?array {
        $in = get_config('local_plumglot', 'priceinput');
        $out = get_config('local_plumglot', 'priceoutput');
        if (!is_numeric($in) && !is_numeric($out)) {
            return null;
        }
        return ['in' => (float)$in, 'out' => (float)$out,
            'currency' => trim((string)get_config('local_plumglot', 'currency')) ?: 'USD'];
    }

    /**
     * Starts translating after the person has seen the estimate.
     *
     * @param \stdClass $job
     */
    public static function start_translating(\stdClass $job): void {
        if ($job->status !== 'estimate') {
            return;
        }
        self::update($job, ['status' => 'translating']);
        self::queue($job->id);
    }

    /**
     * Adds what the engine used since the last call to the job's figures.
     *
     * @param \stdClass $job
     * @param \local_plumglot\engine\base $engine
     */
    private static function add_usage(\stdClass $job, \local_plumglot\engine\base $engine): void {
        global $DB;
        $new = $engine->take_usage();
        if (!$new) {
            return;
        }
        // Read again: the review page may have translated single texts in the meantime.
        $costs = json_decode((string)$DB->get_field(self::TABLE, 'costs', ['id' => $job->id]), true) ?: [];
        foreach (['requests', 'unreported', 'in', 'out'] as $k) {
            $costs[$k] = ($costs[$k] ?? 0) + ($new[$k] ?? 0);
        }
        foreach ($new['models'] ?? [] as $model => $n) {
            $costs['models'][$model] = ($costs['models'][$model] ?? 0) + $n;
        }
        self::update($job, ['costs' => json_encode($costs)]);
    }

    /**
     * Writes the translations into a copy of the backup and restores it as a new course.
     *
     * @param \stdClass $job
     */
    private static function build(\stdClass $job): void {
        global $CFG, $DB;
        // Some restore steps use backup classes too; cron happens to load them, a web request does not.
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        // Work on a copy, so the job can be built again if something fails.
        if (!is_dir(self::dir($job))) {
            throw new \moodle_exception('error_workcopy', 'local_plumglot');
        }
        if ($n = self::mark_too_long($job)) {
            throw new \moodle_exception($n === 1 ? 'error_toolong1' : 'error_toolong', 'local_plumglot', '', $n);
        }
        $buildid = $job->backupid . '_build' . random_string(4);
        $builddir = make_backup_temp_directory($buildid);
        self::copy_dir(self::dir($job), $builddir);
        self::fill($builddir);

        $translations = $DB->get_records_select_menu(
            self::STRTABLE,
            "jobid = ? AND status <> 'failed' AND target IS NOT NULL",
            [$job->id],
            '',
            'skey, target'
        );
        $walker = new backup_walker($builddir, !empty($job->scorm));
        $h5plang = self::h5p_language($job->targetlang);
        $walker->walk(function ($key, $text) use ($translations) {
            $t = $translations[$key] ?? null;
            return ($t !== null && trim($t) !== '') ? $t : null;
        }, $h5plang);
        $walker->set_course_info($job->fullname, $job->shortname, $job->setlang ? $job->targetlang : null);
        $walker->save();

        // After a review of an already created course, replace its contents but keep its enrolments and groups.
        $update = $job->newcourseid && $DB->record_exists('course', ['id' => $job->newcourseid]);
        if ($update) {
            $courseid = (int)$job->newcourseid;
            $target = \backup::TARGET_EXISTING_DELETING;
        } else {
            $courseid = \restore_dbops::create_new_course($job->fullname, $job->shortname, $job->categoryid);
            $target = \backup::TARGET_NEW_COURSE;
        }
        try {
            $rc = new \restore_controller(
                $buildid,
                $courseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $job->userid,
                $target
            );
            if ($update) {
                // The restore empties the course first; keep who is enrolled and their groups.
                foreach (['keep_roles_and_enrolments', 'keep_groups_and_groupings'] as $name) {
                    $rc->get_plan()->get_setting($name)->set_value(true);
                }
            }
            if (!$rc->execute_precheck()) {
                $errors = $rc->get_precheck_results()['errors'] ?? [];
                if ($errors) {
                    $rc->destroy();
                    throw new \moodle_exception('error_restore', 'local_plumglot', '', implode(' ', $errors));
                }
            }
            $rc->execute_plan();
            $rc->destroy();
        } catch (\Throwable $e) {
            if (!$update) {
                // Do not leave an empty course behind; a retry creates a new one.
                delete_course($courseid, false);
            }
            throw $e;
        } finally {
            fulldelete($builddir);
        }
        $fields = ['id' => $courseid, 'fullname' => $job->fullname, 'shortname' => $job->shortname];
        if (!$update) {
            $fields['visible'] = 0;
        }
        $DB->update_record('course', (object)$fields);
        rebuild_course_cache($courseid, true);
        question_scope::fix_references($courseid);
        $DB->set_field_select(self::STRTABLE, 'coursehash', null, 'jobid = ? AND coursehash IS NOT NULL', [$job->id]);
        $fields = ['status' => 'done', 'newcourseid' => $courseid];
        if ($report = json_decode((string)$job->report, true)) {
            $report['cmmap'] = report::map_cms($report['order'], $courseid);
            $failures = $walker->rise_failures();
            foreach ($report['kept'] as &$item) {
                // A later update can work again, for example after a text was corrected.
                if ($item['kind'] === 'risetest' || !empty($item['risefailed'])) {
                    $failed = isset($failures[$item['cm']]);
                    $item = ['kind' => $failed ? 'scormreason' : 'risetest', 'name' => $failures[$item['cm']] ?? '',
                        'risefailed' => $failed] + $item;
                }
            }
            unset($item);
            if ($update) {
                // The course has new contents: what people did there is gone, so it is to do again. Ignored stays ignored.
                $report['ticks'] = array_filter($report['ticks'] ?? [], fn($t) => !empty($t['skip']));
            }
            $fields['report'] = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        self::update($job, $fields);
    }

    /**
     * Content of the files in a backup folder, by content hash, with the name of one file that has it.
     *
     * @param string $dir
     * @return string[] contenthash => file name
     */
    private static function filehashes(string $dir): array {
        $hashes = [];
        $doc = new \DOMDocument();
        if (!is_file("$dir/files.xml") || !$doc->load("$dir/files.xml", LIBXML_PARSEHUGE)) {
            return $hashes;
        }
        foreach ($doc->getElementsByTagName('file') as $f) {
            $hash = $f->getElementsByTagName('contenthash')->item(0)?->textContent;
            $name = (string)$f->getElementsByTagName('filename')->item(0)?->textContent;
            if ($hash && $name !== '.') {
                $hashes[$hash] ??= $name;
            }
        }
        return $hashes;
    }

    /**
     * Puts the content of the files into a backup folder, from the site's files, and marks the backup as one with
     * files. The working copy only has the content that is translated (H5P packages and subtitles).
     *
     * Where the site keeps its files on the same disk, they are linked instead of copied.
     *
     * @param string $dir
     */
    private static function fill(string $dir): void {
        global $DB;
        $fs = get_file_storage();
        $missing = [];

        foreach (self::filehashes($dir) as $hash => $name) {
            $path = "$dir/files/" . substr($hash, 0, 2) . "/$hash";
            if (is_file($path)) {
                continue;
            }
            $recs = $DB->get_records_select('files', 'contenthash = ? AND referencefileid IS NULL', [$hash], 'id', '*', 0, 1);
            if (!$rec = reset($recs)) {
                $missing[] = $name;
                continue;
            }
            check_dir_exists(dirname($path));
            $file = $fs->get_file_instance($rec);
            $system = $fs->get_file_system();
            $linked = false;
            if ($system->is_file_readable_locally_by_storedfile($file)) {
                $linked = @link($system->get_local_path_from_storedfile($file), $path);
            }
            if (!$linked) {
                try {
                    $file->copy_content_to($path);
                } catch (\Throwable $e) {
                    $missing[] = $name;
                }
            }
        }
        $info = file_get_contents("$dir/moodle_backup.xml");
        file_put_contents("$dir/moodle_backup.xml", str_replace(
            '<include_files>0</include_files>',
            '<include_files>1</include_files>',
            $info
        ));
        if ($missing) {
            // Content that is nowhere on the site any more (for example the unpacked files of a SCORM package whose
            // course was deleted; the restore unpacks the package again). The restore skips these files with a warning;
            // the translated course cannot have them either.
            mtrace('Plumglot: files no longer on the site: ' . implode(', ', array_slice($missing, 0, 20)));
        }
    }

    /**
     * Disk space a translation of the course needs for a while: translated H5P packages are written as new files
     * (twice while they are written), plus room for the texts. Videos, pictures and other files are not copied.
     *
     * @param int $courseid
     * @param bool $scorm whether SCORM packages made with Articulate Rise are translated too
     * @return int bytes
     */
    public static function space_needed(int $courseid, bool $scorm = false): int {
        global $DB;
        $context = \context_course::instance($courseid);
        $scormsql = $scorm ? " OR (f.component = 'mod_scorm' AND f.filearea = 'package')" : '';
        $h5p = (int)$DB->get_field_sql(
            "SELECT SUM(filesize) FROM (SELECT DISTINCT f.contenthash, f.filesize
                                          FROM {files} f
                                          JOIN {context} c ON c.id = f.contextid
                                         WHERE (c.id = :ctx OR " . $DB->sql_like('c.path', ':path') . ")
                                           AND (" . $DB->sql_like('f.filename', ':ext', false) . $scormsql . ")) h",
            ['ctx' => $context->id, 'path' => $context->path . '/%', 'ext' => '%.h5p']
        );
        return 2 * $h5p + 200 * 1024 * 1024;
    }

    /**
     * Copies a folder recursively.
     *
     * @param string $from
     * @param string $to
     */
    private static function copy_dir(string $from, string $to): void {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $relative = substr($item->getPathname(), strlen($from) + 1);
            $target = $to . '/' . $relative;
            if ($item->isDir()) {
                check_dir_exists($target);
            } else if (!str_starts_with($relative, 'files/') || !@link($item->getPathname(), $target)) {
                // File contents are never changed in place, so they can be linked. The XML files are rewritten.
                copy($item->getPathname(), $target);
            }
        }
    }

    /**
     * The course to work in for a job: the original, or the translated course when the user may only use that one or the
     * original was deleted.
     *
     * @param \stdClass $job
     * @param string[] $caps any of these capabilities will do
     * @return array [course record, course context]
     */
    public static function access(\stdClass $job, array $caps = ['local/plumglot:translate']): array {
        global $DB;
        $courses = array_filter([$DB->get_record('course', ['id' => $job->courseid]),
            $job->newcourseid ? $DB->get_record('course', ['id' => $job->newcourseid]) : null]);
        if (!$courses) {
            throw new \moodle_exception('invalidcourseid');
        }
        foreach ($courses as $c) {
            $context = \context_course::instance($c->id);
            if (has_any_capability($caps, $context)) {
                return [$c, $context];
            }
        }
        $c = reset($courses);
        return [$c, \context_course::instance($c->id)];
    }

    /**
     * Translates one text again, for example after a check found a problem.
     *
     * @param \stdClass $job
     * @param \stdClass $str the text
     * @return \stdClass the text with its new translation
     */
    public static function translate_again(\stdClass $job, \stdClass $str): \stdClass {
        global $DB;
        $status = $job->status;
        $DB->update_record(self::STRTABLE, (object)['id' => $str->id, 'status' => 'new']);
        // Only this text is new, so only it is sent; the job keeps its state.
        $copy = clone $job;
        $copy->review = 1;
        $new = null;
        try {
            // Someone is waiting for the answer: no pauses and further tries here.
            self::translate($copy, [0]);
            $new = $DB->get_record(self::STRTABLE, ['id' => $str->id]);
        } catch (\Throwable $e) {
            debugging($e->getMessage(), DEBUG_DEVELOPER);
        } finally {
            self::update($job, ['status' => $status]);
        }
        if (!$new || $new->status === 'failed' || $new->status === 'new') {
            // No answer: the text stays as it was.
            $DB->update_record(self::STRTABLE, $str);
            throw new \moodle_exception('focus_again_failed', 'local_plumglot');
        }
        return $new;
    }

    /**
     * Marks items of the report as done or ignored, or puts them back on the to-do list.
     *
     * @param \stdClass $job
     * @param string|string[] $keys
     * @param bool $done false puts them back
     * @param bool $ignored whether they are ignored, not done
     */
    public static function tick(\stdClass $job, string|array $keys, bool $done, bool $ignored = false): void {
        global $DB, $USER;
        // Ticks come in quickly one after another (or from several people): one change at a time.
        $lock = \core\lock\lock_config::get_lock_factory('local_plumglot_tick')->get_lock("job$job->id", 10);
        try {
            // Read the report again: someone else may have ticked items since the page was loaded.
            $job->report = $DB->get_field(self::TABLE, 'report', ['id' => $job->id]);
            $report = json_decode((string)$job->report, true) ?: [];
            foreach ((array)$keys as $key) {
                if ($done) {
                    $report['ticks'][$key] = ['by' => (int)$USER->id, 'at' => time()] + ($ignored ? ['skip' => 1] : []);
                } else {
                    unset($report['ticks'][$key]);
                }
            }
            self::update($job, ['report' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Asks for the new course to be created (after review).
     *
     * @param \stdClass $job
     * @return string|null what has to be put right first; the texts are then marked for checking
     */
    public static function start_build(\stdClass $job): ?string {
        if (!self::may_update($job)) {
            return get_string('error_updatenotallowed', 'local_plumglot');
        }
        if ($n = self::mark_too_long($job)) {
            return get_string($n === 1 ? 'error_toolong1' : 'error_toolong', 'local_plumglot', $n);
        }
        self::update($job, ['status' => 'building', 'errormsg' => null]);
        self::queue($job->id);
        return null;
    }

    /**
     * Whether the current user may replace the contents of the translated course.
     *
     * Access to the original course is not enough for that: the translated course can be in another category.
     *
     * @param \stdClass $job
     * @return bool true also when the job has no translated course yet
     */
    public static function may_update(\stdClass $job): bool {
        $context = $job->newcourseid ? \context_course::instance($job->newcourseid, IGNORE_MISSING) : false;
        return !$context || has_capability('moodle/restore:restorecourse', $context);
    }

    /**
     * Retries a failed job from the step where it stopped.
     *
     * @param \stdClass $job
     */
    public static function retry(\stdClass $job): void {
        global $DB;
        if (!$job->backupid) {
            $status = 'queued';
        } else if (!$job->total) {
            $status = 'extracting';
        } else if ($DB->record_exists(self::STRTABLE, ['jobid' => $job->id, 'status' => 'new'])) {
            $status = 'translating';
        } else {
            $status = 'building';
        }
        self::update($job, ['status' => $status, 'errormsg' => null]);
        // Drop a task that gave up or never ran, so the new one is not skipped as a duplicate.
        $DB->delete_records_select(
            'task_adhoc',
            'classname = ? AND timestarted IS NULL AND ' . $DB->sql_like('customdata', '?'),
            ['\\' . \local_plumglot\task\run_job::class, '%"jobid":' . (int)$job->id . '}%']
        );
        self::queue($job->id);
    }

    /**
     * Translates the texts that failed (for example because the service was busy) once more.
     *
     * The job goes back to review afterwards, also when its course was already created.
     *
     * @param \stdClass $job
     */
    public static function retry_failed(\stdClass $job): void {
        global $DB;
        $DB->set_field(self::STRTABLE, 'status', 'new', ['jobid' => $job->id, 'status' => 'failed']);
        self::update($job, ['status' => 'translating', 'review' => 1, 'errormsg' => null]);
        self::queue($job->id);
    }

    /**
     * Counts per review status, and how many texts differ from the translated course.
     *
     * @param int $jobid
     * @return array
     */
    public static function counts(int $jobid): array {
        global $DB;
        $c = ['ok' => 0, 'check' => 0, 'failed' => 0, 'edited' => 0, 'new' => 0];
        $rows = $DB->get_records_sql("SELECT status, COUNT(1) AS n FROM {" . self::STRTABLE . "}
            WHERE jobid = ? AND (hint IS NULL OR hint <> 'restore') GROUP BY status", [$jobid]);
        foreach ($rows as $r) {
            $c[$r->status] = (int)$r->n;
        }
        $c['changed'] = $DB->count_records_select(self::STRTABLE, 'jobid = ? AND coursehash IS NOT NULL', [$jobid]);
        return $c;
    }

    /**
     * Deletes a job and its temporary files.
     *
     * @param \stdClass $job
     */
    public static function delete(\stdClass $job): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');
        if ($job->backupid) {
            fulldelete(self::dir($job));
        }
        $DB->delete_records(self::STRTABLE, ['jobid' => $job->id]);
        $DB->delete_records(self::TABLE, ['id' => $job->id]);
    }
}
