@mod @mod_miniapp @miniappbackend_questionnaire
Feature: Students answer a questionnaire and teachers see the attempts
  In order to use mini apps for quizzes
  As a student and a teacher
  I need the attempts to be stored, graded and shown to the teacher

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category | enablecompletion |
      | Course 1 | C1        | 0        | 1                |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | student1 | C1     | student        |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity | name      | course | section | backend       | grade | completion | completionsubmit | backendconfig                                                                                                                         | content                                                                                                                                                                                                                                                                                                                                                                                            | teachercontent                                                                                                                                                                                                                                                       |
      | miniapp  | Fruit quiz | C1     | 1       | questionnaire | 10    | 2          | 1                | {"questions": [{"id": "fruit", "type": "choice", "options": [{"id": "a"}, {"id": "c"}], "grading": {"maxgrade": 2, "correct": ["a"]}}]} | <p id="out">Waiting</p><script>const show = (a) => { document.getElementById('out').textContent = 'Score ' + a.score + ' of ' + a.maxscore; }; miniapp.ready().then((d) => d.attempt && d.attempt.status === 'finished' ? show(d.attempt) : miniapp.call('start').then(() => miniapp.call('save', {answers: {fruit: 'a'}, finish: true})).then((s) => show(s.attempt)));</script> | <p id="out">Waiting</p><script>miniapp.ready().then((d) => { document.getElementById('out').textContent = d.attempts.length + ' attempt by ' + d.attempts.map((a) => a.fullname).join(', ') + ' of ' + d.participants; });</script> |

  @javascript
  Scenario: A student finishes an attempt, gets the grade and the completion, and the teacher sees the attempt
    When I am on the "Fruit quiz" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Score 2 of 2"
    And I switch to the main frame
    And I reload the page
    And the "Make a submission" completion condition of "Fruit quiz" is displayed as "done"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Score 2 of 2"
    And I switch to the main frame
    And I am on the "Course 1" "grades > User report > View" page
    And the following should exist in the "user-grade" table:
      | Grade item | Grade |
      | Fruit quiz | 10.00 |
    And I am on the "Fruit quiz" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "1 attempt by Sam Student of 1"
