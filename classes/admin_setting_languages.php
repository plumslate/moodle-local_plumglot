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

namespace local_plumglot;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Setting with a list of language codes. Codes that Moodle does not know are refused: they would silently leave
 * people without a language to choose.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_languages extends \admin_setting_configtext {
    /**
     * The codes in a text such as "de, fr".
     *
     * @param string $text
     * @return string[]
     */
    public static function codes(string $text): array {
        return array_values(array_unique(preg_split('~[\s,;]+~', strtolower($text), -1, PREG_SPLIT_NO_EMPTY)));
    }

    #[\Override]
    public function validate($data) {
        $manager = get_string_manager();
        $known = $manager->get_list_of_languages('en') + $manager->get_list_of_translations(true);
        $unknown = array_filter(self::codes((string)$data), fn($code) => !isset($known[$code]));
        if ($unknown) {
            return get_string('allowedlangs_unknown', 'local_plumglot', implode(', ', $unknown));
        }
        return parent::validate($data);
    }
}
