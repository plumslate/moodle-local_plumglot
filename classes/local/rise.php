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
 * Finds and replaces the texts of SCORM packages made with Articulate Rise 360 (experimental).
 *
 * Rise puts the whole course into one block of base64 encoded JSON, next to player code that Plumglot never touches.
 * Only that block, the interface labels, the language code and the course title are replaced. Ids, answer keys and the
 * tracking code stay byte for byte the same.
 *
 * A package that is not clearly from Rise, or that does not pass the checks, is refused with a reason and left as it is.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rise {
    /** Fields of lessons and blocks that hold text for learners. */
    const TEXT_FIELDS = ['title', 'subtitle', 'heading', 'subheading', 'paragraph', 'description', 'caption', 'text',
        'feedback', 'feedbackCorrect', 'feedbackIncorrect', 'correctFeedback', 'incorrectFeedback', 'matchTitle', 'label',
        'buttonText', 'buttonLabel', 'date', 'content', 'body', 'quote', 'name', 'alt', 'altText', 'transcript',
        'placeholder', 'completeHint', 'question', 'answer', 'response', 'message'];

    /** Subtrees without text for learners. */
    const SKIP_SUBTREES = ['settings', 'exportSettings', 'lmsOptions', 'theme', 'fonts', 'authors', 'experiments', 'features',
        'metadata', 'jobs', 'embed', 'aiImageGenSettings', 'cardImage'];

    /** Kinds of blocks with their own code or their own package inside. */
    const SKIP_BLOCKS = ['code', 'storyline', 'mondrian'];

    /** Largest data file that is read, in bytes. */
    const MAX_DATA = 20 * 1024 * 1024;

    /** Files of a package that can hold the course data. */
    const DATA_FILES = '~^scormcontent/(index\.html|runtime-data\.js|(?:[\w-]+/)*und\.js)$~';

    /** The course data as the known generations of Rise write it: $1 before, $2 the data, $3 after. */
    const DATA_PATTERN = '~((?:window\.course(?:Data)?\s*=\s*|\bdeserialize\(\s*'
        . '|\b__(?:resolveJ|j)sonp\(\s*(["\'])[^"\'\s]+\2\s*,\s*)'
        . '(["\']))(eyJ[A-Za-z0-9+/]++=*+)(\3)~';

    /** @var callable visit(string $path, string $text, string $format, string $context): ?string */
    private $visit;

    /** @var int texts and blocks that are left as they are */
    private $left = 0;

    /**
     * Reads the course data of a package.
     *
     * @param \ZipArchive $zip
     * @return array [string name of the data file, string its content, \stdClass data]
     * @throws \moodle_exception with a reason when the package cannot be translated
     */
    private static function read(\ZipArchive $zip): array {
        if ($zip->locateName('imsmanifest.xml') === false || $zip->locateName('scormdriver/indexAPI.html') === false) {
            throw new \moodle_exception('rise_notrise', 'local_plumglot');
        }
        $found = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!preg_match(self::DATA_FILES, $stat['name']) || $stat['size'] > self::MAX_DATA) {
                continue;
            }
            $source = (string)$zip->getFromIndex($i);
            if (!preg_match_all(self::DATA_PATTERN, $source, $m)) {
                continue;
            }
            foreach ($m[4] as $blob) {
                $data = json_decode((string)base64_decode($blob, true));
                $course = $data->course ?? $data;
                if ($course instanceof \stdClass && is_array($course->lessons ?? null) && isset($course->id)) {
                    $found[] = [$stat['name'], $source, $data, $blob];
                }
            }
        }
        if (!$found) {
            throw new \moodle_exception('rise_notrise', 'local_plumglot');
        }
        if (count($found) > 1) {
            throw new \moodle_exception('rise_unknownversion', 'local_plumglot');
        }
        $data = $found[0][2];
        if (!empty($data->l10n->translations) || count((array)(($data->course ?? $data)->exportSettings->locales ?? [])) > 1) {
            throw new \moodle_exception('rise_multilang', 'local_plumglot');
        }
        // Writing the data back without changes has to give the same data.
        if (json_decode(self::encode($data)) != $data) {
            throw new \moodle_exception('rise_unknownversion', 'local_plumglot');
        }
        return $found[0];
    }

    /**
     * Files of a package that a translation can change.
     *
     * @param \ZipArchive $zip
     * @return string[]
     */
    public static function changeable(\ZipArchive $zip): array {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (
                preg_match(self::DATA_FILES, $name)
                    || in_array($name, ['imsmanifest.xml', 'scormdriver/preloadIntegrity.js'], true)
            ) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Encodes course data the way Rise does.
     *
     * @param \stdClass $data
     * @return string
     */
    private static function encode(\stdClass $data): string {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR);
    }

    /**
     * Packages of a course, for the start page.
     *
     * @param int $courseid
     * @return array total, rise: how many can be translated, others: list of [activity name, reason]
     */
    public static function survey(int $courseid): array {
        $result = ['total' => 0, 'rise' => [], 'others' => []];
        $fs = get_file_storage();
        $system = $fs->get_file_system();
        foreach (get_fast_modinfo($courseid)->get_instances_of('scorm') as $cm) {
            if ($cm->deletioninprogress) {
                continue;
            }
            $result['total']++;
            $files = $fs->get_area_files($cm->context->id, 'mod_scorm', 'package', false, 'id', false);
            $reason = get_string('rise_notrise', 'local_plumglot');
            if ($file = reset($files)) {
                $local = $system->is_file_readable_locally_by_storedfile($file);
                $path = $local ? $system->get_local_path_from_storedfile($file) : make_request_directory() . '/package.zip';
                if (!$local) {
                    $file->copy_content_to($path);
                }
                [$reason] = self::check($path);
            }
            if ($reason === null) {
                $result['rise'][] = $cm->get_formatted_name();
            } else {
                $result['others'][] = [$cm->get_formatted_name(), $reason];
            }
        }
        return $result;
    }

    /**
     * Pictures, videos and other files that lessons use, in the order of the lessons.
     *
     * @param string $filepath
     * @return string[] path in the package => its caption, or the heading or title before it
     */
    public static function media(string $filepath): array {
        $zip = new \ZipArchive();
        if ($zip->open($filepath, \ZipArchive::RDONLY) !== true) {
            return [];
        }
        $files = [];
        try {
            $data = self::read($zip)[2];
            $course = $data->course ?? $data;
            $heading = '';
            $walk = function ($node, string $caption = '') use (&$walk, &$files, &$heading, $zip) {
                // The title of a "Continue" button says nothing about the place.
                $button = in_array($node->family ?? '', ['continue', 'buttons'], true);
                // What a code block has as its title is program code.
                $code = in_array($node->type ?? '', self::SKIP_BLOCKS, true)
                    || in_array($node->family ?? '', self::SKIP_BLOCKS, true);
                $before = $heading;
                $plain = fn($f) => is_string($node->$f ?? null) ? trim(html_entity_decode(strip_tags($node->$f))) : '';
                $caption = $plain('caption') !== '' ? shorten_text($plain('caption'), 60) : $caption;
                foreach ($button ? [] : ['heading', 'title'] as $f) {
                    $text = $plain($f);
                    $heading = $text !== '' ? shorten_text($text, 60) : $heading;
                }
                foreach ($node as $k => $v) {
                    if (is_array($v) || $v instanceof \stdClass) {
                        if (!$button && $k !== 'originalImage' && !in_array($k, self::SKIP_SUBTREES, true)) {
                            $walk(is_array($v) ? (object)$v : $v, $caption);
                        }
                    } else if (is_string($v) && in_array($k, ['crushedKey', 'src', 'key'], true)) {
                        $name = 'scormcontent/assets/' . $v;
                        if ($v !== '' && $zip->locateName($name) !== false) {
                            $files[$name] ??= $caption !== '' ? $caption : $heading;
                        }
                    }
                }
                $heading = $code ? $before : $heading;
            };
            $walk((object)['cover' => $course->coverImage ?? null, 'lessons' => $course->lessons]);
        } catch (\moodle_exception $e) {
            return [];
        } finally {
            $zip->close();
        }
        return $files;
    }

    /**
     * Whether a package can be translated.
     *
     * @param string $filepath
     * @return array [string|null reason why not, int number of parts that would be left in the original language]
     */
    public static function check(string $filepath): array {
        try {
            return [null, self::process_file($filepath, fn() => null)['left']];
        } catch (\moodle_exception $e) {
            return [$e->getMessage(), 0];
        }
    }

    /**
     * Walks (and optionally rewrites) a package. The original is only read.
     *
     * @param string $filepath path to the .zip file
     * @param callable $visit visit(string $path, string $text, string $format, string $context): ?string
     * @param string|null $language language code to set
     * @param string|null $writeto where to write the changed package
     * @return array changed: file name in the package => new content; left: parts left as they are; title: [old, new]
     * @throws \moodle_exception with a reason when the package cannot be translated
     */
    public static function process_file(
        string $filepath,
        callable $visit,
        ?string $language = null,
        ?string $writeto = null
    ): array {
        $zip = new \ZipArchive();
        if ($zip->open($filepath, \ZipArchive::RDONLY) !== true) {
            throw new \moodle_exception('rise_notrise', 'local_plumglot');
        }
        try {
            [$name, $source, $data, $blob] = self::read($zip);
            $before = self::copy_of($data);
            $walker = new self();
            $any = false;
            $walker->visit = function (...$args) use ($visit, &$any) {
                $new = $visit(...$args);
                if ($new === null || $new === $args[1]) {
                    return null;
                }
                $any = true;
                return $new;
            };
            $course = $data->course ?? $data;
            $oldtitle = is_string($course->title ?? null) ? $course->title : '';
            $walker->walk($course);
            if (isset($data->labelSet)) {
                $walker->labels($data->labelSet, $language);
            }
            // Older versions keep (another copy of) the labels in a script of the page.
            $index = $name === 'scormcontent/index.html' ? $source : (string)$zip->getFromName('scormcontent/index.html');
            $pattern = '~(window\.labelSet\s*=\s*)(\{.*\})(;?[ \t]*\r?$)~m';
            $newindex = preg_replace_callback($pattern, function ($m) use ($walker, $language) {
                $labels = json_decode($m[2]);
                if (!($labels instanceof \stdClass)) {
                    return $m[0];
                }
                $walker->labels($labels, $language);
                return $m[1] . json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR) . $m[3];
            }, $index) ?? $index;
            $result = ['changed' => [], 'left' => $walker->left, 'title' => [$oldtitle, $course->title ?? '']];
            if (!$any) {
                return $result;
            }
            if (!self::same_structure($before, $data)) {
                throw new \moodle_exception('rise_checkfailed', 'local_plumglot');
            }
            $changed = [$name => $name === 'scormcontent/index.html' ? $newindex : $source];
            $changed[$name] = str_replace($blob, base64_encode(self::encode($data)), $changed[$name]);
            $changed['scormcontent/index.html'] ??= $newindex;
            if ($language) {
                $changed['scormcontent/index.html'] = preg_replace(
                    '~(<html\b[^>]*\blang=")[^"]*(")~i',
                    '${1}' . $language . '${2}',
                    $changed['scormcontent/index.html'],
                    1
                );
            }
            $changed += self::retitle($zip, $result['title']);
            if ($oldtitle !== '') {
                $changed['scormcontent/index.html'] = self::replace_title($changed['scormcontent/index.html'], $result['title']);
            }
        } finally {
            $zip->close();
        }
        if ($writeto) {
            copy($filepath, $writeto);
            $zip = new \ZipArchive();
            if ($zip->open($writeto) !== true) {
                throw new \moodle_exception('rise_unknownversion', 'local_plumglot');
            }
            foreach ($changed as $entry => $content) {
                $zip->addFromString($entry, $content);
            }
            if (!$zip->close()) {
                throw new \moodle_exception('rise_checkfailed', 'local_plumglot');
            }
            // Read the new package again: it has to be complete and hold exactly the translated data.
            if ($zip->open($writeto, \ZipArchive::CHECKCONS) !== true) {
                throw new \moodle_exception('rise_checkfailed', 'local_plumglot');
            }
            try {
                if (self::read($zip)[2] != $data) {
                    throw new \moodle_exception('rise_checkfailed', 'local_plumglot');
                }
            } finally {
                $zip->close();
            }
        }
        $result['changed'] = $changed;
        return $result;
    }

    /**
     * The manifest and the start page with the translated course title.
     *
     * @param \ZipArchive $zip
     * @param string[] $title [old, new]
     * @return string[]
     */
    private static function retitle(\ZipArchive $zip, array $title): array {
        $files = [];
        $manifest = (string)$zip->getFromName('imsmanifest.xml');
        if (($new = self::replace_title($manifest, $title)) !== $manifest) {
            $files['imsmanifest.xml'] = $new;
        }
        // Newer versions give the browser tab its name from here.
        $script = (string)$zip->getFromName('scormdriver/preloadIntegrity.js');
        $new = preg_replace_callback(
            '~(function getCourseTitle\(\)\s*\{\s*return )\'((?:[^\'\\\\]|\\\\.)*)\'~',
            fn($m) => $m[1] . json_encode(strip_tags($title[1]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG),
            $script
        );
        if ($new !== null && $new !== $script && $title[0] !== $title[1]) {
            $files['scormdriver/preloadIntegrity.js'] = $new;
        }
        return $files;
    }

    /**
     * Replaces the course title in title elements.
     *
     * @param string $xml
     * @param string[] $title [old, new]
     * @return string
     */
    private static function replace_title(string $xml, array $title): string {
        return preg_replace_callback('~(<title>)([^<]*)(</title>)~', function ($m) use ($title) {
            $old = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5);
            return $old === trim($title[0])
                ? $m[1] . htmlspecialchars(strip_tags($title[1]), ENT_QUOTES | ENT_XML1) . $m[3] : $m[0];
        }, $xml) ?? $xml;
    }

    /**
     * Walks the course: title, description and lessons.
     *
     * @param \stdClass $course
     */
    private function walk(\stdClass $course): void {
        $title = is_string($course->title ?? null) ? trim(strip_tags($course->title)) : '';
        foreach (['title', 'description'] as $f) {
            if (is_string($course->$f ?? null)) {
                $this->text($course->$f, $f, $title);
            }
        }
        foreach ($course->lessons as $i => $lesson) {
            if (!($lesson instanceof \stdClass)) {
                continue;
            }
            // Lessons and blocks have ids that stay the same when the course is published again.
            $ctx = is_string($lesson->title ?? null) ? trim(strip_tags($lesson->title)) : (string)($i + 1);
            $this->node($lesson, 'lesson[' . ($lesson->id ?? $i) . ']', $ctx);
        }
        foreach (get_object_vars($course) as $k => $v) {
            if (!in_array($k, ['lessons', 'title', 'description'])) {
                $this->count_left($v, $k);
            }
        }
    }

    /**
     * Walks a lesson, a block or a part of a block.
     *
     * @param \stdClass|array $node
     * @param string $path
     * @param string $ctx
     */
    private function node($node, string $path, string $ctx): void {
        if ($node instanceof \stdClass) {
            if (in_array($node->type ?? '', self::SKIP_BLOCKS, true) || in_array($node->family ?? '', self::SKIP_BLOCKS, true)) {
                $this->left++;
                return;
            }
        }
        foreach ($node as $k => &$v) {
            if (is_string($v)) {
                if (is_string($k) && in_array($k, self::TEXT_FIELDS, true)) {
                    $this->text($v, "$path.$k", $ctx);
                } else {
                    $this->count_left($v, (string)$k);
                }
            } else if ((is_array($v) || $v instanceof \stdClass) && !in_array($k, self::SKIP_SUBTREES, true)) {
                $this->node($v, is_int($k) ? "{$path}[$k]" : "$path.$k", $ctx);
            }
        }
        unset($v);
    }

    /**
     * Offers one text.
     *
     * @param string $value
     * @param string $path
     * @param string $ctx
     */
    private function text(string &$value, string $path, string $ctx): void {
        // Names of files, addresses and ids can be in fields with such names, too.
        $notext = '~^\S+\.[A-Za-z0-9]{2,5}$|^(https?:)?//\S+$|^(?=\S*\d)[\w-]{15,}$~';
        if (!h5p::has_words($value) || preg_match($notext, trim($value))) {
            return;
        }
        $format = preg_match('~</?[a-z][^>]*>|&[a-z#0-9]+;~i', $value) ? 'html' : 'text';
        $value = ($this->visit)($path, $value, $format, $ctx) ?? $value;
    }

    /**
     * Counts sentences in fields that Plumglot does not know, so the report can say that something was left.
     *
     * @param mixed $value
     * @param string $key
     */
    private function count_left($value, string $key): void {
        if (in_array($key, self::SKIP_SUBTREES, true)) {
            return;
        }
        if (is_string($value)) {
            $plain = trim(strip_tags($value));
            // Three words in a row, and not the name of a file.
            if (preg_match('~\pL+\s+\pL+\s+\pL+~u', $plain) && !preg_match('~\.[A-Za-z0-9]{2,5}$~', $plain)) {
                $this->left++;
            }
        } else if (is_array($value) || $value instanceof \stdClass) {
            foreach ($value as $k => $v) {
                $this->count_left($v, (string)$k);
            }
        }
    }

    /**
     * Interface labels such as "Start course".
     *
     * @param \stdClass $set
     * @param string|null $language
     */
    private function labels(\stdClass $set, ?string $language): void {
        foreach (get_object_vars((object)($set->labels ?? [])) as $k => $v) {
            if (is_string($v)) {
                $this->text($v, "label.$k", get_string('rise_labels', 'local_plumglot'));
                $set->labels->$k = $v;
            }
        }
        if ($language && isset($set->iso639Code)) {
            $set->iso639Code = $language;
        }
    }

    /**
     * A full copy of decoded JSON data: changing the copy leaves the original alone.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function copy_of($value) {
        if ($value instanceof \stdClass) {
            $value = clone $value;
            foreach ($value as $name => $v) {
                $value->{$name} = self::copy_of($v);
            }
        } else if (is_array($value)) {
            $value = array_map(fn($v) => self::copy_of($v), $value);
        }
        return $value;
    }

    /**
     * Whether only texts and the language code differ.
     *
     * @param mixed $a
     * @param mixed $b
     * @param string $key
     * @return bool
     */
    private static function same_structure($a, $b, string $key = ''): bool {
        if (gettype($a) !== gettype($b)) {
            return false;
        }
        if (is_array($a) || $a instanceof \stdClass) {
            $a = (array)$a;
            $b = (array)$b;
            if (array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $k => $v) {
                $sub = $key === 'labels' ? 'title' : (string)$k;
                if (!self::same_structure($v, $b[$k], $sub)) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b || $key === 'iso639Code' || in_array($key, self::TEXT_FIELDS, true);
    }
}
