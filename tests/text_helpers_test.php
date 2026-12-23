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

use local_plumglot\local\checker;
use local_plumglot\local\splitter;
use local_plumglot\local\subtitles;

/**
 * Tests for the text helpers.
 *
 * @package    local_plumglot
 * @category   test
 * @copyright  2026 Plum Slate Studio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_plumglot\local\splitter
 * @covers     \local_plumglot\local\subtitles
 * @covers     \local_plumglot\local\checker
 * @covers     \local_plumglot\local\backup_walker
 */
final class text_helpers_test extends \advanced_testcase {
    public function test_split_short_text_stays_whole(): void {
        $this->assertSame(['<p>Hello</p>'], splitter::split('<p>Hello</p>', 'html'));
    }

    public function test_split_long_html_between_top_level_elements(): void {
        $html = str_repeat("<p>The user checks the <b>link</b> before the click.</p>\n", 300);
        $parts = splitter::split($html, 'html');
        $this->assertGreaterThan(1, count($parts));
        $this->assertSame($html, implode('', $parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(splitter::LIMIT, strlen($part));
            $this->assertSame(substr_count($part, '<p>'), substr_count($part, '</p>'));
        }
    }

    public function test_split_does_not_cut_inside_an_element(): void {
        $html = '<div>' . str_repeat('<p>Text in one wrapper element.</p>', 400) . '</div>';
        $this->assertSame([$html], splitter::split($html, 'html'));
    }

    public function test_split_plain_text_at_blank_lines(): void {
        $text = str_repeat("A paragraph of plain text.\n\n", 400);
        $parts = splitter::split($text, 'text');
        $this->assertGreaterThan(1, count($parts));
        $this->assertSame($text, implode('', $parts));
    }

    public function test_subtitle_cues_and_rebuild(): void {
        $vtt = "WEBVTT\n\nNOTE written by hand\n\n1\n00:00:01.000 --> 00:00:03.000\nStrong words\nkeep secrets.\n\n" .
            "00:00:04.000 --> 00:00:06.000 align:start\nPractice helps.\n";
        $this->assertTrue(subtitles::is_subtitle('safety-en.vtt'));
        $this->assertTrue(subtitles::is_subtitle('safety.SRT'));
        $this->assertFalse(subtitles::is_subtitle('safety.mp4'));
        $cues = subtitles::cues($vtt);
        $this->assertSame(["Strong words\nkeep secrets.", 'Practice helps.'], array_values($cues));
        $texts = array_map(fn($t) => strtoupper($t), $cues);
        $out = subtitles::rebuild($vtt, $texts);
        $this->assertStringContainsString("00:00:01.000 --> 00:00:03.000\nSTRONG WORDS\nKEEP SECRETS.", $out);
        $this->assertStringContainsString("00:00:04.000 --> 00:00:06.000 align:start\nPRACTICE HELPS.", $out);
        $this->assertStringContainsString('NOTE written by hand', $out);
    }

    public function test_checker_accepts_good_translation(): void {
        $this->assertSame([], checker::check(
            '<p>Read <a href="@@PLUGINFILE@@/a.pdf">the guide</a>.</p>',
            '<p>Lee <a href="@@PLUGINFILE@@/a.pdf">la guía</a>.</p>'
        ));
    }

    public function test_checker_finds_lost_placeholder_and_tags(): void {
        $problems = checker::check('<p>Hello {$a}, you scored <b>%s</b>.</p>', '<p>Hola, has sacado %s.</p>');
        $this->assertNotEmpty($problems);
        $this->assertStringContainsString('{$a}', implode(' ', $problems));
    }

    /**
     * Problems with the formatting say what the reader sees, without tag names.
     */
    public function test_checker_describes_formatting(): void {
        $source = '<p>Change the <b>old</b> passwords every year, please.</p>';
        $this->assertSame(
            [get_string('problem_boldmore', 'local_plumglot')],
            checker::check($source, '<p>Cambia las <b>contraseñas <b>viejas cada año, por favor.</b></b></p>')
        );
        $this->assertSame(
            [get_string('problem_bold', 'local_plumglot')],
            checker::check($source, '<p>Cambia las contraseñas viejas cada año, por favor.</p>')
        );
        $target = '<p>Cambia las contraseñas <strong>viejas</strong> cada año, por favor.</p>';
        $this->assertSame([], checker::check($source, $target));
        $this->assertSame(
            [get_string('problem_toolong', 'local_plumglot', (object)['n' => 6, 'max' => 5])],
            checker::check('Water', 'Agua12', '', 5)
        );
    }

    public function test_questionnaire_choice_codes_stay(): void {
        $parts = fn($c) => array_map(
            fn($p) => ($p[1] ? 'T:' : 'K:') . $p[0],
            local\backup_walker::questionnaire_choice_parts($c)
        );
        $this->assertSame(['T:Email'], $parts('Email'));
        $this->assertSame(['K:!other=', 'T:Something else:'], $parts('!other=Something else:'));
        $this->assertSame(['K:!other'], $parts('!other'));
        $this->assertSame(['K:2=', 'T:Agree'], $parts('2=Agree'));
        $this->assertSame(['K:yes::', 'T:Yes, often'], $parts('yes::Yes, often'));
        $this->assertSame(['T:Too short', 'K:|', 'T:Too long'], $parts('Too short|Too long'));
    }

    public function test_unknown_fields_of_addon_activities_are_listed(): void {
        $this->resetAfterTest();
        $dir = make_request_directory();
        mkdir("$dir/activities/foo_5", 0777, true);
        file_put_contents("$dir/activities/foo_5/foo.xml", '<?xml version="1.0" encoding="UTF-8"?>
<activity id="1" moduleid="5" modulename="foo" contextid="50"><foo id="1"><name>Quiz game</name>
<intro>Play the quiz game.</intro><welcomemessage>Welcome to the quiz game, have fun</welcomemessage>
<layout>grid</layout><colour>#ff0000</colour><config>{"a": "some words here"}</config></foo></activity>');
        $walker = new local\backup_walker($dir);
        $seen = [];
        $walker->walk(function ($key, $text) use (&$seen) {
            $seen[] = $text;
            return null;
        });
        $this->assertContains('Play the quiz game.', $seen);
        $fields = array_values(array_filter($walker->inventory(), fn($i) => $i['kind'] === 'unknownfields'));
        $this->assertCount(1, $fields);
        $this->assertSame('welcomemessage', $fields[0]['name']);
    }

    /**
     * Pictures marked as decorative in H5P are told apart.
     *
     * @covers \local_plumglot\local\backup_walker::h5p_places
     */
    public function test_h5p_decorative_pictures(): void {
        $content = ['content' => [
            ['content' => ['params' => ['alt' => 'Cow', 'file' => ['path' => 'images/cow.png']]]],
            ['content' => ['params' => ['alt' => '', 'decorative' => true, 'file' => ['path' => 'images/line.png']]]],
        ]];
        $places = \local_plumglot\local\backup_walker::h5p_places($content);
        $this->assertFalse($places['images/cow.png']['decorative']);
        $this->assertTrue($places['images/line.png']['decorative']);
    }

    /**
     * Texts of H5P content have names that people understand, and texts of buttons are told apart.
     *
     * @covers \local_plumglot\local\h5p_labels
     * @dataProvider h5p_fields
     * @param string $field
     * @param string $name
     * @param bool $isui
     */
    public function test_h5p_labels(string $field, string $name, bool $isui): void {
        $this->assertSame([$name, $isui], \local_plumglot\local\h5p_labels::get($field));
    }

    /**
     * Places of texts in H5P content.
     *
     * @return array
     */
    public static function h5p_fields(): array {
        return [
            'title' => ['H5P › title', 'Title', false],
            'question' => ['H5P › MultiChoice › question', 'Question', false],
            'answer' => ['H5P › MultiChoice › answers 2 › text', 'Answer 2', false],
            'button' => ['H5P › MultiChoice › UI › checkAnswerButton', 'Check answer button label', true],
            'message' => ['H5P › Blanks › confirmCheck › header', 'Header text', true],
            'on a slide' => [
                'H5P › CoursePresentation › presentation › slides 2 › elements 1 › action › MultiChoice › answers 3 › text',
                'Slide 2 › Answer 3',
                false,
            ],
            'unknown type' => ['H5P › NewThing › niceField (guessed)', 'Nice field', false],
        ];
    }

    /**
     * Unknown language codes are refused, so that the language menu cannot end up empty.
     *
     * @covers \local_plumglot\admin_setting_languages
     */
    public function test_allowed_languages(): void {
        $setting = new \local_plumglot\admin_setting_languages('local_plumglot/allowedlangs', '', '', '', PARAM_RAW_TRIMMED);
        $this->assertTrue($setting->validate(''));
        $this->assertTrue($setting->validate('de, FR;es en'));
        $this->assertSame('Unknown language codes: german, francais.', $setting->validate('german, fr, francais'));
        $this->assertSame(['de', 'fr'], \local_plumglot\admin_setting_languages::codes(' DE,  fr; de '));
    }

    /**
     * The site glossary applies per language, and a translation's own glossary wins.
     *
     * @covers \local_plumglot\local\job::glossary_terms
     */
    public function test_site_glossary_merges(): void {
        $this->resetAfterTest();
        $glossary = "Green Valley\n[de]\nlearning path = Lernpfad\nquiz = Test\n[fr]\nlearning path = parcours";
        set_config('siteglossary', $glossary, 'local_plumglot');
        $terms = \local_plumglot\local\job::glossary_terms((object)['targetlang' => 'de', 'glossary' => "Quiz = Quiz"]);
        $this->assertEquals([['Green Valley', ''], ['learning path', 'Lernpfad'], ['Quiz', 'Quiz']], $terms);
        $terms = \local_plumglot\local\job::glossary_terms((object)['targetlang' => 'fr', 'glossary' => '']);
        $this->assertEquals([['Green Valley', ''], ['learning path', 'parcours']], $terms);
    }
}
