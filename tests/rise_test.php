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

use local_plumglot\local\job;
use local_plumglot\local\report;
use local_plumglot\local\rise;

/**
 * Tests of the experimental translation of Articulate Rise packages, with small packages made here.
 *
 * @package    local_plumglot
 * @category   test
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_plumglot\local\rise
 * @covers     \local_plumglot\local\backup_walker
 */
final class rise_test extends \advanced_testcase {
    /**
     * Course data like in a published package.
     *
     * @return array
     */
    private static function data(): array {
        return ['course' => ['id' => 'abcDEF123456789012', 'title' => 'Bees & flowers', 'empty' => (object)[], 'ratio' => 1.0,
            'exportSettings' => ['title' => 'Bees & flowers'], 'lessons' => [
                ['id' => 'lesson1', 'type' => 'blocks', 'title' => 'Why bees matter', 'items' => [
                    ['type' => 'text', 'family' => 'text', 'items' => [
                        ['id' => 'x1', 'paragraph' => '<p>Bees visit flowers.</p>'],
                    ]],
                    ['type' => 'code', 'family' => 'code', 'items' => [['id' => 'x2', 'title' => 'var a = "Hello there you";']]],
                    ['type' => 'image', 'family' => 'image', 'items' => [['id' => 'x3', 'caption' => 'A bee',
                        'media' => ['image' => ['crushedKey' => 'bee.png', 'originalUrl' => 'my bee photo one.png']]]]],
                ]],
                ['id' => 'lesson2', 'type' => 'quiz', 'title' => 'Quiz', 'items' => [
                    ['id' => 1, 'title' => 'Do bees fly?', 'correct' => 1, 'answers' => [
                        ['id' => 1, 'title' => 'Yes'], ['id' => 2, 'title' => 'No']]],
                ]],
            ]], 'labelSet' => ['id' => 'l1', 'iso639Code' => 'en', 'labels' => ['courseStart' => 'START COURSE']]];
    }

    /**
     * Writes a package.
     *
     * @param array $data
     * @param string $version how the course data is stored: inline, locale, or none
     * @return string path below the Moodle folder, as the SCORM generator needs it
     */
    private function package(array $data, string $version): string {
        $blob = base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $path = make_request_directory() . '/bees.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('imsmanifest.xml', '<?xml version="1.0"?>
            <manifest identifier="m1" version="1" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
              xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
            <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
            <organizations default="o"><organization identifier="o"><title>Bees &amp; flowers</title>
            <item identifier="i1" identifierref="r1"><title>Bees &amp; flowers</title></item></organization></organizations>
            <resources><resource identifier="r1" type="webcontent" adlcp:scormtype="sco" href="scormdriver/indexAPI.html"/>
            </resources></manifest>');
        $zip->addFromString('scormdriver/indexAPI.html', '<html></html>');
        $script = $version === 'inline' ? "function f() { return deserialize(\"$blob\") }" : '';
        $zip->addFromString('scormcontent/index.html', "<html lang=\"en\"><title>Bees &amp; flowers</title><script>$script\n"
            . "var quizId = 'lesson2';</script></html>");
        if ($version === 'locale') {
            $zip->addFromString('scormcontent/locales/und.js', "__resolveJsonp(\"course:und\",\"$blob\")");
        }
        $zip->addFromString('scormcontent/assets/bee.png', 'png');
        $zip->close();
        return $path;
    }

    /**
     * Versions of Rise.
     *
     * @return array
     */
    public static function versions(): array {
        return ['data in the page' => ['inline', 'scormcontent/index.html'],
            'data in a file of its own' => ['locale', 'scormcontent/locales/und.js']];
    }

    /**
     * A picture is named after its caption, never after the program code of a block before it.
     */
    public function test_places_of_pictures(): void {
        $this->resetAfterTest();
        $data = self::data();
        $this->assertSame(['scormcontent/assets/bee.png' => 'A bee'], rise::media($this->package($data, 'inline')));
        unset($data['course']['lessons'][0]['items'][2]['items'][0]['caption']);
        $this->assertSame(['scormcontent/assets/bee.png' => 'Why bees matter'], rise::media($this->package($data, 'inline')));
    }

    /**
     * Only texts change.
     *
     * @dataProvider versions
     * @param string $version
     * @param string $file
     */
    public function test_only_texts_change(string $version, string $file): void {
        $path = $this->package(self::data(), $version);
        $new = make_request_directory() . '/new.zip';
        $seen = [];
        $result = rise::process_file($path, function ($key, $text) use (&$seen) {
            $seen[] = $text;
            return "[$text]";
        }, 'es', $new);
        $this->assertEqualsCanonicalizing(['Bees & flowers', 'Why bees matter', '<p>Bees visit flowers.</p>', 'A bee', 'Quiz',
            'Do bees fly?', 'Yes', 'No', 'START COURSE'], $seen);
        $this->assertSame(1, $result['left'], 'The code block is reported');

        $zip = new \ZipArchive();
        $zip->open($new);
        preg_match('~"(eyJ[^"]+)"~', $zip->getFromName($file), $m);
        $raw = base64_decode($m[1]);
        $this->assertStringContainsString('"empty":{}', $raw);
        $this->assertStringContainsString('"ratio":1.0', $raw);
        $data = json_decode($raw, true);
        $this->assertSame('es', $data['labelSet']['iso639Code']);
        $this->assertSame('var a = "Hello there you";', $data['course']['lessons'][0]['items'][1]['items'][0]['title']);
        $this->assertSame(1, $data['course']['lessons'][1]['items'][0]['correct']);
        $this->assertSame('[Yes]', $data['course']['lessons'][1]['items'][0]['answers'][0]['title']);
        $index = $zip->getFromName('scormcontent/index.html');
        $this->assertStringContainsString("var quizId = 'lesson2';", $index);
        $this->assertStringContainsString('<html lang="es"><title>[Bees &amp; flowers]</title>', $index);
        $this->assertSame(2, substr_count($zip->getFromName('imsmanifest.xml'), '<title>[Bees &amp; flowers]</title>'));
    }

    public function test_other_packages_are_refused(): void {
        global $CFG;
        [$reason] = rise::check($CFG->dirroot . '/mod/scorm/tests/packages/singlescobasic.zip');
        $this->assertSame(get_string('rise_notrise', 'local_plumglot'), $reason);
        [$reason] = rise::check($this->package(self::data(), 'none'));
        $this->assertSame(get_string('rise_notrise', 'local_plumglot'), $reason);
        $data = self::data();
        $data['l10n'] = ['translations' => ['es' => ['a' => 'Hola']]];
        [$reason] = rise::check($this->package($data, 'inline'));
        $this->assertSame(get_string('rise_multilang', 'local_plumglot'), $reason);
        [$reason] = rise::check($this->package(self::data(), 'inline'));
        $this->assertNull($reason);
    }

    /**
     * The choice in the settings and for the translation.
     *
     * @return array
     */
    public static function choices(): array {
        return ['both on' => [1, 1, true], 'not chosen' => [1, 0, false], 'switched off for the site' => [0, 1, false]];
    }

    /**
     * A course with a package is translated only when that is allowed and chosen.
     *
     * @dataProvider choices
     * @param int $site
     * @param int $chosen
     * @param bool $expected
     */
    public function test_course(int $site, int $chosen, bool $expected): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('engine', 'test', 'local_plumglot');
        set_config('rise', $site, 'local_plumglot');
        set_config('confirmestimate', 1, 'local_plumglot');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        // The generator only takes packages from below the Moodle folder.
        $relative = str_repeat('../', substr_count(trim($CFG->dirroot, '/'), '/') + 1)
            . ltrim($this->package(self::data(), 'locale'), '/');
        $scorm = $gen->create_module('scorm', ['course' => $course->id, 'name' => 'Bees', 'packagefilepath' => $relative]);
        $survey = rise::survey((int)$course->id);
        $this->assertSame([1, ['Bees'], []], [$survey['total'], $survey['rise'], $survey['others']]);

        $job = job::create((object)['targetlang' => 'es', 'sourcelang' => '', 'fullname' => 'Bees es', 'shortname' => 'bees_es',
            'categoryid' => $course->category, 'review' => 0, 'scorm' => $chosen], $course->id);
        job::run($job->id);
        // The estimate shown before translating counts the texts of the package, if they are to be translated.
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('estimate', $job->status, (string)$job->errormsg);
        $inpackage = $DB->record_exists_select(job::STRTABLE, "jobid = ? AND source = 'Why bees matter'", [$job->id]);
        $this->assertSame($expected, $inpackage);
        // It leaves out the texts that nobody sees, and the course name, because that was typed.
        $this->assertSame(job::counts($job->id)['new'], json_decode($job->costs, true)['est']['texts']);
        job::start_translating($job);
        job::run($job->id);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $this->assertSame('done', $job->status, (string)$job->errormsg);

        $new = $DB->get_record('scorm', ['course' => $job->newcourseid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('scorm', $new->id);
        $fs = get_file_storage();
        $contextid = \context_module::instance($cm->id)->id;
        $package = $fs->get_file($contextid, 'mod_scorm', 'package', 0, '/', $new->reference);
        $unpacked = $fs->get_file($contextid, 'mod_scorm', 'content', 0, '/scormcontent/locales/', 'und.js');
        $zip = new \ZipArchive();
        $zip->open($fs->get_file_system()->get_local_path_from_storedfile($package));
        $this->assertSame($zip->getFromName('scormcontent/locales/und.js'), $unpacked->get_content());
        $this->assertSame($package->get_contenthash(), $new->sha1hash);
        preg_match('~"(eyJ[^"]+)"~', $unpacked->get_content(), $m);
        $this->assertSame($expected, str_contains(base64_decode($m[1]), '⟪Why bees matter⟫'));
        $this->assertSame($expected, $DB->record_exists('scorm_scoes', ['scorm' => $new->id, 'title' => '⟪Bees & flowers⟫']));
        // Settings that Moodle reads from the manifest keep their names.
        $names = fn($id) => $DB->get_fieldset_sql('SELECT d.name FROM {scorm_scoes_data} d JOIN {scorm_scoes} s ON s.id = d.scoid
            WHERE s.scorm = ? ORDER BY d.id', [$id]);
        $this->assertContains('isvisible', $names($scorm->id));
        $this->assertSame($names($scorm->id), $names($new->id));
        $this->assertCount($expected ? 1 : 0, report::context($job)['scorm']);
        $todo = report::summary($job)['left'];
        job::tick($job, substr(md5("scorm_$scorm->cmid|risetest|"), 0, 16), true);
        $job = $DB->get_record(job::TABLE, ['id' => $job->id]);
        $left = report::summary($job)['left'];
        $this->assertSame($expected ? $todo - 1 : $todo, $left, 'Testing the package is on the to-do list.');

        // The original is unchanged, and an update would warn about attempts.
        $this->assertSame($scorm->sha1hash, $DB->get_field('scorm', 'sha1hash', ['id' => $scorm->id]));
        $this->assertSame([], job::learner_data($job));
        $DB->insert_record('scorm_attempt', ['userid' => 2, 'scormid' => $new->id, 'attempt' => 1]);
        $this->assertCount(1, job::learner_data($job));
    }
}
