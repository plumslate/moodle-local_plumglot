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

namespace local_plumglot\form;

defined('MOODLE_INTERNAL') || die();
use local_plumglot\local\job;

require_once($CFG->libdir . '/formslib.php');

/**
 * "Translate this course" form.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_form extends \moodleform {
    /**
     * Languages for the target menu, grouped.
     *
     * @return array
     */
    public static function language_groups(): array {
        $installed = job::installed_names();
        $all = get_string_manager()->get_list_of_languages();
        asort($all);
        $allowed = self::allowed_languages();
        $groups = [get_string('installedlanguages', 'local_plumglot') => [],
            get_string('otherlanguages', 'local_plumglot') => []];
        $keys = array_keys($groups);
        $groups[$keys[0]][''] = get_string('choosedots');
        foreach ($installed as $code => $name) {
            if (!$allowed || in_array($code, $allowed)) {
                $groups[$keys[0]][$code] = $name;
            }
        }
        $installedbase = array_map(fn($c) => explode('_', $c)[0], array_keys($installed));
        foreach ($all as $code => $name) {
            if ($allowed && !in_array($code, $allowed)) {
                continue;
            }
            if (!in_array($code, $installedbase)) {
                // ISO names such as "Spanish; Castilian": the first name is enough.
                $groups[$keys[1]][$code] = preg_replace('~;.*$~', '', $name);
            }
        }
        return array_filter($groups, fn($g) => count($g) > 0);
    }

    /**
     * The target languages the administrator allows; empty means all.
     *
     * @return string[]
     */
    public static function allowed_languages(): array {
        return \local_plumglot\admin_setting_languages::codes((string)get_config('local_plumglot', 'allowedlangs'));
    }

    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $course = $this->_customdata['course'];

        $mform->addElement('hidden', 'courseid', $course->id);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement(
            'selectgroups',
            'targetlang',
            get_string('targetlang', 'local_plumglot'),
            self::language_groups(),
            ['data-region' => 'targetlang']
        );
        $mform->addHelpButton('targetlang', 'targetlang', 'local_plumglot');
        $mform->addRule('targetlang', get_string('unknownlanguage', 'local_plumglot'), 'required', null, 'client');

        $sources = ['' => get_string('detectlanguage', 'local_plumglot')] + job::installed_names();
        $mform->addElement('select', 'sourcelang', get_string('sourcelang', 'local_plumglot'), $sources);

        $mform->addElement('header', 'newcoursehdr', get_string('newcourse', 'local_plumglot'));
        $mform->setExpanded('newcoursehdr', true);
        $mform->addElement(
            'text',
            'fullname',
            get_string('newfullname', 'local_plumglot'),
            ['size' => 60, 'data-region' => 'fullname', 'placeholder' => get_string('newfullname_empty', 'local_plumglot')]
        );
        $mform->setType('fullname', PARAM_TEXT);
        $mform->addElement(
            'text',
            'shortname',
            get_string('newshortname', 'local_plumglot'),
            ['size' => 30, 'data-region' => 'shortname', 'data-original' => $course->shortname]
        );
        $mform->setType('shortname', PARAM_TEXT);
        $mform->addRule('shortname', null, 'required', null, 'client');
        $categories = \core_course_category::make_categories_list('moodle/course:create');
        $mform->addElement('select', 'categoryid', get_string('newcategory', 'local_plumglot'), $categories);
        $mform->setDefault('categoryid', $course->category);

        $mform->addElement('header', 'stylehdr', get_string('moreoptions', 'local_plumglot'));
        $mform->setExpanded('stylehdr', false);
        $mform->addElement('select', 'tone', get_string('tone', 'local_plumglot'), [
            '' => get_string('tone_neutral', 'local_plumglot'),
            'formal' => get_string('tone_formal', 'local_plumglot'),
            'informal' => get_string('tone_informal', 'local_plumglot'),
        ]);
        $mform->setDefault('tone', (string)get_config('local_plumglot', 'defaulttone'));
        $mform->addElement(
            'textarea',
            'glossary',
            get_string('glossary', 'local_plumglot'),
            ['rows' => 4, 'cols' => 50, 'placeholder' => get_string('glossaryplaceholder', 'local_plumglot')]
        );
        $mform->setType('glossary', PARAM_TEXT);
        $mform->addHelpButton('glossary', 'glossary', 'local_plumglot');
        $mform->addElement('textarea', 'extra', get_string('extra', 'local_plumglot'), ['rows' => 3, 'cols' => 50]);
        $mform->setType('extra', PARAM_TEXT);
        $mform->setDefault('extra', (string)get_config('local_plumglot', 'extra'));
        // Examples stay visible, so people see what they can ask for.
        $mform->addElement('static', 'extraexamples', '', \html_writer::div(
            get_string('extra_examples', 'local_plumglot'),
            'local_plumglot-examples text-muted small'
        ));
        $mform->addElement('advcheckbox', 'setlang', '', get_string('setcourselang', 'local_plumglot'));
        $mform->addHelpButton('setlang', 'setcourselang', 'local_plumglot');
        $mform->setDefault('setlang', (int)get_config('local_plumglot', 'defaultsetlang'));

        if (get_config('local_plumglot', 'rise')) {
            $this->scorm_choice((int)$course->id);
        }

        foreach (['scorm', 'scormnone'] as $name) {
            if ($mform->elementExists($name)) {
                $mform->closeHeaderBefore($name);
            }
        }
        $this->add_action_buttons(true, get_string(
            get_config('local_plumglot', 'confirmestimate') !== '0' ? 'prepare' : 'starttranslation',
            'local_plumglot'
        ));
    }

    /**
     * Lets people choose whether SCORM packages are translated too, if the course has any.
     *
     * @param int $courseid
     */
    private function scorm_choice(int $courseid): void {
        $mform = $this->_form;
        $survey = \local_plumglot\local\rise::survey($courseid);
        if (!$survey['total']) {
            return;
        }
        $kept = '';
        if ($survey['others']) {
            $n = count($survey['others']);
            $summary = get_string($n === 1 ? 'scorm_kept1' : 'scorm_kept', 'local_plumglot', $n);
            $others = array_map(fn($o) => s(html_entity_decode($o[0])) . ': ' . s($o[1]), $survey['others']);
            $kept = \html_writer::tag(
                'details',
                \html_writer::tag('summary', $summary) . \html_writer::alist($others, ['class' => 'mb-0']),
                ['class' => 'mt-2']
            );
        }
        $badge = \html_writer::span(
            get_string('experimental', 'local_plumglot'),
            'badge bg-warning text-dark badge-warning ms-2 ml-2'
        );
        if ($survey['rise']) {
            $one = count($survey['rise']) === 1;
            $mform->addElement('advcheckbox', 'scorm', get_string('scorm', 'local_plumglot'), get_string(
                $one ? 'scorm_choice1' : 'scorm_choice',
                'local_plumglot',
                count($survey['rise'])
            ) . $badge);
            $mform->setDefault('scorm', 0);
            $help = \html_writer::div(implode(', ', array_map(fn($n) => s(html_entity_decode($n)), $survey['rise'])))
                . \html_writer::div(get_string($one ? 'scorm_choice_help1' : 'scorm_choice_help', 'local_plumglot'));
        } else {
            $help = \html_writer::div(get_string('scorm_none', 'local_plumglot'));
        }
        $mform->addElement('static', $survey['rise'] ? 'scorminfo' : 'scormnone', $survey['rise'] ? '' :
            get_string('scorm', 'local_plumglot'), \html_writer::div($help . $kept, 'text-muted small'));
    }

    #[\Override]
    public function validation($data, $files) {
        global $CFG, $DB;
        $errors = parent::validation($data, $files);
        if (empty($data['targetlang'])) {
            $errors['targetlang'] = get_string('unknownlanguage', 'local_plumglot');
        } else if (($allowed = self::allowed_languages()) && !in_array($data['targetlang'], $allowed)) {
            $errors['targetlang'] = get_string('unknownlanguage', 'local_plumglot');
        } else if (
            !empty($data['sourcelang'])
            && job::base_language($data['sourcelang']) === job::base_language($data['targetlang'])
        ) {
            $errors['targetlang'] = get_string('samelanguage', 'local_plumglot');
        }
        if (empty($errors['targetlang']) && empty($data['sourcelang'])) {
            // Nobody said what language the course is in. If it seems to be the target language, ask.
            $lang = $this->_customdata['course']->lang ?: $CFG->lang;
            if (job::base_language($lang) === job::base_language($data['targetlang'])) {
                $errors['sourcelang'] = get_string('samelanguage_ask', 'local_plumglot', job::language_name($data['targetlang']));
            }
        }
        if (!empty($data['shortname']) && $DB->record_exists('course', ['shortname' => trim($data['shortname'])])) {
            $errors['shortname'] = get_string('shortnametaken', 'local_plumglot');
        }
        $needed = job::space_needed(
            (int)$this->_customdata['course']->id,
            !empty($data['scorm'])
        );
        $free = @disk_free_space($CFG->dataroot);
        if ($free !== false && $free < $needed) {
            $errors['targetlang'] = get_string('error_diskspace', 'local_plumglot', (object)['needed' => display_size($needed),
                'free' => display_size((int)$free)]);
        }
        return $errors;
    }
}
