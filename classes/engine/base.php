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
 * A translation engine takes a batch of texts and returns their translations.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {
    /** @var array what the requests since the last take_usage() used */
    protected $usage = [];

    /**
     * Notes what one request used, as the service reported it.
     *
     * @param int|null $input tokens sent, null when the service did not say
     * @param int|null $output tokens received, null when the service did not say
     * @param string|null $model
     */
    protected function record(?int $input, ?int $output, ?string $model): void {
        $u = &$this->usage;
        $u['requests'] = ($u['requests'] ?? 0) + 1;
        if ($input === null && $output === null) {
            $u['unreported'] = ($u['unreported'] ?? 0) + 1;
        } else {
            $u['in'] = ($u['in'] ?? 0) + (int)$input;
            $u['out'] = ($u['out'] ?? 0) + (int)$output;
        }
        if ($model) {
            $u['models'][$model] = ($u['models'][$model] ?? 0) + 1;
        }
    }

    /**
     * Returns what was used since the last call, and starts counting again.
     *
     * @return array with requests, unreported, in, out, models
     */
    public function take_usage(): array {
        $u = $this->usage;
        $this->usage = [];
        return $u;
    }

    /**
     * Translates a batch.
     *
     * @param array $items list of ['id' => string, 'format' => string, 'where' => string, 'text' => string]
     * @param string $instructions system instructions
     * @param string $extra extra note for this request
     * @param int $contextid context the texts belong to
     * @param int $userid user who started the translation
     * @return array id => translation
     */
    abstract public function translate(array $items, string $instructions, string $extra, int $contextid, int $userid): array;

    /**
     * Whether the engine can be used now; returns an error message or null.
     *
     * @return string|null
     */
    public function unavailable(): ?string {
        return null;
    }

    /**
     * The engine configured for this site.
     *
     * @return base
     */
    public static function make(): base {
        $name = get_config('local_plumglot', 'engine') ?: 'ai';
        return match ($name) {
            'test' => new test(),
            default => new ai(),
        };
    }

    /**
     * The user message for a batch.
     *
     * @param array $items
     * @param string $extra
     * @return string
     */
    protected static function message(array $items, string $extra): string {
        $msg = "Translate these items. Answer with JSON only, in this form: "
            . "{\"translations\": [{\"id\": \"...\", \"text\": \"...\"}]}\n\n"
            . json_encode(['items' => array_values($items)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $extra ? "$msg\n\n$extra" : $msg;
    }

    /**
     * Reads the JSON answer.
     *
     * @param string $text
     * @return array id => translation
     */
    protected static function parse(string $text): array {
        // Remove a Markdown code fence around the JSON.
        $fence = str_repeat(chr(96), 3);
        $text = trim(preg_replace('~^' . $fence . '(?:json)?|' . $fence . '$~m', '', trim($text)));
        $data = json_decode($text, true);
        if (!is_array($data) && preg_match('~\{.*\}~s', $text, $m)) {
            $data = json_decode($m[0], true);
        }
        if (!is_array($data)) {
            throw new \moodle_exception('error_engine', 'local_plumglot', '', 'the answer was not JSON');
        }
        $out = [];
        foreach ($data['translations'] ?? [] as $t) {
            if (isset($t['id'], $t['text']) && is_string($t['text'])) {
                $out[(string)$t['id']] = $t['text'];
            }
        }
        return $out;
    }
}
