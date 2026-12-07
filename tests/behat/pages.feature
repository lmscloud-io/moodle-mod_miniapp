@mod @mod_miniapp
Feature: Teachers and students open the Mini app pages without errors
  In order to catch errors and debugging messages on every supported Moodle version
  As a teacher and a student
  I need to open every page of Mini app and use its settings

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
    And the following "groups" exist:
      | name    | course | idnumber |
      | Group 1 | C1     | G1       |

  @javascript @_file_upload
  Scenario: Teacher creates a mini app with every setting, and the teacher and the student view it
    Given I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    When I add a "Mini app" to section 1 using the activity chooser
    Then I should see "meant to be filled in by AI"
    And following "Download the Mini app skill" should download a file that:
      | Contains text | Building Moodle mini apps |
      | Contains text | Questionnaire             |
    And I set the following fields to these values:
      | Name                  | Fruit game                                                                                                                                                                  |
      | Student view (HTML)   | <p>Hello students</p><p id="out"></p><script>fetch('@@PLUGINFILE@@/fruit.txt').then(r => r.text()).then(t => { document.getElementById('out').textContent = 'Loaded ' + t; });</script> |
      | Teacher view (HTML)   | <p>Hello teachers</p>                                                                                                                                                       |
      | Backend               | Questionnaire                                                                                                                                                               |
      | Backend configuration | {"questions": []}                                                                                                                                                           |
      | Width                 | 800px                                                                                                                                                                       |
      | Height                | 400px                                                                                                                                                                       |
      | Student view button   | Try the game                                                                                                                                                                |
      | grade[modgrade_type]  | Point                                                                                                                                                                       |
      | grade[modgrade_point] | 10                                                                                                                                                                          |
      | Grade to pass         | 5                                                                                                                                                                           |
      | Group mode            | Separate groups                                                                                                                                                             |
      | Add requirements      | 1                                                                                                                                                                           |
      | Make a submission     | 1                                                                                                                                                                           |
    And I upload "mod/miniapp/tests/fixtures/fruit.txt" file to "Files" filemanager
    And I upload "mod/miniapp/tests/fixtures/icon.svg" file to "Icon" filemanager
    And I press "Save and display"
    # Teachers see the teacher view first, with the group selector, and the student view loads a file of the activity.
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Hello teachers"
    And I switch to the main frame
    And the "Separate groups" select box should contain "Group 1"
    And I set the field "Separate groups" to "Group 1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Hello teachers"
    And I switch to the main frame
    And I should see "Teacher view"
    And I click on "Try the game" "link"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Loaded Apples and pears"
    And I switch to the main frame
    # The settings form shows the saved values and saves them again.
    And I am on the "Fruit game" "miniapp activity editing" page
    And the following fields match these values:
      | Teacher view (HTML)   | <p>Hello teachers</p> |
      | Backend               | Questionnaire         |
      | Backend configuration | {"questions": []}     |
      | Width                 | 800px                 |
      | Height                | 400px                 |
      | Student view button   | Try the game          |
      | Grade to pass         | 5.00                  |
      | Group mode            | Separate groups       |
      | Make a submission     | 1                     |
    And I should see "fruit.txt" in the "Files" "form_row"
    And I should see "icon.svg" in the "Icon" "form_row"
    And I press "Save and display"
    And I am on the "Course 1" "grades > Grader report > View" page
    And I should see "Fruit game"
    # Students see the icon of the activity on the course page, and only the student view.
    And I am on the "Course 1" course page logged in as "student1"
    And "//li[contains(@class, 'modtype_miniapp')]//img[contains(@src, '/mod_miniapp/icon/')]" "xpath_element" should exist
    And I am on the "Fruit game" "miniapp activity" page
    And I should not see "Teacher view"
    And the "Make a submission" completion condition of "Fruit game" is displayed as "todo"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Loaded Apples and pears"

  @javascript
  Scenario: Teacher views, duplicates and deletes mini apps
    Given the following "activities" exist:
      | activity | name       | course | section | content         |
      | miniapp  | Quiz game  | C1     | 1       | <p>Play now</p> |
      | miniapp  | Empty game | C1     | 1       |                 |
    And I log in as "teacher1"
    # Without a teacher view there is no switch, and an empty app shows a message.
    When I am on the "Quiz game" "miniapp activity" page
    Then I should not see "Teacher view"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Play now"
    And I switch to the main frame
    And I am on the "Empty game" "miniapp activity" page
    And I should see "This mini app has no content yet."
    # Duplicating backs up and restores the activity.
    And I am on "Course 1" course homepage with editing mode on
    And I duplicate "Quiz game" activity
    And I am on the "Quiz game (copy)" "miniapp activity" page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Play now"
    And I switch to the main frame
    And I am on "Course 1" course homepage with editing mode on
    And I delete "Quiz game (copy)" activity
    And I should not see "Quiz game (copy)"

  @javascript
  Scenario: The app connects to the page and calls its backend
    Given the following "activities" exist:
      | activity | name      | course | section | content                                                                                                                                                                                                                                                                                                             |
      | miniapp  | Call game | C1     | 1       | <p id="out">Waiting</p><script>miniapp.ready().then((data) => Promise.allSettled([1, 2, 3].map((i) => miniapp.call('ping', {i}))).then((r) => { document.getElementById('out').textContent = 'Ready with ' + JSON.stringify(data) + ', ' + r.filter((x) => x.status === 'rejected').length + ' calls failed: ' + r[0].reason.message; }));</script> |
    When I am on the "Call game" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Ready with null, 3 calls failed: This mini app has no backend to receive the data."
