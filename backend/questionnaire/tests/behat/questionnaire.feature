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
    And I should see "Done" in the ".mod_miniapp-completion" "css_element"
    And I click on "About this activity" "text"
    And the "Make a submission" completion condition of "Fruit quiz" is displayed as "done"
    And I press the escape key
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
    And I switch to the main frame
    And I click on "Student view" "link"
    And I should see "Preview only: you do not have the capability" in the ".mod_miniapp-note" "css_element"

  @javascript
  Scenario: Students see the votes of the selected group after they vote
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student2 | Sue       | Second   | student2@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student2 | C1     | student |
    And the following "groups" exist:
      | name    | course | idnumber |
      | Group 1 | C1     | G1       |
      | Group 2 | C1     | G2       |
    And the following "group members" exist:
      | user     | group |
      | student1 | G1    |
      | student2 | G2    |
    And the following "activities" exist:
      | activity | name       | course | section | backend       | groupmode | backendconfig                                                                                                         | content                                                                                                                                                                                                                                                                                                                                                                              |
      | miniapp  | Fruit vote | C1     | 1       | questionnaire | 2         | {"questions": [{"id": "fruit", "type": "choice", "options": [{"id": "a"}, {"id": "c"}]}], "stats": "aftersubmission"} | <p id="out">Waiting</p><script>const show = (s) => { document.getElementById('out').textContent = 'Votes ' + s.questions.fruit.answers.map((x) => x.value + '=' + x.count).join(' '); }; miniapp.ready().then((d) => d.attempt ? show(d.stats) : miniapp.call('start').then(() => miniapp.call('save', {answers: {fruit: 'a'}, finish: true})).then((s) => show(s.stats)));</script> |
    When I am on the "Fruit vote" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Votes a=1 c=0"
    And I switch to the main frame
    # The second student votes and sees only their own group, then all participants.
    And I am on the "Fruit vote" "miniapp activity" page logged in as "student2"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Votes a=1 c=0"
    And I switch to the main frame
    And I set the field "Visible groups" to "All participants"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Votes a=2 c=0"

  @javascript
  Scenario: A teacher grades a manual question and the student sees the mark and the comments
    Given the following "activities" exist:
      | activity | name  | course | section | backend       | grade | backendconfig | content | teachercontent |
      | miniapp  | Essay | C1     | 1       | questionnaire | 10    | {"questions": [{"id": "why", "type": "text", "grading": {"manual": true, "maxgrade": 2}}]} | <p id="out">Loading</p><script>const out = document.getElementById('out'); const show = (a) => { out.textContent = a.needsgrading ? 'Waiting for grading' : 'Mark ' + a.marks.why.mark + ' of ' + a.marks.why.maxmark + ': ' + a.marks.why.comment + '. Comment: ' + a.comment; }; miniapp.ready().then((d) => d.attempt && d.attempt.status === 'finished' ? show(d.attempt) : miniapp.call('save', {answers: {why: 'Because'}, finish: true}).then((s) => show(s.attempt)));</script> | <p id="out">Loading</p><button id="grade">Grade</button><script>const out = document.getElementById('out'); let waiting = []; miniapp.ready().then((d) => { waiting = d.attempts.filter((a) => a.needsgrading); out.textContent = waiting.length + ' waiting'; }); document.getElementById('grade').addEventListener('click', () => miniapp.call('grade', {userid: waiting[0].userid, attempt: waiting[0].attempt, timemodified: waiting[0].timemodified, marks: {why: {mark: 2, comment: 'Clear'}}, comment: 'Well done'}).then((r) => { out.textContent = r.needsgrading ? 'Still waiting' : 'Graded'; }));</script> |
    When I am on the "Essay" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Waiting for grading"
    And I switch to the main frame
    And I am on the "Essay" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "1 waiting"
    And I press "Grade"
    And I should see "Graded"
    And I switch to the main frame
    And I am on the "Essay" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Mark 2 of 2: Clear. Comment: Well done"
    And I switch to the main frame
    And I am on the "Course 1" "grades > User report > View" page
    And the following should exist in the "user-grade" table:
      | Grade item | Grade |
      | Essay      | 10.00 |
