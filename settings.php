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

/**
 * Admin settings.
 *
 * @package    local_plumglot
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Outside the check below: managers may see the list without being site administrators.
$ADMIN->add('courses', new admin_externalpage(
    'local_plumglot_jobs',
    get_string('alljobs', 'local_plumglot'),
    new moodle_url('/local/plumglot/jobs.php'),
    'local/plumglot:translate'
));

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_plumglot', get_string('pluginname', 'local_plumglot'));
    $ADMIN->add('localplugins', $settings);
    $settings->add(new admin_setting_configselect(
        'local_plumglot/engine',
        get_string('engine', 'local_plumglot'),
        get_string('engine_desc', 'local_plumglot'),
        'ai',
        [
            'ai' => get_string('engine_ai', 'local_plumglot'),
            'test' => get_string('engine_test', 'local_plumglot'),
        ]
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_plumglot/extra',
        get_string('extra', 'local_plumglot'),
        get_string('extra_desc', 'local_plumglot') . ' ' . get_string('extra_examples', 'local_plumglot'),
        ''
    ));
    $settings->add(new admin_setting_heading(
        'local_plumglot/defaultsheading',
        get_string('defaultsheading', 'local_plumglot'),
        ''
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_plumglot/siteglossary',
        get_string('siteglossary', 'local_plumglot'),
        get_string('siteglossary_desc', 'local_plumglot'),
        '',
        PARAM_RAW,
        60,
        8
    ));
    $settings->add(new \local_plumglot\admin_setting_languages(
        'local_plumglot/allowedlangs',
        get_string('allowedlangs', 'local_plumglot'),
        get_string('allowedlangs_desc', 'local_plumglot'),
        '',
        PARAM_RAW_TRIMMED,
        40
    ));
    $settings->add(new admin_setting_configselect(
        'local_plumglot/defaulttone',
        get_string('defaulttone', 'local_plumglot'),
        '',
        '',
        [
            '' => get_string('tone_neutral', 'local_plumglot'),
            'formal' => get_string('tone_formal', 'local_plumglot'),
            'informal' => get_string('tone_informal', 'local_plumglot'),
        ]
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_plumglot/defaultreview',
        get_string('defaultreview', 'local_plumglot'),
        get_string('defaultreview_desc', 'local_plumglot'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_plumglot/defaultsetlang',
        get_string('setcourselang', 'local_plumglot'),
        get_string('defaultsetlang_desc', 'local_plumglot'),
        0
    ));
    $settings->add(new admin_setting_heading(
        'local_plumglot/costsheading',
        get_string('costsheading', 'local_plumglot'),
        get_string('costsheading_desc', 'local_plumglot')
    ));
    $settings->add(new admin_setting_configtext(
        'local_plumglot/priceinput',
        get_string('priceinput', 'local_plumglot'),
        get_string('priceinput_desc', 'local_plumglot'),
        '',
        PARAM_RAW_TRIMMED,
        8
    ));
    $settings->add(new admin_setting_configtext(
        'local_plumglot/priceoutput',
        get_string('priceoutput', 'local_plumglot'),
        get_string('priceoutput_desc', 'local_plumglot'),
        '',
        PARAM_RAW_TRIMMED,
        8
    ));
    $settings->add(new admin_setting_configtext(
        'local_plumglot/currency',
        get_string('currency', 'local_plumglot'),
        get_string('currency_desc', 'local_plumglot'),
        'USD',
        PARAM_ALPHA,
        4
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_plumglot/confirmestimate',
        get_string('confirmestimate', 'local_plumglot'),
        get_string('confirmestimate_desc', 'local_plumglot'),
        1
    ));
    $settings->add(new admin_setting_heading(
        'local_plumglot/advancedheading',
        get_string('advancedheading', 'local_plumglot'),
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_plumglot/rise',
        get_string('rise', 'local_plumglot'),
        get_string('rise_desc', 'local_plumglot'),
        0
    ));
    $settings->add(new admin_setting_configtext(
        'local_plumglot/batchsize',
        get_string('batchsize', 'local_plumglot'),
        get_string('batchsize_desc', 'local_plumglot'),
        40,
        PARAM_INT
    ));
}
