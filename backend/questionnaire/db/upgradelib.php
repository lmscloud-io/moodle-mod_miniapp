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

/**
 * Helper functions for the upgrade steps of the Questionnaire backend
 *
 * @package    miniappbackend_questionnaire
 * @category   upgrade
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Removes the HTML tags from the correct answers and the stored answers of text questions, then regrades
 *
 * Text questions reject answers with tags since they became plain text, next to the html and rawtext types.
 * Activities whose answers changed are regraded, and their grades go to the gradebook.
 */
function miniappbackend_questionnaire_strip_text_tags(): void {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/mod/miniapp/lib.php');

    // The same rule as field_types::has_tag(), kept here so that the step does not change with the class.
    $strip = function (mixed $text, bool &$changed): mixed {
        if (!is_string($text) || !preg_match('~<[a-z/!?]~i', $text)) {
            return $text;
        }
        $changed = true;
        return strip_tags($text);
    };

    $miniapps = $DB->get_records('miniapp', ['backend' => 'questionnaire'], 'id', 'id, backendconfig');
    foreach ($miniapps as $miniapp) {
        $config = json_decode((string)$miniapp->backendconfig);
        if (!$config instanceof \stdClass || !is_array($config->questions ?? null)) {
            continue;
        }
        $ids = [];
        $changed = false;
        foreach ($config->questions as $question) {
            if (!$question instanceof \stdClass || ($question->type ?? null) !== 'text' || !is_string($question->id ?? null)) {
                continue;
            }
            $ids[] = $question->id;
            if (is_array($question->grading->correct ?? null)) {
                foreach ($question->grading->correct as $i => $answer) {
                    $question->grading->correct[$i] = $strip($answer, $changed);
                }
            }
        }
        if (!$ids) {
            continue;
        }
        if ($changed) {
            $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $DB->set_field('miniapp', 'backendconfig', $json, ['id' => $miniapp->id]);
        }

        $attempts = $DB->get_recordset('miniapp_submission', ['miniappid' => $miniapp->id], 'id', 'id, data');
        foreach ($attempts as $attempt) {
            $data = json_decode((string)$attempt->data, true);
            if (!is_array($data['answers'] ?? null)) {
                continue;
            }
            $attemptchanged = false;
            foreach ($ids as $id) {
                if (array_key_exists($id, $data['answers'])) {
                    $data['answers'][$id] = $strip($data['answers'][$id], $attemptchanged);
                }
            }
            if ($attemptchanged) {
                $changed = true;
                $data['answers'] = (object)$data['answers'];
                if (isset($data['grading'])) {
                    $data['grading'] = (object)$data['grading'];
                }
                $DB->set_field('miniapp_submission', 'data', json_encode($data), ['id' => $attempt->id]);
            }
        }
        $attempts->close();

        if ($changed) {
            $record = $DB->get_record('miniapp', ['id' => $miniapp->id], '*', MUST_EXIST);
            \mod_miniapp\backend::create($record)->regrade();
            miniapp_update_grades($record);
        }
    }
}
