<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace miniappbackend_questionnaire;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/questionnaire/db/upgradelib.php');

#[\PHPUnit\Framework\Attributes\CoversFunction('miniappbackend_questionnaire_strip_text_tags')]
/**
 * Tests for the upgrade steps of the questionnaire
 *
 * @covers     ::miniappbackend_questionnaire_strip_text_tags
 * @package    miniappbackend_questionnaire
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upgradelib_test extends \advanced_testcase {
    /**
     * Tags leave the correct answers and the stored answers of text questions, and the attempts are regraded
     */
    public function test_strip_text_tags(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $config = ['questions' => [
            ['id' => 'city', 'type' => 'text', 'grading' => ['correct' => ['Paris']]],
            ['id' => 'rich', 'type' => 'html', 'optional' => true],
        ]];
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'questionnaire',
            'backendconfig' => json_encode($config), 'grade' => 10]);
        $other = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);

        // Data stored before text questions rejected tags.
        $config['questions'][0]['grading']['correct'] = ['<i>Paris</i>', 'x < 5'];
        $DB->set_field('miniapp', 'backendconfig', json_encode($config), ['id' => $miniapp->id]);
        $answers = ['city' => '<b>Paris</b>', 'rich' => '<b>bold</b>'];
        $attemptid = $DB->insert_record('miniapp_submission', ['miniappid' => $miniapp->id, 'userid' => $student->id,
            'status' => 'finished', 'data' => json_encode(['answers' => $answers]), 'rawgrade' => 0]);
        $otherid = $DB->insert_record('miniapp_submission', ['miniappid' => $other->id, 'userid' => $student->id,
            'status' => 'finished', 'data' => json_encode(['answers' => ['city' => '<b>Paris</b>']])]);

        miniappbackend_questionnaire_strip_text_tags();

        $config = json_decode($DB->get_field('miniapp', 'backendconfig', ['id' => $miniapp->id]), true);
        $this->assertSame(['Paris', 'x < 5'], $config['questions'][0]['grading']['correct']);
        $attempt = $DB->get_record('miniapp_submission', ['id' => $attemptid]);
        $this->assertSame(['city' => 'Paris', 'rich' => '<b>bold</b>'], json_decode($attempt->data, true)['answers']);
        $this->assertEquals(1, $attempt->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(10, $grades->items[0]->grades[$student->id]->grade);
        // Other backends keep their data.
        $data = json_decode($DB->get_field('miniapp_submission', 'data', ['id' => $otherid]), true);
        $this->assertSame('<b>Paris</b>', $data['answers']['city']);
    }
}
