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
 * Reads and rewrites subtitle files (WebVTT and SubRip).
 *
 * Only the cue text changes; numbers, timings, headers, notes and styles stay as they are.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class subtitles {
    /**
     * Whether a file name is a subtitle file.
     *
     * @param string $filename
     * @return bool
     */
    public static function is_subtitle(string $filename): bool {
        return (bool)preg_match('~\.(vtt|srt)$~i', $filename);
    }

    /**
     * Splits a file into blocks separated by blank lines.
     *
     * @param string $data
     * @return string[]
     */
    private static function blocks(string $data): array {
        $data = preg_replace('~^\xEF\xBB\xBF~', '', $data);
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        return preg_split('~\n[ \t]*\n+~', trim($data, "\n"));
    }

    /**
     * Index of the timing line in a block, or null for headers, notes and styles.
     *
     * @param string[] $lines
     * @return int|null
     */
    private static function timing(array $lines): ?int {
        foreach ($lines as $i => $line) {
            if (strpos($line, '-->') !== false) {
                return $i;
            }
        }
        return null;
    }

    /**
     * The cue texts of a file.
     *
     * @param string $data file content
     * @return string[] block index => cue text (lines joined with a line break)
     */
    public static function cues(string $data): array {
        $cues = [];
        foreach (self::blocks($data) as $i => $block) {
            $lines = explode("\n", $block);
            $t = self::timing($lines);
            if ($t === null || preg_match('~^(NOTE|STYLE|REGION)\b~', $lines[0])) {
                continue;
            }
            $text = trim(implode("\n", array_slice($lines, $t + 1)));
            if (backup_walker::has_words(strip_tags($text))) {
                $cues[$i] = $text;
            }
        }
        return $cues;
    }

    /**
     * The file with new cue texts.
     *
     * @param string $data original file content
     * @param string[] $texts block index => new cue text; missing cues stay as they are
     * @return string
     */
    public static function rebuild(string $data, array $texts): string {
        $blocks = self::blocks($data);
        foreach ($blocks as $i => $block) {
            if (!isset($texts[$i])) {
                continue;
            }
            $lines = explode("\n", $block);
            $t = self::timing($lines);
            // A blank line would end the cue early, so translations never contain one.
            $new = preg_replace('~\n[ \t]*\n+~', "\n", trim(str_replace(["\r\n", "\r"], "\n", $texts[$i])));
            $blocks[$i] = implode("\n", array_merge(array_slice($lines, 0, $t + 1), explode("\n", $new)));
        }
        return implode("\n\n", $blocks) . "\n";
    }
}
