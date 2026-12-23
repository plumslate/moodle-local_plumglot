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
 * Uses the site's AI providers (Moodle AI subsystem, "Generate text" action).
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai extends base {
    #[\Override]
    public function unavailable(): ?string {
        if (!class_exists(\core_ai\manager::class)) {
            return get_string('noaiprovider', 'local_plumglot');
        }
        // A static method in Moodle 4.5, an instance method from 5.0 on.
        $method = new \ReflectionMethod(\core_ai\manager::class, 'is_action_available');
        $available = $method->isStatic()
            ? \core_ai\manager::is_action_available(\core_ai\aiactions\generate_text::class)
            : \core\di::get(\core_ai\manager::class)->is_action_available(\core_ai\aiactions\generate_text::class);
        if (!$available) {
            return get_string('noaiprovider', 'local_plumglot');
        }
        return null;
    }

    #[\Override]
    public function translate(array $items, string $instructions, string $extra, int $contextid, int $userid): array {
        $prompt = $instructions . "\n\n" . self::message($items, $extra);
        $action = new \core_ai\aiactions\generate_text(contextid: $contextid, userid: $userid, prompttext: $prompt);
        $manager = \core\di::get(\core_ai\manager::class);
        $response = $manager->process_action($action);
        if (!$response->get_success()) {
            throw new \moodle_exception('error_engine', 'local_plumglot', '', $response->get_errormessage());
        }
        $data = $response->get_response_data();
        $this->record(
            is_numeric($data['prompttokens'] ?? null) ? (int)$data['prompttokens'] : null,
            is_numeric($data['completiontokens'] ?? null) ? (int)$data['completiontokens'] : null,
            ($data['model'] ?? null) ?: self::model_in_use($userid)
        );
        return self::parse($data['generatedcontent'] ?? '');
    }

    /**
     * The model of the provider that answered the user's last text request.
     *
     * Moodle 4.5 does not return the model with the answer; the provider's settings name it.
     *
     * @param int $userid
     * @return string|null
     */
    private static function model_in_use(int $userid): ?string {
        global $DB;
        $where = ['userid' => $userid, 'actionname' => 'generate_text'];
        $last = $DB->get_records('ai_action_register', $where, 'id DESC', '*', 0, 1);
        $last = reset($last);
        if (!$last || empty($last->provider)) {
            return null;
        }
        return get_config($last->provider, 'action_generate_text_model') ?: null;
    }
}
