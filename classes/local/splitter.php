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
 * Splits very long texts into parts that are translated one by one.
 *
 * HTML is only cut between top-level elements, so every part is well-formed on its own. Plain text is cut
 * between paragraphs. A text that cannot be cut safely stays whole.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class splitter {
    /** Texts longer than this (in bytes) are split. */
    const LIMIT = 6000;

    /** Elements that never have a closing tag. */
    const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /**
     * Cuts a text into parts.
     *
     * @param string $text
     * @param string $format 'html' or 'text'
     * @return string[] Parts that join back to $text; one part if it is short or cannot be cut.
     */
    public static function split(string $text, string $format): array {
        if (strlen($text) <= self::LIMIT) {
            return [$text];
        }
        $cuts = $format === 'html' ? self::html_cuts($text) : self::text_cuts($text);
        $parts = [];
        $start = 0;
        $last = 0;
        foreach ($cuts as $cut) {
            if ($cut - $start > self::LIMIT && $last > $start) {
                $parts[] = substr($text, $start, $last - $start);
                $start = $last;
            }
            $last = $cut;
        }
        if (strlen($text) - $start > self::LIMIT && $last > $start && $last < strlen($text)) {
            $parts[] = substr($text, $start, $last - $start);
            $start = $last;
        }
        $parts[] = substr($text, $start);
        return array_values(array_filter($parts, fn($p) => $p !== ''));
    }

    /**
     * Positions right after a top-level element ends.
     *
     * @param string $html
     * @return int[]
     */
    private static function html_cuts(string $html): array {
        $cuts = [];
        $depth = 0;
        if (
            !preg_match_all(
                '~<(/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(/?)>|<!--.*?-->~s',
                $html,
                $m,
                PREG_OFFSET_CAPTURE | PREG_SET_ORDER
            )
        ) {
            return [];
        }
        foreach ($m as $tag) {
            if (!isset($tag[2]) || $tag[2][0] === '') {
                continue; // Comment.
            }
            $name = strtolower($tag[2][0]);
            $end = $tag[0][1] + strlen($tag[0][0]);
            if ($tag[1][0] === '/') {
                $depth = max(0, $depth - 1);
            } else if ($tag[3][0] !== '/' && !in_array($name, self::VOID)) {
                $depth++;
                continue;
            }
            if ($depth === 0) {
                $cuts[] = $end;
            }
        }
        return $cuts;
    }

    /**
     * Positions after blank lines.
     *
     * @param string $text
     * @return int[]
     */
    private static function text_cuts(string $text): array {
        preg_match_all('~\R\s*\R~', $text, $m, PREG_OFFSET_CAPTURE);
        return array_map(fn($x) => $x[1] + strlen($x[0]), $m[0]);
    }
}
