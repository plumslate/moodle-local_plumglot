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
 * Checks that a translation kept everything that must not change.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checker {
    /** Tag pattern. */
    const TAG = '~</?([a-zA-Z][a-zA-Z0-9]*)\b[^>]*>~';

    /** @var array Placeholder patterns that must survive exactly. */
    const TOKENS = [
        'pluginfile' => '~@@PLUGINFILE@@[^\s"\'<>]*~',
        'moodleplaceholder' => '~\{\$a(?:->\w+)?\}~',
        'mlang' => '~\{mlang[^}]*\}~i',
        'clozegap' => '~\{#\d+\}~',
        'ddgap' => '~\[\[\d+\]\]~',
        'template' => '~\{\{\s*[\w.]+\s*\}\}~',
        'printf' => '~%(?:\d+\$)?[sdf]~',
        'h5p' => '~(?<![\w@])@[a-zA-Z][a-zA-Z0-9_]*|(?<![\w:/])(?::[a-zA-Z][a-zA-Z0-9_]*)(?![\w/])~',
    ];


    /**
     * Compares source and translation.
     *
     * @param string $source
     * @param string $target
     * @param string $hint
     * @param int|null $max most characters that fit, from max_length()
     * @return string[] problems, empty if fine
     */
    public static function check(string $source, string $target, string $hint = '', ?int $max = null): array {
        $problems = [];
        if ($max && ($n = \core_text::strlen($target)) > $max) {
            $problems[] = get_string('problem_toolong', 'local_plumglot', (object)['n' => $n, 'max' => $max]);
        }
        if (trim($target) === '') {
            return [get_string('problem_empty', 'local_plumglot')];
        }
        if (strpos($source, '<') !== false) {
            array_push($problems, ...self::formatting($source, $target));
            if (self::urls($source) != self::urls($target)) {
                $problems[] = get_string('problem_links', 'local_plumglot');
            }
        }
        $plainsrc = self::plain($source);
        $plaintgt = self::plain($target);
        foreach (self::TOKENS as $name => $rx) {
            $a = self::matches($rx, $name === 'h5p' ? $plainsrc : $source);
            if (!$a) {
                continue;
            }
            $b = self::matches($rx, $name === 'h5p' ? $plaintgt : $target);
            if ($name === 'mlang') {
                $norm = fn($x) => strtolower(str_replace(' ', '', $x));
                $a = array_map($norm, $a);
                $b = array_map($norm, $b);
            }
            sort($a);
            sort($b);
            if ($a !== $b) {
                $missing = array_slice(array_values(array_diff($a, $b)), 0, 3);
                $problems[] = get_string('problem_placeholder', 'local_plumglot', (object)[
                    'kind' => get_string('placeholder_' . $name, 'local_plumglot'),
                    'list' => $missing ? ': ' . implode(', ', $missing) : '',
                ]);
            }
        }
        $sa = substr_count($source, '*');
        if ($sa >= 2 && $sa !== substr_count($target, '*')) {
            $problems[] = get_string('problem_h5pmarkers', 'local_plumglot');
        }
        if (preg_match_all('~\{\d*:[A-Z_]+:~', $source, $m)) {
            preg_match_all('~\{\d*:[A-Z_]+:~', $target, $n);
            if ($m[0] != $n[0] || substr_count($source, '~') !== substr_count($target, '~')) {
                $problems[] = get_string('problem_cloze', 'local_plumglot');
            }
        }
        if ($hint === 'feedback-presentation' && substr_count($source, '|') !== substr_count($target, '|')) {
            $problems[] = get_string('problem_options', 'local_plumglot');
        }
        $ls = \core_text::strlen(trim(strip_tags($source)));
        $lt = \core_text::strlen(trim(strip_tags($target)));
        if ($ls > 40 && ($lt > $ls * 3.5 || $lt < $ls * 0.25)) {
            $problems[] = get_string('problem_length', 'local_plumglot');
        }
        return $problems;
    }

    /**
     * Differences in formatting, in words that say what the reader sees.
     *
     * @param string $source
     * @param string $target
     * @return string[]
     */
    private static function formatting(string $source, string $target): array {
        $a = self::tags($source);
        $b = self::tags($target);
        $kinds = ['bold' => ['b', 'strong'], 'italic' => ['i', 'em'], 'linktext' => ['a'], 'picture' => ['img'],
            'heading' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'list' => ['ul', 'ol', 'li'], 'paragraphs' => ['p', 'br', 'div'],
            'table' => ['table', 'thead', 'tbody', 'tr', 'td', 'th']];
        $found = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $tag) {
            if (($a[$tag] ?? 0) !== ($b[$tag] ?? 0)) {
                $kind = 'tags';
                foreach ($kinds as $k => $tags) {
                    $kind = in_array($tag, $tags) ? $k : $kind;
                }
                $found[$kind] = true;
            }
        }
        if (isset($found['bold']) && self::boldshare($target) > self::boldshare($source) + 0.2) {
            unset($found['bold']);
            $found = ['boldmore' => true] + $found;
        }
        return array_map(fn($k) => get_string("problem_$k", 'local_plumglot'), array_keys($found));
    }

    /**
     * How much of a text a browser would show in bold, from 0 to 1.
     *
     * @param string $html
     * @return float
     */
    private static function boldshare(string $html): float {
        $doc = new \DOMDocument();
        if (!@$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_NONET)) {
            return 0;
        }
        $xpath = new \DOMXPath($doc);
        $length = fn($query) => array_sum(array_map(
            fn($n) => \core_text::strlen(trim($n->nodeValue)),
            iterator_to_array($xpath->query($query))
        ));
        return $length('//text()[ancestor::b or ancestor::strong]') / max(1, $length('//text()'));
    }

    /**
     * The most characters Moodle can store for a text, or null when there is no limit to mind.
     *
     * @param string $skey key of the text: file in the backup and path of the element
     * @return int|null
     */
    public static function max_length(string $skey): ?int {
        global $DB;
        [$file, $path] = explode('::', $skey, 2) + [1 => ''];
        $parts = array_map(fn($p) => preg_replace('~\[.*|#.*~', '', $p), explode('/', $path));
        $column = end($parts);
        $parent = $parts[count($parts) - 2] ?? '';
        $tables = [];
        if ($file === 'course/course.xml') {
            $tables = ['course'];
        } else if (str_starts_with($file, 'sections/')) {
            $tables = ['course_sections'];
        } else if ($file === 'questions.xml') {
            $tables = [$parent === 'question' ? 'question' : ($parent === 'question_category' ? 'question_categories' : '')];
        } else if ($file === 'badges.xml') {
            $tables = ['badge'];
        } else if ($parent === 'grade_item' || $parent === 'grade_category') {
            $tables = [$parent === 'grade_item' ? 'grade_items' : 'grade_categories'];
        } else if (preg_match('~^activities/(\w+)_\d+/\1\.xml$~', $file, $m)) {
            // Parts of an activity, such as book chapters, are in a table like book_chapters.
            $list = $parts[count($parts) - 3] ?? '';
            $tables = $parent === $m[1] ? [$m[1]] : ["{$m[1]}_$list", "{$m[1]}_$parent", "{$m[1]}_{$parent}s"];
        }
        $existing = $DB->get_tables();
        foreach (array_filter($tables) as $table) {
            if (isset($existing[$table]) && ($info = $DB->get_columns($table)[$column] ?? null)) {
                return $info->meta_type === 'C' && $info->max_length > 0 ? (int)$info->max_length : null;
            }
        }
        return null;
    }

    /**
     * Whether a translation is too long to be stored.
     *
     * @param \stdClass $str record of a text
     * @return bool
     */
    public static function too_long(\stdClass $str): bool {
        $max = self::max_length($str->skey);
        return $max && \core_text::strlen((string)$str->target) > $max;
    }

    /**
     * Tag name counts.
     * @param string $s
     * @return array
     */
    private static function tags(string $s): array {
        preg_match_all(self::TAG, $s, $m);
        // Two names for the same thing: editors write b where the original has strong.
        $same = ['strong' => 'b', 'em' => 'i', '/strong' => '/b', '/em' => '/i'];
        $c = array_count_values(array_map(fn($t) => $same[strtolower($t)] ?? strtolower($t), $m[1]));
        ksort($c);
        return $c;
    }

    /**
     * URLs used in src/href.
     * @param string $s
     * @return array
     */
    private static function urls(string $s): array {
        preg_match_all('~\b(?:src|href|data|poster)\s*=\s*(["\'])(.*?)\1~is', $s, $m);
        $u = array_map(fn($x) => html_entity_decode($x, ENT_QUOTES | ENT_HTML5), $m[2]);
        sort($u);
        return $u;
    }

    /**
     * Text without tags and e-mail addresses.
     * @param string $s
     * @return string
     */
    private static function plain(string $s): string {
        $s = preg_replace(self::TAG, ' ', $s);
        return preg_replace('~[\w.+-]+@[\w-]+\.[\w.-]+~', '', $s);
    }

    /**
     * All matches.
     * @param string $rx
     * @param string $s
     * @return array
     */
    private static function matches(string $rx, string $s): array {
        preg_match_all($rx, $s, $m);
        return $m[0];
    }
}
