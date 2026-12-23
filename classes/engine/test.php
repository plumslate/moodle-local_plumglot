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

namespace local_plumglot\engine;

/**
 * Test engine: marks every piece of text with ⟪ ⟫ and leaves markup and placeholders alone.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class test extends base {
    #[\Override]
    public function translate(array $items, string $instructions, string $extra, int $contextid, int $userid): array {
        $out = [];
        // Tags, entities, file links, placeholders and markers stay as they are.
        $split = '~(<[^>]+>|&[#a-zA-Z0-9]+;|@@PLUGINFILE@@\S*|\{[^}]*\}|\[\[\d+\]\]|(?<![\w@])@\w+|(?<![\w:/]):\w+'
            . '|\*|%s|\||r>>>>>|\~|#|=)~u';
        foreach ($items as $item) {
            $parts = preg_split($split, $item['text'], -1, PREG_SPLIT_DELIM_CAPTURE);
            $res = '';
            foreach ($parts as $p) {
                if ($p !== '' && preg_match('~\pL~u', $p) && !preg_match('~^(<|&|@@|\{|\[\[|@|:|r>>>>>)~', $p)) {
                    $core = trim($p);
                    $lead = substr($p, 0, strpos($p, $core));
                    $trail = substr($p, strlen($lead) + strlen($core));
                    $res .= $lead . '⟪' . $core . '⟫' . $trail;
                } else {
                    $res .= $p;
                }
            }
            $out[$item['id']] = $res;
        }
        usleep(300000); // Behave a bit like a real service, so the progress page can be seen working.
        // Roughly what a real service would count: about four characters a token.
        $this->record(
            (int)ceil((strlen($instructions) + strlen(json_encode($items))) / 4),
            (int)ceil(strlen(json_encode($out)) / 4),
            'test'
        );
        return $out;
    }
}
