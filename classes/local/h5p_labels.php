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
 * Names for the texts of H5P content that people understand, made from the place of the text in the content.
 *
 * "H5P › MultiChoice › answers 1 › text" becomes "Answer 1". The names of single fields are the ones the H5P editor shows.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class h5p_labels {
    /** Items of lists that help to find a text, and the strings that name them. */
    const LIST_NAMES = [
        'slides' => 'h5p_slide', 'chapters' => 'h5p_page', 'questions' => 'h5p_question', 'choices' => 'h5p_question',
        'cards' => 'h5p_card', 'dialogs' => 'h5p_card', 'elements' => 'h5p_element', 'items' => 'h5p_item',
        'panels' => 'h5p_panel', 'answers' => 'h5p_answer', 'pages' => 'h5p_page', 'interactions' => 'h5p_interaction',
        'content' => 'h5p_part', 'steps' => 'h5p_step', 'tasks' => 'h5p_task', 'paragraphs' => 'h5p_paragraph',
        'words' => 'h5p_word', 'dropZones' => 'h5p_dropzone', 'hotspots' => 'h5p_hotspot', 'keywords' => 'h5p_keyword',
        'summaries' => 'h5p_group', 'summary' => 'h5p_statement', 'bookmarks' => 'h5p_bookmark',
        'videoTrack' => 'h5p_subtitles',
    ];

    /** Groups of fields that only hold the texts of buttons and messages. */
    const UI_GROUPS = ['UI', 'l10n', 'i10n', 'confirmCheck', 'confirmRetry', 'override', 'a11y'];

    /** @var array[]|null fields of the known content types, by name without "H5P." */
    private static $types = null;

    /**
     * Name of a text, and whether it belongs to the buttons and messages of the content type.
     *
     * @param string $field where the text is, as h5p::walk() gives it
     * @return array [string name, bool whether it is a button or message]
     */
    public static function get(string $field): array {
        $crumbs = array_values(array_filter(explode(' › ', preg_replace('~ \(guessed\)$~', '', $field)), fn($c) => $c !== ''));
        if (($crumbs[0] ?? '') === 'H5P') {
            array_shift($crumbs);
        }
        $places = [];
        $last = '';
        $isanswer = false;
        $fields = null;
        $common = false;
        $label = '';
        foreach ($crumbs as $i => $crumb) {
            preg_match('~^(.*?)(?: (\d+))?$~u', $crumb, $m);
            $name = $m[1];
            $number = $m[2] ?? '';
            if (str_ends_with($crumb, ' title')) {
                // The title of a part, as its author sees it in the list of parts.
                $label = get_string('field_title', 'local_plumglot');
                break;
            }
            if (isset(self::types()[$name]) && self::find($fields, $name) === null) {
                $fields = self::types()[$name];
                $label = self::words($name);
                continue;
            }
            $f = self::find($fields, $name);
            $common = $common || !empty($f['common']) || in_array($name, self::UI_GROUPS)
                || preg_match('~Button(Text|Label)?$|^(a11y|scoreBarLabel|solutionLabel|tipLabel)~', $name);
            $label = trim((string)($f['label'] ?? '')) ?: self::words($name);
            [$f, $common] = self::unwrap($f, $crumbs[$i + 1] ?? '', $number !== '', $common);
            $label = $number !== '' && !empty($f['label']) ? trim($f['label']) : $label;
            if ($number !== '' && isset(self::LIST_NAMES[$name])) {
                $last = get_string(self::LIST_NAMES[$name], 'local_plumglot');
                $isanswer = $name === 'answers';
                $places[] = get_string('h5p_numbered', 'local_plumglot', (object)['name' => $last, 'number' => $number]);
                $label = '';
            }
            $fields = $f['fields'] ?? null;
        }
        // The place "Answer 1" says enough: its text is what everyone expects there.
        if ($isanswer && in_array($label, ['Text', 'Alternative']) || $label === $last) {
            $label = '';
        }
        // The outermost place and the closest one are enough to find it.
        $parts = count($places) > 2 ? [reset($places), end($places)] : $places;
        if ($label !== '') {
            $parts[] = $label;
        }
        return [implode(' › ', $parts) ?: 'H5P', (bool)$common];
    }

    /**
     * Goes from a list to its items, and from a group with one field to that field, which is how H5P stores them.
     *
     * @param array|null $f
     * @param string $next the next part of the place
     * @param bool $isitem whether this is one item of a list
     * @param bool $common
     * @return array [field or null, bool whether it is a button or message]
     */
    private static function unwrap(?array $f, string $next, bool $isitem, bool $common): array {
        while ($f) {
            $common = $common || !empty($f['common']);
            $subs = $f['fields'] ?? [];
            if (($f['type'] ?? '') === 'list' && $isitem) {
                $f = $f['field'] ?? null;
                $isitem = false;
            } else if (($f['type'] ?? '') === 'group' && count($subs) === 1 && ($subs[0]['name'] ?? '') !== $next) {
                $f = $subs[0];
            } else {
                break;
            }
        }
        return [$f, $common];
    }

    /**
     * The field with this name.
     *
     * @param array|null $fields
     * @param string $name
     * @return array|null
     */
    private static function find(?array $fields, string $name): ?array {
        foreach ($fields ?? [] as $f) {
            if (($f['name'] ?? null) === $name) {
                return $f;
            }
        }
        return null;
    }

    /**
     * "taskDescription" in words: "Task description".
     *
     * @param string $name
     * @return string
     */
    private static function words(string $name): string {
        return ucfirst(\core_text::strtolower(trim(preg_replace('~(?<=[a-z])(?=[A-Z])|_~', ' ', $name))));
    }

    /**
     * Fields of the content types that Plumglot knows.
     *
     * @return array[]
     */
    private static function types(): array {
        if (self::$types === null) {
            self::$types = [];
            foreach (h5p::bundled() as $key => $fields) {
                self::$types[str_replace('H5P.', '', explode(' ', $key)[0])] = $fields;
            }
        }
        return self::$types;
    }
}
