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

use DOMDocument;
use DOMElement;

/**
 * Walks the learner-facing texts of an extracted course backup.
 *
 * The same walk is used twice: once to collect the texts, and once to write the
 * translations back. visit(key, text, format, area, field, hint) returns the
 * replacement or null.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_walker {
    /** Marker Moodle uses for NULL values. */
    const NULL = '$@NULL@$';

    /** Leaf elements with learner-facing text in activity XML files. */
    const ACTIVITY_TAGS = ['name', 'intro', 'content', 'contents', 'summary', 'title', 'heading', 'text', 'description',
        'activity', 'feedbacktext', 'answer_text', 'response', 'concept', 'definition', 'alias', 'instructauthors',
        'instructreviewers', 'conclusion', 'page_after_submit', 'presentation', 'questiontext', 'answertext', 'feedback',
        'generalfeedback', 'correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback', 'hint', 'firstpagetitle',
        'instructions', 'completionmessage', 'submissionmessage', 'confirmationmessage', 'info'];

    /** Subtrees with user data or settings. */
    const SKIP_SUBTREES = ['tags', 'tag', 'attempts', 'attempt', 'grades', 'grade', 'submissions', 'submission', 'posts',
        'post', 'discussions', 'discussion', 'ratings', 'rating', 'completions', 'completed', 'completeds', 'values',
        'subscriptions', 'digests', 'readposts', 'trackedprefs', 'overrides', 'override', 'timers', 'branches',
        'userflags', 'user_flags', 'plugin_config', 'responses', 'logs', 'content_user_data', 'aggregations',
        'assessments', 'comments', 'userinfo', 'files', 'issues', 'user_data', 'submits'];

    /** Activities where only the name and description are content. */
    const NAME_INTRO_ONLY = ['data', 'scorm', 'h5pactivity', 'hvp', 'resource', 'url', 'folder', 'customcert', 'lti',
        'imscp', 'qbank', 'bigbluebuttonbn', 'zoom', 'attendance', 'chat', 'survey'];

    /** Leaf elements with text in questions.xml. */
    const QUESTION_TAGS = ['name', 'info', 'questiontext', 'generalfeedback', 'answertext', 'feedback', 'correctfeedback',
        'partiallycorrectfeedback', 'incorrectfeedback', 'hint', 'graderinfo', 'responsetemplate', 'text', 'label'];

    /** Question types whose answers are numbers or formulas. */
    const NO_ANSWER_QTYPES = ['numerical', 'calculated', 'calculatedsimple', 'calculatedmulti'];

    /** Question types that keep settings in the answer feedback field. */
    const NO_FEEDBACK_QTYPES = ['ddwtos', 'gapselect', 'ddimageortext', 'ddmarker'];

    /** @var string extracted backup folder */
    private $dir;

    /** @var bool whether SCORM packages made with Articulate Rise are translated */
    private $scorm;

    /** @var DOMDocument[] loaded XML files */
    private $docs = [];

    /** @var bool[] files to save */
    private $dirty = [];

    /** @var array|null see img_uses() */
    private $imguses = null;

    /** @var callable */
    private $visit;

    /** @var array [dir, modname, relpath] */
    private $activities = [];

    /** @var string[] notes for the user */
    public $warnings = [];

    /** @var string[] context id => why its package from Articulate Rise could not be written */
    private $risefailed = [];

    /** @var string|null language code for H5P packages when writing */
    private $h5plang = null;

    /** @var int counter used to keep keys stable */
    private $order = 0;

    /**
     * Opens an extracted backup.
     *
     * @param string $dir extracted backup folder
     * @param bool $scorm also translate SCORM packages made with Articulate Rise
     */
    public function __construct(string $dir, bool $scorm = false) {
        $this->scorm = $scorm;
        $this->dir = rtrim($dir, '/');
        $actdir = $this->dir . '/activities';
        if (is_dir($actdir)) {
            $names = scandir($actdir);
            sort($names);
            foreach ($names as $d) {
                if (preg_match('~^([a-z0-9]+)_(\d+)$~', $d, $m) && file_exists("$actdir/$d/{$m[1]}.xml")) {
                    $this->activities[] = [$d, $m[1], "activities/$d/{$m[1]}.xml"];
                }
            }
        }
    }

    /**
     * Runs the walk.
     *
     * @param callable $visit function(string $key, string $text, string $format, string $area, string $field,
     *     string $hint): ?string
     * @param string|null $h5plang set this language in changed H5P packages
     */
    public function walk(callable $visit, ?string $h5plang = null): void {
        $this->visit = $visit;
        $this->h5plang = $h5plang;
        $this->order = 0;
        $this->course();
        $this->sections();
        $this->activities();
        $this->questions();
        $this->grades();
        $this->badges();
        $this->blocks();
        $this->hvp();
        $this->h5pfiles();
        $this->subtitlefiles();
        $this->risefiles();
        $this->restoretitles();
    }

    /**
     * Saves changed XML files.
     */
    public function save(): void {
        foreach (array_keys($this->dirty) as $rel) {
            $doc = $this->docs[$rel];
            // Moodle detects the backup format by this exact declaration.
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $doc->saveXML($doc->documentElement) . "\n";
            file_put_contents("$this->dir/$rel", $xml);
        }
        $this->dirty = [];
    }

    /**
     * Sets course names and language in the backup before restoring.
     *
     * @param string $fullname
     * @param string $shortname
     * @param string|null $lang
     */
    public function set_course_info(string $fullname, string $shortname, ?string $lang): void {
        if ($doc = $this->doc('course/course.xml')) {
            $root = $doc->documentElement;
            $this->set_child($root, 'fullname', $fullname);
            $this->set_child($root, 'shortname', $shortname);
            if ($lang) {
                $this->set_child($root, 'lang', $lang);
            }
            $this->dirty['course/course.xml'] = true;
        }
        if ($doc = $this->doc('moodle_backup.xml')) {
            $info = $this->child($doc->documentElement, 'information');
            if ($info) {
                $this->set_child($info, 'original_course_fullname', $fullname);
                $this->set_child($info, 'original_course_shortname', $shortname);
                $this->dirty['moodle_backup.xml'] = true;
            }
        }
        // New stamps so Moodle creates new (translated) questions instead of reusing originals.
        if ($doc = $this->doc('questions.xml')) {
            foreach (['stamp', 'version'] as $tag) {
                foreach ($doc->getElementsByTagName($tag) as $el) {
                    if (strpos($el->textContent, '+') !== false && substr($el->textContent, -3) !== '+tr') {
                        $el->textContent = $el->textContent . '+tr';
                    }
                }
            }
            $this->dirty['questions.xml'] = true;
        }
    }

    // Helpers.

    /**
     * Loads an XML file of the backup once.
     *
     * @param string $rel
     * @return DOMDocument|null
     */
    private function doc(string $rel): ?DOMDocument {
        if (!array_key_exists($rel, $this->docs)) {
            $path = "$this->dir/$rel";
            if (!file_exists($path)) {
                $this->docs[$rel] = null;
            } else {
                $doc = new DOMDocument();
                $doc->preserveWhiteSpace = true;
                $doc->load($path, LIBXML_NONET | LIBXML_PARSEHUGE);
                $this->docs[$rel] = $doc;
            }
        }
        return $this->docs[$rel];
    }

    /**
     * First child element with a tag name.
     *
     * @param DOMElement $el
     * @param string $tag
     * @return DOMElement|null
     */
    private function child(DOMElement $el, string $tag): ?DOMElement {
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement && $c->tagName === $tag) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Text of a child element.
     *
     * @param DOMElement $el
     * @param string $tag
     * @return string
     */
    private function childtext(DOMElement $el, string $tag): string {
        $c = $this->child($el, $tag);
        return $c ? $c->textContent : '';
    }

    /**
     * Sets the text of a child element.
     *
     * @param DOMElement $el
     * @param string $tag
     * @param string $value
     */
    private function set_child(DOMElement $el, string $tag, string $value): void {
        $c = $this->child($el, $tag);
        if ($c) {
            $c->textContent = $value;
        }
    }

    /**
     * Element children.
     *
     * @param DOMElement $el
     * @return DOMElement[]
     */
    private function elements(DOMElement $el): array {
        $out = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof DOMElement) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /**
     * Whether a text should be translated at all.
     *
     * @param string $s
     * @return bool
     */
    public static function has_words(string $s): bool {
        if (preg_match('~^\s*(?:O:\d+:"|a:\d+:\{|s:\d+:")~', $s)) {
            return false; // Serialized PHP.
        }
        return h5p::has_words($s);
    }

    /**
     * Short label for an area.
     *
     * @param string $s
     * @return string
     */
    private static function short(string $s): string {
        $s = trim(preg_replace('~\s+~', ' ', strip_tags($s)));
        return \core_text::strlen($s) > 50 ? \core_text::substr($s, 0, 49) . '…' : $s;
    }

    /**
     * Format of a text field.
     *
     * @param DOMElement $el
     * @param string $text
     * @return string
     */
    private function format(DOMElement $el, string $text): string {
        $parent = $el->parentNode;
        if ($parent instanceof DOMElement) {
            $f = $this->child($parent, $el->tagName . 'format');
            if (!$f && $el->tagName === 'answertext') {
                $f = $this->child($parent, 'answerformat');
            }
            if ($f && in_array(trim($f->textContent), ['2', '4'])) {
                return 'text';
            }
            if ($f && trim($f->textContent) === '1') {
                return 'html';
            }
        }
        return preg_match('~</?[a-zA-Z][^>]*>~', $text) ? 'html' : 'text';
    }

    /**
     * Unique key of an element within its file.
     *
     * @param DOMElement $el
     * @return string
     */
    private static function path(DOMElement $el): string {
        $parts = [];
        for ($n = $el; $n instanceof DOMElement; $n = $n->parentNode) {
            $id = $n->getAttribute('id');
            if ($id !== '') {
                $parts[] = "{$n->tagName}[$id]";
            } else {
                $pos = 0;
                for ($s = $n->previousSibling; $s; $s = $s->previousSibling) {
                    if ($s instanceof DOMElement && $s->tagName === $n->tagName) {
                        $pos++;
                    }
                }
                $parts[] = $pos ? "{$n->tagName}#$pos" : $n->tagName;
            }
        }
        return implode('/', array_reverse($parts));
    }

    /**
     * Offers one leaf element to the visitor.
     *
     * @param string $rel
     * @param DOMElement $el
     * @param string $area
     * @param string $field
     * @param string $hint
     */
    private function leaf(string $rel, DOMElement $el, string $area, string $field, string $hint = ''): void {
        $text = $el->textContent;
        if (trim($text) === '' || $text === self::NULL || !self::has_words($text) || count($this->elements($el))) {
            return;
        }
        if (stripos($text, '{mlang') !== false) {
            $hint = trim("$hint mlang");
        }
        $new = ($this->visit)("$rel::" . self::path($el), $text, $this->format($el, $text), $area, $field, $hint);
        if ($new !== null && $new !== $text) {
            $el->textContent = $new;
            $this->dirty[$rel] = true;
        }
    }

    /**
     * A text of which only some parts are translated, for example "1=Agree" where "1=" is a code.
     *
     * @param string $rel
     * @param DOMElement $el
     * @param string $area
     * @param string $field
     * @param array $parts list of [text, translate?]; joined they give the whole text
     */
    private function leafparts(string $rel, DOMElement $el, string $area, string $field, array $parts): void {
        $changed = false;
        foreach ($parts as $i => [$text, $translate]) {
            if (!$translate || trim($text) === '' || !self::has_words($text)) {
                continue;
            }
            $new = ($this->visit)("$rel::" . self::path($el) . "#$i", $text, 'text', $area, $field, '');
            if ($new !== null && $new !== $text) {
                $parts[$i][0] = $new;
                $changed = true;
            }
        }
        if ($changed) {
            $el->textContent = implode('', array_column($parts, 0));
            $this->dirty[$rel] = true;
        }
    }

    /**
     * A JSON object whose string values are texts, for example the named degrees of a rating question.
     *
     * @param string $rel
     * @param DOMElement $el
     * @param string $area
     * @param string $field
     */
    private function leafjson(string $rel, DOMElement $el, string $area, string $field): void {
        $data = json_decode($el->textContent, true);
        if (!is_array($data)) {
            return;
        }
        $changed = false;
        foreach ($data as $k => $v) {
            if (!is_string($v) || !self::has_words($v)) {
                continue;
            }
            $new = ($this->visit)("$rel::" . self::path($el) . "#$k", $v, 'text', $area, $field, '');
            if ($new !== null && $new !== $v) {
                $data[$k] = $new;
                $changed = true;
            }
        }
        if ($changed) {
            $el->textContent = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->dirty[$rel] = true;
        }
    }

    /**
     * Parts of a questionnaire choice: score values ("2="), "!other=", value names ("name::") and the two ends of a
     * differential scale ("left|right") are codes; the rest is text.
     *
     * @param string $content
     * @return array list of [text, translate?]
     */
    public static function questionnaire_choice_parts(string $content): array {
        $parts = [];
        if (str_starts_with($content, '!other')) {
            if (!str_starts_with($content, '!other=')) {
                return [[$content, false]];
            }
            $parts[] = ['!other=', false];
            $content = substr($content, 7);
        }
        if (preg_match('~^(\d{1,3}=)(.*)$~s', $content, $m)) {
            $parts[] = [$m[1], false];
            $content = $m[2];
        }
        if (($pos = strpos($content, '::')) !== false && $pos > 0) {
            $parts[] = [substr($content, 0, $pos + 2), false];
            $content = substr($content, $pos + 2);
        }
        foreach (explode('|', $content) as $i => $piece) {
            if ($i > 0) {
                $parts[] = ['|', false];
            }
            $parts[] = [$piece, true];
        }
        return $parts;
    }

    /**
     * A questionnaire: what learners read. Question names stay, because reports and exports find questions by them.
     *
     * @param string $rel
     * @param DOMElement $inner
     * @param string $area
     */
    private function questionnaire(string $rel, DOMElement $inner, string $area): void {
        foreach (['name', 'intro'] as $tag) {
            if ($el = $this->child($inner, $tag)) {
                $this->leaf($rel, $el, $area, self::fieldname($tag));
            }
        }
        foreach ($inner->getElementsByTagName('survey') as $survey) {
            foreach (['title', 'subtitle', 'info', 'thank_head', 'thank_body', 'feedbacknotes'] as $tag) {
                if ($el = $this->child($survey, $tag)) {
                    $this->leaf($rel, $el, $area, get_string('qnr_' . $tag, 'local_plumglot'));
                }
            }
            foreach ($survey->getElementsByTagName('question') as $q) {
                $sub = get_string('question') . ' ' . $this->childtext($q, 'position');
                if ($el = $this->child($q, 'content')) {
                    $this->leaf($rel, $el, $area, $sub);
                }
                if (($el = $this->child($q, 'extradata')) && str_starts_with(trim($el->textContent), '{')) {
                    $this->leafjson($rel, $el, $area, "$sub › " . get_string('qnr_degrees', 'local_plumglot'));
                }
                foreach ($q->getElementsByTagName('quest_choice') as $choice) {
                    if ($el = $this->child($choice, 'content')) {
                        $this->leafparts(
                            $rel,
                            $el,
                            $area,
                            "$sub › " . get_string('qnr_choice', 'local_plumglot'),
                            self::questionnaire_choice_parts($el->textContent)
                        );
                    }
                }
            }
            foreach ($survey->getElementsByTagName('fb_section') as $section) {
                foreach (['sectionlabel', 'sectionheading'] as $tag) {
                    if ($el = $this->child($section, $tag)) {
                        $this->leaf($rel, $el, $area, get_string('qnr_' . $tag, 'local_plumglot'));
                    }
                }
                foreach ($section->getElementsByTagName('feedback') as $fb) {
                    foreach (['feedbacklabel', 'feedbacktext'] as $tag) {
                        if ($el = $this->child($fb, $tag)) {
                            $this->leaf($rel, $el, $area, get_string('qnr_' . $tag, 'local_plumglot'));
                        }
                    }
                }
            }
        }
    }

    /** @var array[] activity folder => text fields of add-on activities that are left as they are */
    private $unknownfields = [];

    /**
     * Generic recursive walk of an activity subtree.
     *
     * @param string $rel
     * @param DOMElement $node
     * @param array $tags
     * @param string $area
     * @param string $modname
     * @param string $sub sub-area label
     */
    private function generic(string $rel, DOMElement $node, array $tags, string $area, string $modname, string $sub = ''): void {
        foreach ($this->elements($node) as $c) {
            // Below "scoes" are settings of the SCORM package, whose names must stay ("parameters", "masteryscore").
            if (in_array($c->tagName, self::SKIP_SUBTREES)) {
                continue;
            }
            // SCORM items and their settings (names such as "isvisible") come from the package and must stay as they are.
            if ($modname === 'scorm' && $c->tagName === 'scoes') {
                continue;
            }
            if (count($this->elements($c))) {
                $label = $sub;
                $nm = $this->childtext($c, 'title') ?: $this->childtext($c, 'name');
                if ($c->getAttribute('id') !== '' && $nm !== '' && self::has_words($nm)) {
                    $label = self::short($nm);
                }
                $this->generic($rel, $c, $tags, $area, $modname, $label);
            } else if (in_array($c->tagName, $tags)) {
                $hint = '';
                if ($modname === 'feedback' && $c->tagName === 'presentation') {
                    $typ = $this->childtext($node, 'typ');
                    if (in_array($typ, ['multichoice', 'multichoicerated'])) {
                        $hint = 'feedback-presentation';
                    } else if ($typ !== 'label') {
                        continue;
                    }
                }
                $this->leaf($rel, $c, $area, self::fieldname($c->tagName, $sub), $hint);
            } else if (
                !in_array($modname, self::standard_modules()) && !in_array($modname, self::NAME_INTRO_ONLY)
                    && self::looks_like_text($c)
            ) {
                $this->unknownfields[dirname($rel)][$c->tagName] = $c->tagName;
            }
        }
    }

    /**
     * Activity types that come with Moodle.
     *
     * @return string[]
     */
    private static function standard_modules(): array {
        static $list = null;
        $list ??= \core_plugin_manager::standard_plugins_list('mod') ?: [];
        return $list;
    }

    /**
     * Whether a field of an add-on activity looks like text for people, not a setting or code.
     *
     * @param DOMElement $el
     * @return bool
     */
    private static function looks_like_text(DOMElement $el): bool {
        $t = trim($el->textContent);
        if ($t === '' || $t === self::NULL || str_ends_with($el->tagName, 'format') || !self::has_words($t)) {
            return false;
        }
        if (preg_match('~^(https?://\S+|[\w.+-]+@[\w.-]+|[\[{].*[\]}]|[0-9a-f]{16,}|[\w-]+)$~s', $t)) {
            return false; // A link, an address, JSON, a hash or a single word such as a setting value.
        }
        return (bool)preg_match('~\p{L}{2,}\s+\p{L}{2,}~u', strip_tags($t));
    }

    /**
     * Friendly field label.
     *
     * @param string $tag
     * @param string $sub
     * @return string
     */
    private static function fieldname(string $tag, string $sub = ''): string {
        $names = [
            'name' => 'field_name', 'intro' => 'field_intro', 'summary' => 'field_summary', 'content' => 'field_content',
            'contents' => 'field_content', 'title' => 'field_title', 'heading' => 'field_heading', 'text' => 'field_text',
            'questiontext' => 'field_questiontext', 'answertext' => 'field_answertext', 'feedback' => 'field_feedback',
            'generalfeedback' => 'field_generalfeedback', 'correctfeedback' => 'field_correctfeedback',
            'partiallycorrectfeedback' => 'field_partiallycorrectfeedback', 'incorrectfeedback' => 'field_incorrectfeedback',
            'hint' => 'field_hint', 'activity' => 'field_activity', 'feedbacktext' => 'field_feedbacktext',
            'answer_text' => 'field_answertext', 'response' => 'field_response', 'concept' => 'field_concept',
            'definition' => 'field_definition', 'fullname' => 'field_name', 'itemname' => 'field_name',
            'description' => 'field_intro', 'message' => 'field_message', 'messagesubject' => 'field_messagesubject',
            'presentation' => 'field_presentation', 'info' => 'field_intro', 'graderinfo' => 'field_graderinfo',
        ];
        $label = isset($names[$tag]) ? get_string($names[$tag], 'local_plumglot') : ucfirst(str_replace('_', ' ', $tag));
        return $sub !== '' ? "$sub › $label" : $label;
    }

    /**
     * Module label, e.g. "Page: Welcome".
     *
     * @param string $modname
     * @param DOMElement $root
     * @return string
     */
    private function activitylabel(string $modname, DOMElement $root): string {
        $inner = $this->child($root, $modname);
        $name = $inner ? $this->childtext($inner, 'name') : '';
        $modlabel = get_string_manager()->string_exists('modulename', "mod_$modname")
            ? get_string('modulename', "mod_$modname") : $modname;
        return "$modlabel: " . self::short($name);
    }

    // Parts of the backup.

    /**

     * Course name and summary.

     */
    private function course(): void {
        if (!$doc = $this->doc('course/course.xml')) {
            return;
        }
        $root = $doc->documentElement;
        foreach (['fullname', 'summary'] as $tag) {
            if ($el = $this->child($root, $tag)) {
                $this->leaf('course/course.xml', $el, get_string('course'), self::fieldname($tag));
            }
        }
    }

    /**

     * Section names and summaries.

     */
    private function sections(): void {
        $sdir = "$this->dir/sections";
        if (!is_dir($sdir)) {
            return;
        }
        $dirs = array_filter(scandir($sdir), fn($d) => $d[0] !== '.');
        usort($dirs, fn($a, $b) => (int)preg_replace('~\D~', '', $a) <=> (int)preg_replace('~\D~', '', $b));
        $sections = [];
        foreach ($dirs as $d) {
            $rel = "sections/$d/section.xml";
            if ($doc = $this->doc($rel)) {
                $sections[(int)$this->childtext($doc->documentElement, 'number')] = $rel;
            }
        }
        ksort($sections);
        foreach ($sections as $num => $rel) {
            $root = $this->doc($rel)->documentElement;
            $name = $this->childtext($root, 'name');
            $area = get_string('section') . " $num" . (self::has_words($name) ? ': ' . self::short($name) : '');
            foreach (['name', 'summary'] as $tag) {
                if ($el = $this->child($root, $tag)) {
                    $this->leaf($rel, $el, $area, self::fieldname($tag));
                }
            }
        }
    }

    /**

     * All activities.

     */
    private function activities(): void {
        foreach ($this->activities as [$d, $modname, $rel]) {
            $root = $this->doc($rel)->documentElement;
            $inner = $this->child($root, $modname);
            if (!$inner) {
                continue;
            }
            if ($modname === 'questionnaire') {
                $this->questionnaire($rel, $inner, $this->activitylabel($modname, $root));
                continue;
            }
            $tags = in_array($modname, self::NAME_INTRO_ONLY) ? ['name', 'intro'] : self::ACTIVITY_TAGS;
            $label = $this->activitylabel($modname, $root);
            $autoname = $modname === 'label' && self::labelname($this->childtext($inner, 'intro'))
                === self::labelname($this->childtext($inner, 'name'));
            if ($autoname) {
                // Moodle made this name from the first words of the text: it follows the text and is not translated itself.
                $tags = array_values(array_diff($tags, ['name']));
            }
            $this->generic($rel, $inner, $tags, $label, $modname);
            if ($autoname && isset($this->dirty[$rel])) {
                $this->set_child($inner, 'name', self::labelname($this->childtext($inner, 'intro')));
            }
        }
    }

    /**
     * The name Moodle gives a text and media area: the first words of its text.
     *
     * @param string $html
     * @return string
     */
    private static function labelname(string $html): string {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('~\s+~u', ' ', preg_replace('~@@PLUGINFILE@@/\S+~i', '', $text)));
        return \core_text::strlen($text) > 50 ? \core_text::substr($text, 0, 50) . '...' : $text;
    }

    /**

     * Question bank.

     */
    private function questions(): void {
        if (!$doc = $this->doc('questions.xml')) {
            return;
        }
        foreach ($this->elements($doc->documentElement) as $cat) {
            $catname = $this->childtext($cat, 'name');
            $istop = trim($this->childtext($cat, 'parent')) === '0' && trim($catname) === 'top';
            foreach (['name', 'info'] as $tag) {
                if (!$istop && ($el = $this->child($cat, $tag))) {
                    $this->leaf(
                        'questions.xml',
                        $el,
                        get_string('questioncategory', 'question') . ': ' . self::short($catname),
                        self::fieldname($tag)
                    );
                }
            }
            foreach ($cat->getElementsByTagName('question') as $q) {
                $this->question($q);
            }
        }
    }

    /**
     * One question.
     *
     * @param DOMElement $q
     */
    private function question(DOMElement $q): void {
        $qtype = $this->childtext($q, 'qtype');
        $area = get_string('question') . ': ' . self::short($this->childtext($q, 'name'));
        $code = $this->childtext($q, 'questiontext');
        if (
            trim($this->childtext($q, 'parent')) !== '0' && in_array($qtype, ['multichoice', 'shortanswer', 'numerical'])
                && strpos(ltrim($code), '{') === 0
        ) {
            $this->clozesub($q, $qtype, $area);
            return;
        }
        $walk = function (DOMElement $node, string $sub) use (&$walk, $qtype, $area) {
            foreach ($this->elements($node) as $c) {
                if (in_array($c->tagName, ['tags', 'tag', 'question'])) {
                    continue;
                }
                if (count($this->elements($c))) {
                    $walk($c, $sub);
                } else if (in_array($c->tagName, self::QUESTION_TAGS)) {
                    if ($c->tagName === 'answertext' && in_array($qtype, self::NO_ANSWER_QTYPES)) {
                        continue;
                    }
                    if ($c->tagName === 'feedback' && in_array($qtype, self::NO_FEEDBACK_QTYPES) && $node->tagName === 'answer') {
                        continue;
                    }
                    if ($c->tagName === 'label' && !in_array($qtype, ['ddmarker', 'ddimageortext'])) {
                        continue;
                    }
                    $this->leaf('questions.xml', $c, $area, self::fieldname($c->tagName, $sub));
                }
            }
        };
        $walk($q, '');
    }

    /**
     * Cloze sub-question: translate answers and feedback, then rebuild its code.
     *
     * @param DOMElement $q
     * @param string $qtype
     * @param string $area
     */
    private function clozesub(DOMElement $q, string $qtype, string $area): void {
        $replacements = [];
        foreach ($q->getElementsByTagName('answer') as $answer) {
            foreach (['answertext', 'feedback'] as $tag) {
                $el = $this->child($answer, $tag);
                if (!$el || ($tag === 'answertext' && $qtype === 'numerical')) {
                    continue;
                }
                $text = $el->textContent;
                if (trim($text) === '' || !self::has_words($text)) {
                    continue;
                }
                $new = ($this->visit)(
                    'questions.xml::' . self::path($el),
                    $text,
                    'text',
                    $area,
                    'Cloze ' . self::fieldname($tag),
                    'cloze'
                );
                if ($new !== null && $new !== $text) {
                    $el->textContent = $new;
                    $replacements[$text] = $new;
                    $this->dirty['questions.xml'] = true;
                }
            }
        }
        if ($replacements) {
            $codeel = $this->child($q, 'questiontext');
            $code = $codeel->textContent;
            uksort($replacements, fn($a, $b) => strlen($b) <=> strlen($a));
            $esc = fn($s) => preg_replace('@([}#~/"\\\\])@', '\\\\$1', $s);
            foreach ($replacements as $old => $new) {
                foreach ([[$esc($old), $esc($new)], [$old, $new]] as [$o, $n]) {
                    $code = preg_replace_callback(
                        '@(?<=[=~%:])(\d*%)?' . preg_quote($o, '@') . '(?=[#~}])@',
                        fn($m) => ($m[1] ?? '') . $n,
                        $code
                    );
                    $code = preg_replace_callback('@(?<=#)' . preg_quote($o, '@') . '(?=[~}])@', fn($m) => $n, $code);
                }
            }
            $codeel->textContent = $code;
        }
    }

    /**

     * Grade item and category names.

     */
    private function grades(): void {
        $rels = ['gradebook.xml'];
        foreach ($this->activities as [$d]) {
            $rels[] = "activities/$d/grades.xml";
        }
        foreach ($rels as $rel) {
            if (!$doc = $this->doc($rel)) {
                continue;
            }
            foreach ($doc->getElementsByTagName('grade_item') as $gi) {
                if ($this->childtext($gi, 'itemtype') === 'course') {
                    continue;
                }
                if ($el = $this->child($gi, 'itemname')) {
                    $this->leaf($rel, $el, get_string('gradebook', 'grades'), self::fieldname('itemname'));
                }
            }
            foreach ($doc->getElementsByTagName('grade_category') as $gc) {
                $el = $this->child($gc, 'fullname');
                if ($el && trim($el->textContent) !== '?') {
                    $this->leaf($rel, $el, get_string('gradebook', 'grades'), get_string('category'));
                }
            }
        }
    }

    /**

     * Course badges.

     */
    private function badges(): void {
        if (!$doc = $this->doc('badges.xml')) {
            return;
        }
        foreach ($doc->getElementsByTagName('badge') as $b) {
            $area = get_string('badge', 'badges') . ': ' . self::short($this->childtext($b, 'name'));
            foreach (['name', 'description', 'message', 'messagesubject'] as $tag) {
                if ($el = $this->child($b, $tag)) {
                    $this->leaf('badges.xml', $el, $area, self::fieldname($tag));
                }
            }
        }
    }

    /**

     * Text (HTML) blocks, whose settings are serialized and base64 encoded.

     */
    private function blocks(): void {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $f) {
            $p = str_replace('\\', '/', substr($f->getPathname(), strlen($this->dir) + 1));
            if ($f->getFilename() === 'block.xml' && strpos("/$p", '/blocks/') !== false) {
                $files[] = $p;
            }
        }
        sort($files);
        foreach ($files as $rel) {
            $root = $this->doc($rel)->documentElement;
            if ($this->childtext($root, 'blockname') !== 'html') {
                continue;
            }
            $el = $this->child($root, 'configdata');
            if (!$el || trim($el->textContent) === '') {
                continue;
            }
            // Same as block_base::_load_instance(): only plain objects come out.
            $config = unserialize_object(base64_decode($el->textContent));
            if (!get_object_vars($config)) {
                continue;
            }
            $area = get_string('pluginname', 'block_html') . ': ' . self::short((string)($config->title ?? ''));
            $changed = false;
            foreach (['title' => 'text', 'text' => 'html'] as $field => $format) {
                $val = $config->$field ?? null;
                if (is_string($val) && self::has_words($val)) {
                    $new = ($this->visit)("$rel::configdata.$field", $val, $format, $area, self::fieldname($field), '');
                    if ($new !== null && $new !== $val) {
                        $config->$field = $new;
                        $changed = true;
                    }
                }
            }
            if ($changed) {
                $el->textContent = base64_encode(serialize($config));
                $this->dirty[$rel] = true;
            }
        }
    }

    /**

     * Activities of the older Interactive Content plugin (mod_hvp).

     */
    private function hvp(): void {
        $hvps = array_filter($this->activities, fn($a) => $a[1] === 'hvp');
        if (!$hvps) {
            return;
        }
        $walker = new h5p();
        if ($libs = $this->doc('activities/hvp_libraries.xml')) {
            foreach ($libs->getElementsByTagName('library') as $lib) {
                $sem = json_decode($this->childtext($lib, 'semantics'), true);
                if ($sem) {
                    $walker->add_library(
                        $this->childtext($lib, 'machine_name'),
                        (int)$this->childtext($lib, 'major_version'),
                        (int)$this->childtext($lib, 'minor_version'),
                        $sem
                    );
                }
            }
        }
        $walker->add_bundled();
        foreach ($hvps as [$d, $modname, $rel]) {
            $root = $this->doc($rel)->documentElement;
            $inner = $this->child($root, 'hvp');
            $jc = $inner ? $this->child($inner, 'json_content') : null;
            $params = $jc ? json_decode($jc->textContent) : null;
            if (!($params instanceof \stdClass)) {
                continue;
            }
            $lib = $this->childtext($inner, 'machine_name') . ' ' . $this->childtext($inner, 'major_version') . '.' .
                $this->childtext($inner, 'minor_version');
            $area = $this->activitylabel('hvp', $root);
            $changed = false;
            $walker->walk($params, $lib, '', function ($path, $text, $format, $ctx, $heuristic) use ($rel, $area, &$changed) {
                $new = ($this->visit)(
                    "$rel::json_content::$path",
                    $text,
                    $format,
                    $area,
                    'H5P' . $ctx,
                    $heuristic ? 'h5p-guess' : 'h5p'
                );
                if ($new !== null && $new !== $text) {
                    $changed = true;
                    return $new;
                }
                return null;
            });
            if ($changed) {
                $jc->textContent = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $this->dirty[$rel] = true;
            }
        }
    }

    /**

     * H5P packages stored as files (H5P activities, content bank, embedded H5P).

     */
    private function h5pfiles(): void {
        $labels = $this->contextlabels();
        foreach ($this->contentfiles(fn($fn) => (bool)preg_match('~\.h5p$~i', $fn)) as $hash => $records) {
            if (!$path = $this->content_path($hash)) {
                $this->warnings[] = get_string(
                    'warning_h5pmissing',
                    'local_plumglot',
                    $labels[$this->childtext($records[0], 'contextid')] ?? 'H5P'
                );
                continue;
            }
            $first = $records[0];
            $ids = array_map(fn($r) => (int)$r->getAttribute('id'), $records);
            $keybase = 'files.xml::file[' . min($ids) . ']';
            $area = $labels[$this->childtext($first, 'contextid')] ?? 'H5P';
            $area .= ' (' . $this->childtext($first, 'filename') . ')';
            // The original is only read (it may be linked to the site's own files); a changed package is written
            // next to it, on the same disk.
            $tmp = "$this->dir/files/h5p-" . random_string(8) . '.tmp';
            try {
                $changed = h5p::process_file($path, '', function ($p, $text, $format, $ctx, $heuristic) use ($keybase, $area) {
                    return ($this->visit)("$keybase::$p", $text, $format, $area, 'H5P' . $ctx, $heuristic ? 'h5p-guess' : 'h5p');
                }, $this->h5plang, $tmp);
            } catch (\Throwable $e) {
                @unlink($tmp);
                $this->warnings[] = get_string('warning_h5punreadable', 'local_plumglot', $area);
                continue;
            }
            if ($changed) {
                $newhash = sha1_file($tmp);
                $newdir = "$this->dir/files/" . substr($newhash, 0, 2);
                check_dir_exists($newdir);
                $size = filesize($tmp);
                rename($tmp, "$newdir/$newhash");
                $this->set_content($records, $hash, $newhash, $size);
            }
        }
    }

    /**
     * SCORM packages of a course by content, when this translation includes those made with Articulate Rise.
     *
     * @return DOMElement[][] contenthash => records
     */
    private function scormpackages(): array {
        if (!$this->scorm) {
            return [];
        }
        $packages = [];
        foreach ($this->contentfiles(fn($fn) => (bool)preg_match('~\.zip$~i', $fn)) as $hash => $records) {
            $records = array_filter($records, fn($r) => $this->childtext($r, 'component') === 'mod_scorm'
                && $this->childtext($r, 'filearea') === 'package');
            if ($records) {
                $packages[$hash] = array_values($records);
            }
        }
        return $packages;
    }

    /**
     * SCORM packages made with Articulate Rise (experimental, only when chosen for this translation).
     *
     * Moodle plays the unpacked files, not the package, so both get the same changes.
     */
    private function risefiles(): void {
        if (!$packages = $this->scormpackages()) {
            return;
        }
        $labels = $this->contextlabels();
        foreach ($packages as $hash => $records) {
            // The report says why a package is left as it is.
            if ((!$path = $this->content_path($hash)) || !$this->unpacked($path, $records)) {
                continue;
            }
            $ids = array_map(fn($r) => (int)$r->getAttribute('id'), $records);
            $keybase = 'files.xml::file[' . min($ids) . ']';
            $area = $labels[$this->childtext($records[0], 'contextid')] ?? 'SCORM';
            $tmp = "$this->dir/files/rise-" . random_string(8) . '.tmp';
            try {
                $result = rise::process_file($path, function ($p, $text, $format, $ctx) use ($keybase, $area) {
                    return ($this->visit)("$keybase::$p", $text, $format, $area, $ctx, 'rise');
                }, $this->h5plang, $tmp);
            } catch (\Throwable $e) {
                @unlink($tmp);
                foreach ($records as $record) {
                    $this->risefailed[$this->childtext($record, 'contextid')] = $e->getMessage();
                }
                continue;
            }
            if (!$result['changed']) {
                continue;
            }
            $newhash = sha1_file($tmp);
            check_dir_exists("$this->dir/files/" . substr($newhash, 0, 2));
            $size = filesize($tmp);
            rename($tmp, "$this->dir/files/" . substr($newhash, 0, 2) . "/$newhash");
            foreach ($result['changed'] as $name => $content) {
                $entryhash = sha1($content);
                check_dir_exists("$this->dir/files/" . substr($entryhash, 0, 2));
                file_put_contents("$this->dir/files/" . substr($entryhash, 0, 2) . "/$entryhash", $content);
                $this->set_content($this->unpacked_records($records, $name), '', $entryhash, strlen($content));
            }
            $this->set_content($records, $hash, $newhash, $size);
            $this->scormactivities($records, $hash, $newhash, $result['title']);
        }
    }

    /**
     * Activities whose package was to be translated, but keeps the original because a check failed.
     *
     * @return string[] activity folder => reason
     */
    public function rise_failures(): array {
        $out = [];
        foreach ($this->activities as [$d, , $rel]) {
            $contextid = $this->doc($rel)->documentElement->getAttribute('contextid');
            if (isset($this->risefailed[$contextid])) {
                $out[$d] = $this->risefailed[$contextid];
            }
        }
        return $out;
    }

    /**
     * Whether the unpacked files that would change are there and are the same as in the package.
     *
     * @param string $path package
     * @param DOMElement[] $records file records of the package
     * @return bool
     */
    private function unpacked(string $path, array $records): bool {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        $same = true;
        foreach (rise::changeable($zip) as $name) {
            $found = $this->unpacked_records($records, $name);
            $hash = sha1((string)$zip->getFromName($name));
            $same = $same && count($found) === count($records)
                && !array_filter($found, fn($r) => $this->childtext($r, 'contenthash') !== $hash);
        }
        $zip->close();
        return $same;
    }

    /**
     * Records of an unpacked file of a package, one for each activity that uses the package.
     *
     * @param DOMElement[] $records file records of the package
     * @param string $name name inside the package
     * @return DOMElement[]
     */
    private function unpacked_records(array $records, string $name): array {
        if ($this->scormcontent === null) {
            $this->scormcontent = [];
            foreach ($this->doc('files.xml')->getElementsByTagName('file') as $f) {
                if ($this->childtext($f, 'component') === 'mod_scorm' && $this->childtext($f, 'filearea') === 'content') {
                    $place = $this->childtext($f, 'contextid') . $this->childtext($f, 'filepath')
                        . $this->childtext($f, 'filename');
                    $this->scormcontent[$place] = $f;
                }
            }
        }
        return array_values(array_filter(array_map(
            fn($r) => $this->scormcontent[$this->childtext($r, 'contextid') . '/' . $name] ?? null,
            $records
        )));
    }

    /** @var DOMElement[]|null unpacked files of SCORM packages by context and path */
    private $scormcontent = null;

    /**
     * Tells SCORM activities about their changed package, so that Moodle does not take it for a new one, and
     * translates the course title in their table of contents.
     *
     * @param DOMElement[] $records file records of the package
     * @param string $oldhash
     * @param string $newhash
     * @param string[] $title [old, new]
     */
    private function scormactivities(array $records, string $oldhash, string $newhash, array $title): void {
        $contexts = array_map(fn($r) => $this->childtext($r, 'contextid'), $records);
        foreach ($this->activities as [, $modname, $rel]) {
            $root = $modname === 'scorm' ? $this->doc($rel)->documentElement : null;
            if (!$root || !in_array($root->getAttribute('contextid'), $contexts)) {
                continue;
            }
            $inner = $this->child($root, 'scorm');
            if ($this->childtext($inner, 'sha1hash') === $oldhash) {
                $this->set_child($inner, 'sha1hash', $newhash);
            }
            foreach ($inner->getElementsByTagName('title') as $el) {
                if ($title[0] !== '' && trim($el->textContent) === trim($title[0])) {
                    $el->textContent = strip_tags($title[1]);
                }
            }
            $this->dirty[$rel] = true;
        }
    }

    /**
     * What the report says about the packages when this translation includes those from Rise.
     *
     * @return array[] context id => list of report items
     */
    private function risereport(): array {
        $notes = [];
        foreach ($this->scormpackages() as $hash => $records) {
            $path = $this->content_path($hash);
            [$reason, $left] = $path ? rise::check($path) : [get_string('rise_notrise', 'local_plumglot'), 0];
            if ($reason === null && !$this->unpacked($path, $records)) {
                $reason = get_string('rise_unpacked', 'local_plumglot');
            }
            if ($reason !== null) {
                $lines = [['kind' => 'scormreason', 'name' => $reason]];
            } else {
                $lines = [['kind' => 'risetest', 'name' => '']];
                if ($left) {
                    $lines[] = ['kind' => 'riseleft', 'name' => (string)$left];
                }
                // Pictures, videos and sounds in the package stay as they are.
                foreach (rise::media($path) as $entry => $where) {
                    $lines[] = ['kind' => self::filekind($entry, (string)mimeinfo('type', $entry)),
                        'name' => $this->childtext($records[0], 'filename') . ': ' . $entry, 'src' => ['h5p', $hash, $entry],
                        'where' => $where];
                }
            }
            foreach ($records as $record) {
                $notes[$this->childtext($record, 'contextid')] = $lines;
            }
        }
        return $notes;
    }

    /** @var bool[] content hashes whose content came from the site's files, not from the backup */
    private $fetched = [];

    /**
     * Where the content of a file is in the backup.
     *
     * The backup is made for the same site, so it lists the files but leaves out their content; it is read from the
     * site's files instead. This also covers aliases, for example an H5P activity that links to an item of a shared
     * content bank. Only content that Plumglot wrote (translated packages and subtitles) is in the folder itself.
     *
     * @param string $hash
     * @return string|null path, or null when the content is not available
     */
    private function content_path(string $hash): ?string {
        global $DB;
        $path = "$this->dir/files/" . substr($hash, 0, 2) . "/$hash";
        if (file_exists($path)) {
            return $path;
        }
        $recs = $DB->get_records_select(
            'files',
            'contenthash = ? AND filesize > 0 AND referencefileid IS NULL',
            [$hash],
            'id',
            '*',
            0,
            1
        );
        if (!$rec = reset($recs)) {
            return null;
        }
        $this->fetched[$hash] = true;
        try {
            // Content is only read, so the site's own copy can be used where it is on this disk.
            $fs = get_file_storage();
            $file = $fs->get_file_instance($rec);
            if ($fs->get_file_system()->is_file_readable_locally_by_storedfile($file)) {
                return $fs->get_file_system()->get_local_path_from_storedfile($file);
            }
            check_dir_exists(dirname($path));
            $file->copy_content_to($path);
        } catch (\Throwable $e) {
            return null;
        }
        return file_exists($path) ? $path : null;
    }

    /**
     * Gives an alias the content of the file it links to, which the backup leaves out.
     *
     * @param DOMElement $f file record
     */
    private function resolve_alias(DOMElement $f): void {
        $reference = $this->childtext($f, 'reference');
        if ($reference === '' || $reference === '$@NULL@$' || $this->childtext($f, 'repositoryid') === '$@NULL@$') {
            return;
        }
        try {
            $fs = get_file_storage();
            $params = \file_storage::unpack_reference($reference, true);
            $source = $fs->get_file(
                $params['contextid'],
                $params['component'],
                $params['filearea'],
                $params['itemid'],
                $params['filepath'],
                $params['filename']
            );
        } catch (\Throwable $e) {
            return;
        }
        if (!$source || $source->is_directory()) {
            return;
        }
        $hash = $source->get_contenthash();
        if (!isset($this->contextlabels()[$source->get_contextid()])) {
            // The linked file is outside this course (for example a shared content bank), so the new course gets its
            // own translated copy instead of the link.
            $this->fetched[$hash] = true;
        }
        $this->set_child($f, 'contenthash', $hash);
        $this->set_child($f, 'filesize', (string)$source->get_filesize());
    }

    /**
     * Points file records at new content. Aliases whose source is not part of the backup become ordinary files,
     * so the new course gets the translated content and the shared original stays as it is.
     *
     * @param DOMElement[] $records
     * @param string $oldhash
     * @param string $newhash
     * @param int $size
     */
    private function set_content(array $records, string $oldhash, string $newhash, int $size): void {
        foreach ($records as $r) {
            $this->set_child($r, 'contenthash', $newhash);
            $this->set_child($r, 'filesize', (string)$size);
            if (!empty($this->fetched[$oldhash])) {
                foreach (['repositorytype', 'repositoryid', 'reference', 'referencefileid'] as $tag) {
                    if ($this->child($r, $tag)) {
                        $this->set_child($r, $tag, '$@NULL@$');
                    }
                }
            }
        }
        $this->dirty['files.xml'] = true;
    }

    /**
     * Labels for the contexts that files belong to.
     *
     * @return string[] contextid => label
     */
    private function contextlabels(): array {
        $labels = [];
        if ($doc = $this->doc('course/course.xml')) {
            $labels[$doc->documentElement->getAttribute('contextid')] = get_string('course');
        }
        foreach ($this->activities as [$d, $modname, $rel]) {
            $root = $this->doc($rel)->documentElement;
            $labels[$root->getAttribute('contextid')] = $this->activitylabel($modname, $root);
        }
        return $labels;
    }

    /**
     * File records that are course content (not user files or backups), grouped by content.
     *
     * @param callable $filter function(string $filename): bool
     * @return DOMElement[][] contenthash => records
     */
    private function contentfiles(callable $filter): array {
        $byhash = [];
        if ($doc = $this->doc('files.xml')) {
            foreach ($doc->getElementsByTagName('file') as $f) {
                $fn = $this->childtext($f, 'filename');
                if ($fn !== '.' && $filter($fn) && !in_array($this->childtext($f, 'component'), ['user', 'backup'])) {
                    $this->resolve_alias($f);
                    $byhash[$this->childtext($f, 'contenthash')][] = $f;
                }
            }
        }
        return $byhash;
    }

    /**

     * Subtitle files (WebVTT, SubRip) attached anywhere in the course.

     */
    private function subtitlefiles(): void {
        $labels = $this->contextlabels();
        foreach ($this->contentfiles([subtitles::class, 'is_subtitle']) as $hash => $records) {
            if (!$path = $this->content_path($hash)) {
                continue;
            }
            $data = file_get_contents($path);
            $first = $records[0];
            $ids = array_map(fn($r) => (int)$r->getAttribute('id'), $records);
            $keybase = 'files.xml::file[' . min($ids) . ']';
            $area = ($labels[$this->childtext($first, 'contextid')] ?? get_string('course'))
                . ' (' . $this->childtext($first, 'filename') . ')';
            $new = [];
            foreach (subtitles::cues($data) as $i => $text) {
                $t = ($this->visit)(
                    "$keybase::cue[$i]",
                    $text,
                    'text',
                    $area,
                    get_string('subtitles', 'local_plumglot'),
                    'subtitle'
                );
                if ($t !== null && $t !== $text) {
                    $new[$i] = $t;
                }
            }
            if ($new) {
                $out = subtitles::rebuild($data, $new);
                $newhash = sha1($out);
                $newdir = "$this->dir/files/" . substr($newhash, 0, 2);
                check_dir_exists($newdir);
                file_put_contents("$newdir/$newhash", $out);
                $this->set_content($records, $hash, $newhash, strlen($out));
            }
        }
    }

    /**
     * What stays in the original language: files that are not translated, and parts of activities and of the course
     * that the walk does not touch.
     *
     * @return array[] each with cm (activity folder such as page_9, or null), area, kind, name
     */
    public function inventory(): array {
        global $CFG, $DB;
        $items = [];
        $bycontext = [];
        if ($doc = $this->doc('course/course.xml')) {
            $root = $doc->documentElement;
            $bycontext[$root->getAttribute('contextid')] = [null, get_string('course')];
            // Custom course fields with text; dates, numbers, ticks and menu choices have none to translate.
            $cf = $this->child($root, 'customfields');
            foreach ($cf ? $this->elements($cf) : [] as $e) {
                $value = trim(strip_tags($this->childtext($e, 'value')));
                if (!in_array($this->childtext($e, 'type'), ['text', 'textarea']) || !self::has_words($value)) {
                    continue;
                }
                $short = $this->childtext($e, 'shortname');
                $name = $DB->get_field('customfield_field', 'name', ['shortname' => $short]) ?: $short;
                $items[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'customfield',
                    'name' => format_string($name) . ': ' . shorten_text($value, 80)];
            }
            $tags = $this->child($root, 'tags');
            if ($tags && ($n = count($this->elements($tags)))) {
                $items[] = ['cm' => null, 'area' => get_string('course'), 'kind' => 'tags', 'name' => (string)$n];
            }
        }
        $rise = $this->risereport();
        foreach ($this->activities as [$d, $modname, $rel]) {
            $root = $this->doc($rel)->documentElement;
            $label = $this->activitylabel($modname, $root);
            $bycontext[$root->getAttribute('contextid')] = [$d, $label];
            $inner = $this->child($root, $modname);
            $risenotes = $modname === 'scorm' ? ($rise[$root->getAttribute('contextid')] ?? []) : [];
            foreach ($risenotes as $note) {
                $items[] = ['cm' => $d, 'area' => $label] + $note;
            }
            $kind = match ($modname) {
                'scorm' => 'scorm', 'url' => 'url', 'customcert', 'certificate' => 'certificate', 'lti' => 'lti',
                'imscp' => 'package', default => null,
            };
            if ($kind && !$risenotes) {
                $name = $kind === 'url' && $inner ? $this->childtext($inner, 'externalurl') : '';
                $items[] = ['cm' => $d, 'area' => $label, 'kind' => $kind, 'name' => $name];
            }
            if ($modname === 'questionnaire' && $inner && !$inner->getElementsByTagName('survey')->length) {
                // Based on another course's public questionnaire: the backup leaves it out and the copy keeps using it.
                $items[] = ['cm' => $d, 'area' => $label, 'kind' => 'publicsurvey', 'name' => ''];
            }
            if (!empty($this->unknownfields[dirname($rel)])) {
                $items[] = ['cm' => $d, 'area' => $label, 'kind' => 'unknownfields',
                    'name' => implode(', ', $this->unknownfields[dirname($rel)])];
            }
        }
        // External links and online videos inside texts stay as they are.
        $links = [];
        $own = preg_quote(preg_replace('~^https?://~', '', $CFG->wwwroot), '~');
        $addlinks = function (?string $cm, string $label, array $urls) use (&$links, $own) {
            foreach ($urls as $u) {
                $kind = preg_match("~^https?://$own(/|$)~i", $u) ? 'sitelink' : (self::is_video_url($u) ? 'onlinevideo' : 'link');
                $links[($cm ?? '') . '|' . $u] = ['cm' => $cm, 'area' => $label, 'kind' => $kind, 'name' => $u];
            }
        };
        $addlinks(null, get_string('course'), $this->urls_in_xml($this->dir . '/course/course.xml'));
        foreach (glob($this->dir . '/sections/*/section.xml') ?: [] as $f) {
            $addlinks(null, get_string('course'), $this->urls_in_xml($f));
        }
        $addlinks(null, get_string('questionbank', 'question'), $this->urls_in_xml($this->dir . '/questions.xml'));
        foreach ($this->activities as [$d, $modname, $rel]) {
            $root = $this->doc($rel)->documentElement;
            $label = $this->activitylabel($modname, $root);
            $urls = $this->urls_in_xml("$this->dir/$rel");
            if ($modname === 'url' && ($inner = $this->child($root, 'url'))) {
                $urls = array_diff($urls, [$this->childtext($inner, 'externalurl')]);
            }
            if ($modname === 'hvp' && ($inner = $this->child($root, 'hvp'))) {
                $urls = array_merge($urls, self::urls_in_json($this->childtext($inner, 'json_content')));
            }
            $addlinks($d, $label, $urls);
        }
        foreach ($this->contentfiles(fn($fn) => (bool)preg_match('~\.h5p$~i', $fn)) as $hash => $records) {
            $path = $this->content_path($hash);
            $zip = new \ZipArchive();
            if (!$path || $zip->open($path) !== true) {
                continue;
            }
            $json = (string)$zip->getFromName('content/content.json');
            $urls = self::urls_in_json($json);
            $places = self::h5p_places(json_decode($json, true) ?: []);
            // Pictures, videos and sounds packed inside the H5P file stay as they are.
            $media = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string)$zip->getNameIndex($i);
                if (str_starts_with($entry, 'content/') && !str_ends_with($entry, '/') && $entry !== 'content/content.json') {
                    $media[] = substr($entry, strlen('content/'));
                }
            }
            $zip->close();
            // In the order they appear in the content.
            $order = array_flip(array_keys($places));
            usort($media, fn($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));
            // The same package can be used in several activities.
            foreach ($records as $record) {
                [$cm, $label] = $bycontext[$this->childtext($record, 'contextid')] ?? [null, get_string('course')];
                $addlinks($cm, $label, $urls);
                $h5pname = $this->childtext($record, 'filename');
                foreach ($media as $entry) {
                    $kind = self::filekind($entry, (string)mimeinfo('type', $entry));
                    if ($kind !== 'subtitle') {
                        $links[($cm ?? '') . '|' . $h5pname . '|' . $entry] = ['cm' => $cm, 'area' => $label,
                            'kind' => $kind, 'name' => "$h5pname: $entry", 'src' => ['h5p', $hash, "content/$entry"]]
                            + ($places[$entry] ?? []);
                    }
                }
            }
        }
        $items = array_merge($items, array_values($links));

        $translated = function (string $fn, string $hash): bool {
            if (!preg_match('~\.h5p$~i', $fn) && !subtitles::is_subtitle($fn)) {
                return false;
            }
            $path = $this->content_path($hash);
            if (preg_match('~\.h5p$~i', $fn)) {
                $zip = new \ZipArchive();
                $ok = $path && $zip->open($path) === true && $zip->getFromName('content/content.json') !== false;
                if ($ok) {
                    $zip->close();
                }
                return $ok;
            }
            return subtitles::is_subtitle($fn) && $path && subtitles::cues(file_get_contents($path));
        };
        $seen = [];
        foreach ($this->contentfiles(fn($fn) => true) as $hash => $records) {
            foreach ($records as $f) {
                $fn = $this->childtext($f, 'filename');
                $component = $this->childtext($f, 'component');
                $filearea = $this->childtext($f, 'filearea');
                // A SCORM or IMS package is listed once as a whole; H5P libraries and caches are not content.
                if (
                    in_array($component, ['mod_scorm', 'mod_imscp'])
                        || ($component === 'core_h5p' && in_array($filearea, ['libraries', 'cachedassets', 'export']))
                ) {
                    continue;
                }
                if ($translated($fn, $hash)) {
                    continue;
                }
                [$cm, $label] = $bycontext[$this->childtext($f, 'contextid')] ?? [null, get_string('course')];
                $key = "$cm|$fn|$hash";
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $item = ['cm' => $cm, 'area' => $label, 'kind' => self::filekind($fn, $this->childtext($f, 'mimetype')),
                    'name' => $fn, 'src' => ['file', $hash]];
                if ($component === 'mod_hvp' && $cm) {
                    $item += ($this->hvp_places($cm)[ltrim($this->childtext($f, 'filepath'), '/') . $fn] ?? []);
                } else if ($item['kind'] === 'image') {
                    $item += $this->img_uses()[$fn] ?? [];
                }
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * How the texts of the backup show each picture: its alternative text, and whether every use is marked as
     * decorative (empty alternative text or role="presentation", as the editors' "decorative" option writes it).
     *
     * @return array file name => ['alt' => string, 'decorative' => bool]
     */
    private function img_uses(): array {
        if ($this->imguses !== null) {
            return $this->imguses;
        }
        $this->imguses = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'xml' || $file->getSize() > 50 * 1024 * 1024) {
                continue;
            }
            $xml = file_get_contents($file->getPathname());
            if (!str_contains($xml, 'img')) {
                continue;
            }
            preg_match_all('~<img\b[^>]*>~i', html_entity_decode($xml, ENT_QUOTES | ENT_HTML5), $m);
            foreach ($m[0] as $tag) {
                if (!preg_match('~src\s*=\s*["\']@@PLUGINFILE@@/([^"\'?]+)~i', $tag, $src)) {
                    continue;
                }
                $name = rawurldecode(basename($src[1]));
                $hasalt = preg_match('~\balt\s*=\s*(["\'])(.*?)\1~is', $tag, $alt);
                $alttext = $hasalt ? trim($alt[2]) : '';
                $decorative = preg_match('~role\s*=\s*["\']presentation~i', $tag) || ($hasalt && $alttext === '');
                $old = $this->imguses[$name] ?? null;
                $this->imguses[$name] = [
                    'alt' => ($old['alt'] ?? '') ?: $alttext,
                    // One use that carries meaning is enough to list the picture as such.
                    'decorative' => ($old === null || $old['decorative']) && $decorative,
                ];
            }
        }
        return $this->imguses;
    }

    /**
     * External addresses in links, embedded frames and media of the texts in an XML file of the backup.
     *
     * @param string $file
     * @return string[]
     */
    private function urls_in_xml(string $file): array {
        global $CFG;
        if (!file_exists($file)) {
            return [];
        }
        // Texts are stored escaped inside the XML, so unescape before looking at their markup.
        $xml = file_get_contents($file);
        $urls = self::urls_in_html(htmlspecialchars_decode($xml, ENT_QUOTES | ENT_XML1));
        // The backup turns links to pages of this site into codes such as $@PAGEVIEWBYID*12@$. The restore points
        // codes for this course to the new course; others keep pointing where they did, for example to another course.
        $codes = '~\$@([A-Z]+?)(VIEWBYID|INDEX|BYCONTEXT|BYCONTEXTURLENCODED)\*(\d+)@\$([^\s"\'<&]*)~';
        if (preg_match_all($codes, $xml, $m, PREG_SET_ORDER)) {
            [$courseid, $cmids, $contextids] = $this->own_ids();
            foreach ($m as [, $name, $type, $id, $rest]) {
                if (str_starts_with($type, 'BYCONTEXT')) {
                    if ($name === 'PLUGINFILE' && !isset($contextids[(int)$id])) {
                        $urls[] = "$CFG->wwwroot/pluginfile.php/$id" . urldecode($rest);
                    }
                } else if ($name === 'COURSE' && $type === 'VIEWBYID') {
                    if ((int)$id !== $courseid) {
                        $urls[] = "$CFG->wwwroot/course/view.php?id=$id";
                    }
                } else if ($type === 'VIEWBYID' && !isset($cmids[(int)$id])) {
                    $urls[] = "$CFG->wwwroot/mod/" . strtolower($name) . "/view.php?id=$id";
                } else if ($type === 'INDEX' && (int)$id !== $courseid) {
                    $urls[] = "$CFG->wwwroot/mod/" . strtolower($name) . "/index.php?id=$id";
                }
            }
        }
        return array_values(array_unique($urls));
    }

    /** @var array|null id of the original course and its activities */
    private $ownids = null;

    /**
     * Id of the original course, and ids of the activities in the backup.
     *
     * @return array [course id, cmid => true, contextid => true]
     */
    private function own_ids(): array {
        if ($this->ownids === null) {
            $info = $this->doc('moodle_backup.xml');
            $courseid = $info ? (int)($info->getElementsByTagName('original_course_id')->item(0)?->textContent) : 0;
            $cmids = [];
            $contextids = [];
            foreach ($this->activities as [, , $rel]) {
                $root = $this->doc($rel)->documentElement;
                $cmids[(int)$root->getAttribute('moduleid')] = true;
                $contextids[(int)$root->getAttribute('contextid')] = true;
            }
            if ($course = $this->doc('course/course.xml')) {
                $contextids[(int)$course->documentElement->getAttribute('contextid')] = true;
            }
            $blocks = array_merge(
                glob($this->dir . '/course/blocks/*/block.xml') ?: [],
                glob($this->dir . '/activities/*/blocks/*/block.xml') ?: []
            );
            foreach ($blocks as $f) {
                if (preg_match('~contextid="(\d+)"~', (string)file_get_contents($f, false, null, 0, 500), $bm)) {
                    $contextids[(int)$bm[1]] = true;
                }
            }
            $this->ownids = [$courseid, $cmids, $contextids];
        }
        return $this->ownids;
    }

    /**
     * Where each file of an H5P content appears, for example "Slide 3 › Picture: Cow", with its alternative text.
     *
     * @param array $content content.json, decoded
     * @return array[] path inside content/ => ['where' => string, 'alt' => string]
     */
    public static function h5p_places(array $content): array {
        $places = [];
        $walk = function ($node, array $crumbs, ?array $parent) use (&$walk, &$places) {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['path']) && is_string($node['path']) && !preg_match('~^https?://~', $node['path'])) {
                $path = preg_replace('~#tmp$~', '', $node['path']);
                $alt = is_array($parent) ? trim(strip_tags((string)($parent['alt'] ?? $parent['title'] ?? ''))) : '';
                $places[$path] ??= ['where' => implode(' › ', array_slice(array_filter($crumbs), -3)), 'alt' => $alt,
                    'decorative' => is_array($parent) && !empty($parent['decorative'])];
                return;
            }
            $islist = array_is_list($node);
            $heading = '';
            foreach ($node as $k => $v) {
                if (!is_array($v)) {
                    continue;
                }
                $crumb = '';
                if ($islist) {
                    $title = trim(strip_tags((string)($v['metadata']['title'] ?? $v['content']['metadata']['title'] ?? '')));
                    $title = preg_match('~^Untitled~', $title) ? '' : $title;
                    if (!str_contains(json_encode($v), '"path"')) {
                        // A part without files, such as a text: its title names the parts after it.
                        $heading = $title ?: $heading;
                        continue;
                    }
                    $list = $crumbs['_list'] ?? '';
                    $number = ($list !== '' && count($node) > 1) ? ' ' . ($k + 1) : '';
                    $alt = trim(strip_tags((string)($v['content']['params']['alt'] ?? $v['params']['alt'] ?? '')));
                    $own = $title !== '' ? $title : (($heading !== '' && $alt !== '') ? $alt : trim($list . $number));
                    $crumb = trim(($heading !== '' ? "$heading › " : '') . $own, ' ›');
                }
                $next = $crumbs;
                unset($next['_list']);
                if ($crumb !== '') {
                    $next[] = $crumb;
                }
                if (!$islist && array_is_list($v) && $v) {
                    $next['_list'] = h5p_labels::LIST_NAMES[$k] ?? '';
                }
                $walk($v, $next, $node);
            }
        };
        $walk($content, [], null);
        return $places;
    }

    /** @var array[]|null mod_hvp activity folder => places of its files */
    private $hvpplaces = null;

    /**
     * Places of the files of a mod_hvp activity, from its content.
     *
     * @param string $cm activity folder
     * @return array[]
     */
    private function hvp_places(string $cm): array {
        if (!isset($this->hvpplaces[$cm])) {
            $this->hvpplaces[$cm] = [];
            $modname = explode('_', $cm)[0];
            $doc = $this->doc("activities/$cm/$modname.xml");
            $inner = $doc ? $this->child($doc->documentElement, 'hvp') : null;
            if ($inner) {
                $this->hvpplaces[$cm] = self::h5p_places(json_decode($this->childtext($inner, 'json_content'), true) ?: []);
            }
        }
        return $this->hvpplaces[$cm];
    }

    /**
     * Addresses in the markup of a text, also those on this site.
     *
     * @param string $html
     * @return string[]
     */
    private static function urls_in_html(string $html): array {
        global $CFG;
        preg_match_all('~\b(?:href|src|data)\s*=\s*["\']\s*(https?://[^"\'\s<>]+)~i', $html, $m);
        return array_values(array_unique(array_map(fn($u) => html_entity_decode($u, ENT_QUOTES), $m[1])));
    }

    /**
     * External addresses in H5P content: plain address values and links inside its texts.
     *
     * @param string $json
     * @return string[]
     */
    private static function urls_in_json(string $json): array {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $urls = [];
        array_walk_recursive($data, function ($v, $k) use (&$urls) {
            if (!is_string($v)) {
                return;
            }
            if (preg_match('~^https?://\S+$~i', trim($v)) && !in_array($k, ['license', 'licenseUrl', 'source'], true)) {
                $urls = array_merge($urls, self::urls_in_html('href="' . trim($v) . '"'));
            } else if (stripos($v, 'http') !== false) {
                $urls = array_merge($urls, self::urls_in_html($v));
            }
        });
        return array_values(array_unique($urls));
    }

    /**
     * Whether an address is an online video.
     *
     * @param string $url
     * @return bool
     */
    private static function is_video_url(string $url): bool {
        return (bool)preg_match('~(youtube\.com|youtu\.be|youtube-nocookie\.com|vimeo\.com|dailymotion\.com|wistia\.|kaltura\.|'
            . '\.(mp4|webm|ogv|m3u8)(\?|$))~i', $url);
    }

    /**
     * Kind of file for the report.
     *
     * @param string $filename
     * @param string $mimetype
     * @return string document, image, video, audio, subtitle, archive or other
     */
    private static function filekind(string $filename, string $mimetype): string {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (subtitles::is_subtitle($filename)) {
            return 'subtitle';
        }
        if ($ext === 'h5p') {
            return 'h5p';
        }
        if (str_starts_with($mimetype, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mimetype, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mimetype, 'audio/')) {
            return 'audio';
        }
        if (in_array($ext, ['zip', 'rar', '7z', 'gz', 'tar'])) {
            return 'archive';
        }
        $documents = ['pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'ppt', 'pptx', 'odp', 'xls', 'xlsx', 'ods', 'csv', 'epub'];
        if (in_array($ext, $documents)) {
            return 'document';
        }
        return 'other';
    }

    /**
     * Activities in course order, as in the backup.
     *
     * @return array[] each with cm (activity folder) and modname
     */
    public function activity_order(): array {
        $out = [];
        $doc = $this->doc('moodle_backup.xml');
        $info = $doc ? $this->child($doc->documentElement, 'information') : null;
        $contents = $info ? $this->child($info, 'contents') : null;
        $acts = $contents ? $this->child($contents, 'activities') : null;
        foreach ($acts ? $this->elements($acts) : [] as $a) {
            $out[] = ['cm' => $this->childtext($a, 'directory') ? basename($this->childtext($a, 'directory')) : '',
                'modname' => $this->childtext($a, 'modulename'), 'sectionid' => $this->childtext($a, 'sectionid')];
        }
        return $out;
    }

    /**

     * Titles repeated in moodle_backup.xml for the restore screens.

     */
    private function restoretitles(): void {
        $doc = $this->doc('moodle_backup.xml');
        $info = $doc ? $this->child($doc->documentElement, 'information') : null;
        $contents = $info ? $this->child($info, 'contents') : null;
        if (!$contents) {
            return;
        }
        foreach (['activities', 'sections'] as $grp) {
            $g = $this->child($contents, $grp);
            if (!$g) {
                continue;
            }
            foreach ($this->elements($g) as $item) {
                if ($el = $this->child($item, 'title')) {
                    $this->leaf('moodle_backup.xml', $el, get_string('restore'), get_string('name'), 'restore');
                }
            }
        }
    }
}
