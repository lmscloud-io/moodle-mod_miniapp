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
 * English language pack for Questionnaire backend
 *
 * @package    miniappbackend_questionnaire
 * @category   string
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['answerchoice'] = 'expected one of the ids of its options';
$string['answerfile'] = 'expected a list of files, each as miniapp.upload() or the attempt gave it, with its "filename"';
$string['answerfilenotfound'] = 'the file "{$a}" was not found: upload it again';
$string['answerfiletoolarge'] = 'the file "{$a->filename}" is too large: the limit is {$a->limit}';
$string['answerfiletoomany'] = 'expected at most {$a} files';
$string['answerfiletype'] = 'the type of the file "{$a}" is not accepted';
$string['answermultiple'] = 'expected a list of ids of its options';
$string['answernumber'] = 'expected a number';
$string['answernumbermax'] = 'expected a number not greater than {$a}';
$string['answernumbermin'] = 'expected a number not less than {$a}';
$string['answernumberstep'] = 'expected a number in steps of {$a}';
$string['answersmissing'] = 'Answer the required questions before finishing: {$a}.';
$string['answertext'] = 'expected a string';
$string['answertextlimit'] = 'expected a string of at most {$a} characters';
$string['answertextnotags'] = 'expected text without HTML tags: "<" cannot be followed by a letter, "/", "!" or "?"';
$string['confignotobject'] = 'The configuration must be a JSON object.';
$string['configquestion'] = 'Question {$a->question}: {$a->error}';
$string['configquestions'] = '"questions" must be a list of questions.';
$string['configsetting_buildonlast'] = '"buildonlast" must be true or false.';
$string['configsetting_grademethod'] = '"grademethod" must be "highest", "last", "first" or "average".';
$string['configsetting_maxattempts'] = '"maxattempts" must be a whole number, 0 for unlimited attempts.';
$string['configsetting_review'] = '"review" must be "none", "grade", "marks" or "answers".';
$string['configsetting_stats'] = '"stats" must be "never", "aftersubmission" or "always".';
$string['configsetting_teacherattempts'] = '"teacherattempts" must be "last", "best" or "all".';
$string['configunknownkey'] = 'Unknown key "{$a->key}" in the configuration. The allowed keys are: {$a->allowed}.';
$string['gradecomment'] = 'A comment must be text of at most {$a} characters, or null.';
$string['grademark'] = 'The mark of question "{$a->id}" must be a number from 0 to {$a->max}, or null.';
$string['gradeunknownattempt'] = 'This attempt does not exist, or you cannot grade it.';
$string['gradeunknownquestion'] = 'Question "{$a}" does not exist or is not graded.';
$string['gradingcasesensitive'] = '"grading.casesensitive" must be true or false, and only text and html questions have it.';
$string['gradingcorrectchoice'] = '"grading.correct" must be a list of ids of the options of this question, each once.';
$string['gradingcorrectnumber'] = '"grading.correct" must be a list of numbers, or of objects such as {"value": 3.14, "tolerance": 0.01}.';
$string['gradingcorrecttext'] = '"grading.correct" must be a list of accepted answers, each a non-empty string without HTML tags.';
$string['gradingmanual'] = 'A question with "grading.manual" cannot have "correct" or "casesensitive".';
$string['gradingmanualmaxgrade'] = '"grading.maxgrade" of a manual question must be greater than 0.';
$string['gradingmanualonly'] = 'A {$a} question is not graded automatically: it cannot have "correct" or "casesensitive". Grade it by hand with "manual": true.';
$string['gradingmaxgrade'] = '"grading.maxgrade" must be a number that is not negative.';
$string['gradingnocorrect'] = '"grading.maxgrade" is above 0, but "grading.correct" is missing.';
$string['gradingunknownkey'] = 'unknown key "{$a->key}" in "grading". The allowed keys are: {$a->allowed}.';
$string['invalidanswer'] = 'The answer to the question "{$a->id}" is not valid: {$a->expected}.';
$string['invaliddata'] = 'The data must be an object such as {"answers": {"q1": "a"}, "finish": false}.';
$string['invalidgradedata'] = 'The data must be an object such as {"userid": 7, "attempt": 2, "timemodified": 1765432100, "marks": {"q1": {"mark": 1, "comment": "..."}}, "comment": "..."}.';
$string['invalidgradesdata'] = 'The data must be an object such as {"grades": [{"userid": 7, "grade": 8.5, "comment": "..."}]}, with each user once.';
$string['mustbeboolean'] = '"{$a}" must be true or false.';
$string['mustbenumber'] = '"{$a}" must be a number.';
$string['mustbeobject'] = '"{$a}" must be a JSON object.';
$string['noattemptsleft'] = 'No attempts are left.';
$string['optionunknownkey'] = 'unknown key "{$a->key}" in an option. The allowed keys are: {$a->allowed}. Put what the app shows in "display".';
$string['pluginname'] = 'Questionnaire';
$string['privacy:metadata'] = 'The Questionnaire backend doesn\'t store any personal data.';
$string['questionduplicateid'] = 'another question has the same id.';
$string['questionfileaccept'] = '"accept" must be a list of file types, such as ["web_image"], ["web_audio"], ["web_video"], ["document"] or ["*"] for any file.';
$string['questionfilemaxbytes'] = '"maxbytes" must be a whole number of bytes, greater than 0.';
$string['questionfilemaxfiles'] = '"maxfiles" must be a whole number from 1 to {$a}.';
$string['questionfileunknowntypes'] = 'unknown file types in "accept": {$a}.';
$string['questionid'] = 'every question needs an "id" that is a non-empty string.';
$string['questionlimit'] = '"limit" must be a whole number from 1 to {$a}.';
$string['questionminmax'] = '"min" must not be greater than "max".';
$string['questionnostats'] = 'a {$a} question is never in the answer statistics: remove "stats".';
$string['questionnotobject'] = 'a question must be a JSON object.';
$string['questionoptions'] = 'a choice question needs "options", a list of objects, each with an "id" that is a non-empty string and unique in the question.';
$string['questionstep'] = '"step" must be greater than 0.';
$string['questiontype'] = '"type" must be "choice", "text", "html", "rawtext", "number" or "file".';
$string['questionunknownkey'] = 'unknown key "{$a->key}". The allowed keys for this type are: {$a->allowed}. Put what the app shows in "display".';
$string['unknownquestion'] = 'There is no question with the id "{$a}".';
