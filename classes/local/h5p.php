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
 * Finds and replaces the text fields of H5P content, guided by each content type's semantics.
 *
 * Content params are handled as decoded JSON objects (stdClass) so that empty objects
 * survive the round trip.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class h5p {
    /** Field names that never hold learner-facing text. */
    const SKIP_NAMES = ['url', 'path', 'mime', 'copyright', 'license', 'licenseVersion', 'licenseExtras', 'version',
        'author', 'authors', 'source', 'year', 'yearFrom', 'yearTo', 'changes', 'authorComments', 'contentName',
        'subContentId', 'library', 'id', 'href', 'src', 'codec', 'videoId', 'embedCode', 'machineName', 'contentType',
        'defaultLanguage', 'language', 'extraTitle', 'role', 'color', 'backgroundColor', 'fontColor', 'borderColor',
        'width', 'height', 'colorTheme', 'theme', 'action', 'time', 'from', 'to', 'duration', 'x', 'y', 'angle',
        'accessKey', 'behaviour'];

    /** Editor widgets for non-text values. */
    const SKIP_WIDGETS = ['colorSelector', 'none', 'timecode', 'coordinates', 'fontsize'];

    /** @var array|null bundled semantics */
    private static $bundled = null;

    /** @var array machineName => [ "major.minor" => semantics ] */
    private $libs = [];

    /** @var string[] libraries without semantics */
    public $unknown = [];

    /** @var callable visit(string $path, string $text, string $format, string $context, bool $heuristic): ?string */
    private $visit;

    /**
     * Adds semantics of one library version.
     *
     * @param string $machine
     * @param int $major
     * @param int $minor
     * @param mixed $semantics
     */
    public function add_library(string $machine, int $major, int $minor, $semantics): void {
        if (is_array($semantics) && !isset($this->libs[$machine]["$major.$minor"])) {
            $this->libs[$machine]["$major.$minor"] = $semantics;
        }
    }

    /**
     * Field definitions of common content types that come with the plugin.
     *
     * @return array[] "H5P.Name 1.2" => fields
     */
    public static function bundled(): array {
        if (self::$bundled === null) {
            self::$bundled = json_decode(file_get_contents(__DIR__ . '/../../semantics/bundled.json'), true);
        }
        return self::$bundled;
    }

    /**
     * Adds the bundled semantics of common content types (as a fallback).
     */
    public function add_bundled(): void {
        foreach (self::bundled() as $key => $sem) {
            [$name, $ver] = explode(' ', $key);
            if (!isset($this->libs[$name])) {
                [$ma, $mi] = explode('.', $ver);
                $this->add_library($name, (int)$ma, (int)$mi, $sem);
            }
        }
    }

    /**
     * Adds all libraries found inside an opened .h5p package.
     *
     * @param \ZipArchive $zip
     */
    public function add_from_zip(\ZipArchive $zip): void {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (substr_count($name, '/') === 1 && substr($name, -13) === '/library.json') {
                $dir = substr($name, 0, -13);
                $sem = $zip->getFromName("$dir/semantics.json");
                $lib = json_decode((string)$zip->getFromName($name), true);
                if ($sem !== false && is_array($lib) && isset($lib['machineName'])) {
                    $this->add_library(
                        $lib['machineName'],
                        (int)$lib['majorVersion'],
                        (int)$lib['minorVersion'],
                        json_decode($sem, true)
                    );
                }
            }
        }
    }

    /**
     * Semantics for "H5P.Name 1.2", falling back to the closest version.
     *
     * @param string $libstring
     * @return array|null
     */
    public function get_semantics(string $libstring): ?array {
        if (!preg_match('~^(\S+) (\d+)\.(\d+)~', trim($libstring), $m) || empty($this->libs[$m[1]])) {
            return null;
        }
        $versions = $this->libs[$m[1]];
        if (isset($versions["$m[2].$m[3]"])) {
            return $versions["$m[2].$m[3]"];
        }
        uksort($versions, 'version_compare');
        $same = array_filter($versions, fn($k) => explode('.', $k)[0] == $m[2], ARRAY_FILTER_USE_KEY);
        return end($same) ?: end($versions);
    }

    /**
     * Walks the params of a main library and calls visit for every text.
     *
     * @param \stdClass $params decoded content.json
     * @param string $mainlibrary "H5P.Name 1.2"
     * @param string $context human readable location
     * @param callable $visit
     */
    public function walk(\stdClass $params, string $mainlibrary, string $context, callable $visit): void {
        $this->visit = $visit;
        $wrapper = (object)['library' => $mainlibrary, 'params' => $params];
        $this->library_value($wrapper, 'content', $context);
    }

    /**
     * Handles a value of type "library".
     *
     * @param mixed $value
     * @param string $path
     * @param string $ctx
     */
    private function library_value($value, string $path, string $ctx): void {
        if (!($value instanceof \stdClass) || !isset($value->library) || !is_string($value->library)) {
            return;
        }
        $short = str_replace('H5P.', '', explode(' ', $value->library)[0]);
        if (
            isset($value->metadata->title) && is_string($value->metadata->title) && trim($value->metadata->title) !== ''
                && !preg_match('~\.[A-Za-z0-9]{2,4}$~', trim($value->metadata->title))
        ) {
            $new = ($this->visit)("$path.metadata.title", $value->metadata->title, 'text', "$ctx › $short title", false);
            if ($new !== null) {
                $value->metadata->title = $new;
            }
        }
        if (!isset($value->params)) {
            return;
        }
        $sem = $this->get_semantics($value->library);
        if ($sem === null) {
            $this->unknown[$value->library] = true;
            $this->heuristic($value->params, "$path.params", "$ctx › $short");
        } else {
            $this->fields($value->params, $sem, "$path.params", "$ctx › $short");
        }
    }

    /**
     * Walks an object with a list of field definitions.
     *
     * @param mixed $obj
     * @param array $fields
     * @param string $path
     * @param string $ctx
     */
    private function fields(&$obj, array $fields, string $path, string $ctx): void {
        if (!($obj instanceof \stdClass)) {
            return;
        }
        foreach ($fields as $f) {
            $name = $f['name'] ?? null;
            if ($name !== null && property_exists($obj, $name)) {
                $this->field($obj->$name, $f, "$path.$name", "$ctx › $name");
            }
        }
    }

    /**
     * Walks one field value; replaces strings in place.
     *
     * @param mixed $value
     * @param array $f
     * @param string $path
     * @param string $ctx
     */
    private function field(&$value, array $f, string $path, string $ctx): void {
        $type = $f['type'] ?? '';
        if ($type === 'text') {
            if (!is_string($value) || !self::translatable_field($f) || !self::has_words($value)) {
                return;
            }
            $format = (($f['widget'] ?? '') === 'html' || !empty($f['tags'])) ? 'html' : 'text';
            $new = ($this->visit)($path, $value, $format, $ctx, false);
            if ($new !== null) {
                $value = $new;
            }
        } else if ($type === 'group') {
            if (in_array($f['name'] ?? '', ['copyright', 'metadata'])) {
                return;
            }
            $subs = $f['fields'] ?? [];
            if (count($subs) === 1 && !($value instanceof \stdClass && property_exists($value, $subs[0]['name'] ?? ''))) {
                // A group with one field is stored as that field's value.
                $this->field($value, $subs[0], $path, $ctx);
                return;
            }
            $this->fields($value, $subs, $path, $ctx);
        } else if ($type === 'list') {
            if (is_array($value)) {
                foreach ($value as $i => &$item) {
                    $this->field($item, $f['field'] ?? [], "{$path}[$i]", "$ctx " . ($i + 1));
                }
                unset($item);
            }
        } else if ($type === 'library') {
            $this->library_value($value, $path, $ctx);
        }
    }

    /**
     * Cautious walk for content types without semantics.
     *
     * @param mixed $value
     * @param string $path
     * @param string $ctx
     */
    private function heuristic(&$value, string $path, string $ctx): void {
        if ($value instanceof \stdClass) {
            if (
                isset($value->library) && is_string($value->library) && preg_match('~^[\w.]+ \d+\.\d+$~', $value->library)
                    && property_exists($value, 'params')
            ) {
                $this->library_value($value, $path, $ctx);
                return;
            }
            foreach (get_object_vars($value) as $k => $v) {
                if (in_array($k, self::SKIP_NAMES) || $k === 'metadata') {
                    continue;
                }
                $this->heuristic($value->$k, "$path.$k", "$ctx › $k");
            }
        } else if (is_array($value)) {
            foreach ($value as $i => &$v) {
                $this->heuristic($v, "{$path}[$i]", "$ctx " . ($i + 1));
            }
            unset($v);
        } else if (is_string($value) && self::looks_like_prose($value)) {
            $format = preg_match('~</?[a-z][^>]*>~', $value) ? 'html' : 'text';
            $new = ($this->visit)($path, $value, $format, "$ctx (guessed)", true);
            if ($new !== null) {
                $value = $new;
            }
        }
    }

    /**
     * Whether a semantics field holds text for people.
     *
     * @param array $f
     * @return bool
     */
    private static function translatable_field(array $f): bool {
        return !in_array($f['name'] ?? '', self::SKIP_NAMES) && !in_array($f['widget'] ?? '', self::SKIP_WIDGETS)
            && empty($f['regexp']);
    }

    /**
     * Whether a string has letters outside tags and entities.
     *
     * @param string $s
     * @return bool
     */
    public static function has_words(string $s): bool {
        $plain = preg_replace('~<[^>]+>|&[a-z#0-9]+;|@@PLUGINFILE@@\S*~i', ' ', $s);
        return (bool)preg_match('~\pL~u', $plain);
    }

    /**
     * Whether a string of unknown purpose looks like text for people.
     *
     * @param string $s
     * @return bool
     */
    private static function looks_like_prose(string $s): bool {
        $t = trim($s);
        return self::has_words($s)
            && !preg_match('~^[\w.]+ \d+\.\d+$~', $t)
            && !preg_match('~^#[0-9a-fA-F]{3,8}$~', $t)
            && !preg_match('~^[\w.-]+/[\w./-]+$~', $t)
            && !preg_match('~^https?://\S+$~', $t)
            && !preg_match('~^[0-9a-f]{8}-[0-9a-f]{4}-~', $t)
            && !preg_match('~^[a-z]+([A-Z][a-z]+)+$~', $t);
    }

    /**
     * Walks (and optionally rewrites) an .h5p file.
     *
     * The package is only read, unless something changed. Large media inside the package are never loaded into memory.
     *
     * @param string $filepath path to the .h5p file; rewritten in place when something changed, unless $writeto is given
     * @param string $context
     * @param callable $visit
     * @param string|null $language language code to set in h5p.json when writing
     * @param string|null $writeto where to write the changed package, leaving $filepath as it is
     * @return bool whether the file was changed
     */
    public static function process_file(
        string $filepath,
        string $context,
        callable $visit,
        ?string $language = null,
        ?string $writeto = null
    ): bool {
        $zip = new \ZipArchive();
        if ($zip->open($filepath, $writeto ? \ZipArchive::RDONLY : 0) !== true) {
            throw new \moodle_exception('invalidfile');
        }
        $h5pjson = json_decode((string)$zip->getFromName('h5p.json'));
        $content = json_decode((string)$zip->getFromName('content/content.json'));
        if (!$h5pjson || !($content instanceof \stdClass)) {
            $zip->close();
            throw new \moodle_exception('invalidfile');
        }
        $walker = new self();
        $walker->add_from_zip($zip);
        $walker->add_bundled();
        $main = $h5pjson->mainLibrary ?? '';
        $mainlib = "$main 1.0";
        foreach ($h5pjson->preloadedDependencies ?? [] as $dep) {
            if (($dep->machineName ?? '') === $main) {
                $mainlib = "$main {$dep->majorVersion}.{$dep->minorVersion}";
            }
        }
        $changed = false;
        $wrapped = function ($path, $text, $format, $ctx, $heuristic) use ($visit, &$changed) {
            $new = $visit($path, $text, $format, $ctx, $heuristic);
            if ($new !== null && $new !== $text) {
                $changed = true;
                return $new;
            }
            return null;
        };
        if (isset($h5pjson->title) && is_string($h5pjson->title) && self::has_words($h5pjson->title)) {
            $new = $wrapped('h5p.title', $h5pjson->title, 'text', "$context › title", false);
            if ($new !== null) {
                $h5pjson->title = $new;
            }
        }
        $walker->walk($content, $mainlib, $context, $wrapped);
        // Subtitles of H5P videos (for example Interactive Video text tracks) are files inside the package.
        $tracks = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'content/') && subtitles::is_subtitle($name)) {
                $data = (string)$zip->getFromName($name);
                $new = [];
                foreach (subtitles::cues($data) as $n => $text) {
                    $where = "$context › " . get_string('subtitles', 'local_plumglot');
                    $t = $wrapped("file:$name::cue[$n]", $text, 'text', $where, false);
                    if ($t !== null) {
                        $new[$n] = $t;
                    }
                }
                if ($new) {
                    $tracks[$name] = subtitles::rebuild($data, $new);
                }
            }
        }
        if ($changed && $writeto) {
            $zip->close();
            copy($filepath, $writeto);
            $zip = new \ZipArchive();
            if ($zip->open($writeto) !== true) {
                throw new \moodle_exception('invalidfile');
            }
        }
        if ($changed) {
            foreach ($tracks as $name => $data) {
                $zip->addFromString($name, $data);
            }
            if ($language) {
                $h5pjson->language = $language;
                if (isset($h5pjson->defaultLanguage)) {
                    $h5pjson->defaultLanguage = $language;
                }
            }
            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
            $zip->addFromString('h5p.json', json_encode($h5pjson, $flags | JSON_PRETTY_PRINT));
            $zip->addFromString('content/content.json', json_encode($content, $flags));
        }
        $zip->close();
        return $changed;
    }
}
