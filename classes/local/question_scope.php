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

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Keeps translated questions inside the new course.
 *
 * A course backup also holds question categories from shared banks that the course uses: the site and course
 * category banks (Moodle 4.x) or question banks of other courses (Moodle 5.x). Restoring those as they are can
 * write translated questions into the shared bank, and the whole shared category is copied and translated even
 * if the course uses one question of it. Before anything is translated this class
 *
 *  - removes questions of shared categories that no activity of the course uses (a category drawn from by random
 *    questions is kept whole), and drops shared categories left empty;
 *  - moves the remaining shared categories into the course, so the restore creates translated copies in the new
 *    course (on Moodle 5.x it puts them into a question bank of the new course);
 *  - after the restore, points random questions at those copies (fix_references()).
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_scope {
    /** File in the backup folder with what was done, read by the report. */
    const INFO = 'plumglot_questions.json';

    /**
     * Applies the rules to an extracted backup.
     *
     * @param string $dir Extracted backup folder.
     * @return array ['shared' => questions from shared banks copied, 'left' => unused ones left out]
     */
    public static function apply(string $dir): array {
        $result = ['shared' => 0, 'left' => 0];
        $file = "$dir/questions.xml";
        if (!file_exists($file) || !$own = self::own_contexts($dir)) {
            return $result;
        }
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = true;
        $doc->load($file, LIBXML_NONET | LIBXML_PARSEHUGE);
        $xp = new DOMXPath($doc);

        $cats = [];
        foreach ($xp->query('/question_categories/question_category') as $c) {
            $cats[$c->getAttribute('id')] = $c;
        }
        $shared = [];
        foreach ($cats as $id => $c) {
            if (!in_array(self::text($c, 'contextid'), $own['all'], true)) {
                $shared[$id] = $c;
            }
        }
        if (!$shared) {
            return $result;
        }

        [$used, $random] = self::references($dir);
        // Random questions that include subcategories need the whole subtree.
        $whole = [];
        foreach ($random as $catid => $subcats) {
            $whole[$catid] = true;
            if ($subcats) {
                foreach ($cats as $id => $c) {
                    for ($p = $id; $p && isset($cats[$p]); $p = self::text($cats[$p], 'parent')) {
                        if ((string)$p === (string)$catid) {
                            $whole[$id] = true;
                            break;
                        }
                    }
                }
            }
        }

        foreach ($shared as $id => $c) {
            foreach (iterator_to_array($xp->query('question_bank_entries/question_bank_entry', $c)) as $e) {
                if (isset($whole[$id]) || isset($used[$e->getAttribute('id')])) {
                    $result['shared']++;
                } else {
                    $e->parentNode->removeChild($e);
                    $result['left']++;
                }
            }
        }
        // Drop shared categories that are now empty, unless a kept category sits below them.
        $needed = [];
        foreach ($cats as $id => $c) {
            if (
                isset($shared[$id]) && !isset($whole[$id]) &&
                    !$xp->query('question_bank_entries/question_bank_entry', $c)->length
            ) {
                continue;
            }
            for ($p = $id; $p && isset($cats[$p]) && !isset($needed[$p]); $p = self::text($cats[$p], 'parent')) {
                $needed[$p] = true;
            }
        }
        foreach ($shared as $id => $c) {
            if (!isset($needed[$id])) {
                $c->parentNode->removeChild($c);
                unset($shared[$id], $cats[$id]);
            }
        }

        self::move_to_course($dir, $xp, $cats, $shared, $own);
        $doc->save($file);
        file_put_contents("$dir/" . self::INFO, json_encode($result));
        return $result;
    }

    /**
     * What apply() did for a backup folder.
     *
     * @param string $dir
     * @return array
     */
    public static function info(string $dir): array {
        $file = "$dir/" . self::INFO;
        return (file_exists($file) ? json_decode(file_get_contents($file), true) : null) ?: ['shared' => 0, 'left' => 0];
    }

    /**
     * Points random questions of the new course at its own translated categories.
     *
     * On the same site, Moodle keeps random questions pointing at the original category when that category still
     * exists outside the course. The translated copy carries the original stamp with "+tr" added.
     *
     * @param int $courseid New course.
     */
    public static function fix_references(int $courseid): void {
        global $DB;
        $coursectx = \context_course::instance($courseid);
        $ctxids = array_merge([$coursectx->id], $DB->get_fieldset_sql(
            'SELECT id FROM {context} WHERE path LIKE ?',
            [$coursectx->path . '/%']
        ));
        [$in, $params] = $DB->get_in_or_equal($ctxids);
        foreach ($DB->get_records_select('question_set_references', "usingcontextid $in", $params) as $ref) {
            $cond = json_decode($ref->filtercondition, true);
            $catid = $cond['filter']['category']['values'][0] ?? null;
            if (!$catid || !$cat = $DB->get_record('question_categories', ['id' => $catid])) {
                continue;
            }
            if (in_array($cat->contextid, $ctxids)) {
                continue;
            }
            $new = $DB->get_record_select(
                'question_categories',
                "stamp = ? AND contextid $in",
                array_merge([$cat->stamp . '+tr'], $params),
                '*',
                IGNORE_MULTIPLE
            );
            if (!$new) {
                continue;
            }
            $cond['filter']['category']['values'][0] = (int)$new->id;
            $cond['cat'] = "$new->id,$new->contextid";
            $ref->questionscontextid = $new->contextid;
            $ref->filtercondition = json_encode($cond);
            $DB->update_record('question_set_references', $ref);
        }
    }

    /**
     * Moves shared site and course category question categories into the course context.
     *
     * One bank may have only one top category, so the shared top categories are merged into the course's one.
     *
     * @param string $dir
     * @param DOMXPath $xp
     * @param DOMElement[] $cats
     * @param DOMElement[] $shared
     * @param array $own
     */
    private static function move_to_course(string $dir, DOMXPath $xp, array $cats, array $shared, array $own): void {
        $move = $shared;
        if (!$move) {
            return;
        }
        $top = null;
        foreach ($cats as $id => $c) {
            if (!isset($shared[$id]) && self::text($c, 'contextid') === $own['course'] && !self::text($c, 'parent')) {
                $top = $id;
            }
        }
        $catmap = [];
        foreach ($move as $id => $c) {
            if (self::text($c, 'parent')) {
                continue;
            }
            if ($top === null) {
                $top = $id;
                continue;
            }
            // Merge this top category into the course top category.
            foreach ($cats as $child) {
                if (self::text($child, 'parent') === (string)$id) {
                    self::set($child, 'parent', $top);
                }
            }
            $catmap[$id] = $top;
            $c->parentNode->removeChild($c);
            unset($move[$id]);
        }
        $contextmap = [];
        foreach ($move as $c) {
            $contextmap[self::text($c, 'contextid')] = $own['course'];
            self::set($c, 'contextid', $own['course']);
            self::set($c, 'contextlevel', CONTEXT_COURSE);
            self::set($c, 'contextinstanceid', $own['courseid']);
        }
        // Random questions point to a category and its context.
        foreach (glob("$dir/activities/*/*.xml") as $file) {
            if (strpos(file_get_contents($file), '<question_set_reference') === false) {
                continue;
            }
            $doc = new DOMDocument();
            $doc->preserveWhiteSpace = true;
            $doc->load($file, LIBXML_NONET | LIBXML_PARSEHUGE);
            foreach ($doc->getElementsByTagName('question_set_reference') as $ref) {
                $ctx = self::text($ref, 'questionscontextid');
                if (isset($contextmap[$ctx])) {
                    self::set($ref, 'questionscontextid', $contextmap[$ctx]);
                }
                $cond = json_decode(self::text($ref, 'filtercondition'), true);
                $old = $cond['filter']['category']['values'][0] ?? $cond['questioncategoryid'] ?? null;
                if ($old !== null && isset($catmap[$old])) {
                    if (isset($cond['filter'])) {
                        $cond['filter']['category']['values'][0] = (int)$catmap[$old];
                    } else {
                        $cond['questioncategoryid'] = (int)$catmap[$old];
                    }
                    self::set($ref, 'filtercondition', json_encode($cond));
                }
            }
            $doc->save($file);
        }
    }

    /**
     * Context ids that belong to the course in the backup.
     *
     * @param string $dir
     * @return array|null ['course' => id, 'courseid' => id, 'all' => [ids]]
     */
    private static function own_contexts(string $dir): ?array {
        $head = @file_get_contents("$dir/course/course.xml", false, null, 0, 500);
        if (!$head || !preg_match('~<course id="(\d+)" contextid="(\d+)"~', $head, $m)) {
            return null;
        }
        $own = ['course' => $m[2], 'courseid' => $m[1], 'all' => [$m[2]]];
        foreach (glob("$dir/activities/*", GLOB_ONLYDIR) as $act) {
            $name = preg_replace('~_\d+$~', '', basename($act));
            $head = @file_get_contents("$act/$name.xml", false, null, 0, 500);
            if ($head && preg_match('~<activity [^>]*contextid="(\d+)"~', $head, $m)) {
                $own['all'][] = $m[1];
            }
        }
        return $own;
    }

    /**
     * Questions the activities use directly, and categories random questions draw from.
     *
     * @param string $dir
     * @return array [[bankentryid => true], [categoryid => includes subcategories]]
     */
    private static function references(string $dir): array {
        $used = [];
        $random = [];
        foreach (glob("$dir/activities/*/*.xml") as $file) {
            $xml = file_get_contents($file);
            if (strpos($xml, '<question_') === false) {
                continue;
            }
            preg_match_all('~<questionbankentryid>(\d+)</questionbankentryid>~', $xml, $m);
            foreach ($m[1] as $id) {
                $used[$id] = true;
            }
            preg_match_all('~<filtercondition>(.*?)</filtercondition>~s', $xml, $m);
            foreach ($m[1] as $json) {
                $cond = json_decode(htmlspecialchars_decode($json), true) ?: [];
                if (isset($cond['filter']['category']['values'])) {
                    $sub = !empty($cond['filter']['category']['filteroptions']['includesubcategories']);
                    foreach ($cond['filter']['category']['values'] as $catid) {
                        $random[$catid] = ($random[$catid] ?? false) || $sub;
                    }
                } else if (isset($cond['questioncategoryid'])) {
                    $random[$cond['questioncategoryid']] = !empty($cond['includingsubcategories']);
                }
            }
        }
        return [$used, $random];
    }

    /**
     * Text of a child element.
     *
     * @param DOMElement $el
     * @param string $tag
     * @return string
     */
    private static function text(DOMElement $el, string $tag): string {
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->tagName === $tag) {
                return trim($c->textContent);
            }
        }
        return '';
    }

    /**
     * Sets the text of a child element.
     *
     * @param DOMElement $el
     * @param string $tag
     * @param mixed $value
     */
    private static function set(DOMElement $el, string $tag, $value): void {
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->tagName === $tag) {
                $c->textContent = (string)$value;
                return;
            }
        }
    }
}
