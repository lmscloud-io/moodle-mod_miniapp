@mod @mod_miniapp
Feature: Basic operations with module Mini app
  In order to use Mini app in Moodle
  As a teacher and student
  I need to be able to modify and view Mini app

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | student1 | C1     | student        |
      | teacher1 | C1     | editingteacher |

  @javascript
  Scenario: Viewing Mini app module and activities index page
    Given the site is running Moodle version 5.0.99 or lower
    And the following "activities" exist:
      | activity | name             | course | intro                   | section |
      | miniapp  | Test module name | C1     | Test module description | 1       |
    When I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    And I add the "Activities" block
    And I log out
    And I log in as "student1"
    And I am on "Course 1" course homepage
    And I click on "Test module name" "link" in the "region-main" "region"
    And I click on "About this activity" "text"
    Then I should see "Test module description"
    And I am on "Course 1" course homepage
    And I click on "Mini apps" "link" in the "Activities" "block"
    And I should see "1" in the "Test module name" "table_row"

  @javascript
  Scenario: Viewing Mini app module in the Activities tab in the course
    Given the site is running Moodle version 5.1 or higher
    And the following "activities" exist:
      | activity | name             | course | intro                   | section |
      | miniapp  | Test module name | C1     | Test module description | 1       |
    When I log in as "teacher1"
    And I am on the "Course 1" "course > activities > miniapp" page
    Then the following should exist in the "Table listing all Mini app activities" table:
      | Name |
      | Test module name |

  @javascript
  Scenario: Creating and updating Mini app module
    When I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    And I add a "Mini app" to section 1 using the activity chooser
    And I set the following fields to these values:
      | Name                               | Test module name        |
      | Description                        | Test module description |
      | Display description on course page | 1                       |
    And I press "Save and return to course"
    And I open "Test module name" actions menu
    And I click on "Edit settings" "link" in the "Test module name" activity
    And I set the field "Name" to "Test module new name"
    And I press "Save and return to course"
    And I should see "Test module new name"
    And I should not see "Test module name"
    And I should see "Test module description"

  @javascript
  Scenario: An administrator disables a backend, and its activity shows an error in place of the app
    Given the following "activities" exist:
      | activity | name | course | section | backend       | backendconfig     | content     |
      | miniapp  | Quiz | C1     | 1       | questionnaire | {"questions": []} | <p>Quiz</p> |
    And I log in as "admin"
    And I navigate to "Plugins > Activity modules > Mini app > Manage mini app backend plugins" in site administration
    When I toggle the "Disable Questionnaire" admin switch "off"
    And I should see "Questionnaire disabled."
    And I log out
    And I am on the "Quiz" "miniapp activity" page logged in as "student1"
    Then I should see "is not available on this site"
    And ".mod_miniapp-frame" "css_element" should not exist

  @javascript
  Scenario: A mini app sends no requests to other servers unless the administrator allows external resources, and teachers see what was blocked
    Given the following "activities" exist:
      | activity | name  | course | section | content                                                                                                                                                                                                                                                                                                                                                                                                                         | activityfiles                          |
      | miniapp  | Fetch | C1     | 1       | <p id="out"></p><script>const out = document.getElementById('out'); document.addEventListener('securitypolicyviolation', (e) => { out.textContent = 'Blocked ' + e.effectiveDirective; }); fetch('https://example.com/', {mode: 'no-cors'}).catch(() => null); setTimeout(() => { if (!out.textContent) { out.textContent = 'Not blocked'; } }, 1000);</script><iframe name="framed" src="@@PLUGINFILE@@/framed.html"></iframe> | mod/miniapp/tests/fixtures/framed.html |
    When I am on the "Fetch" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Blocked connect-src"
    And I switch to "framed" iframe
    And I should see "Framed file blocked"
    And I should not see "Framed file not blocked"
    And I switch to the main frame
    And I should not see "This site does not allow mini apps to use other servers"
    And I log out
    And I am on the "Fetch" "miniapp activity" page logged in as "teacher1"
    And I should see "This site does not allow mini apps to use other servers, so parts of this app may not work. It tried to use: https://example.com."
    And the following config values are set as admin:
      | allowexternal | 1 | mod_miniapp |
    And I reload the page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Not blocked"
    And I should not see "Blocked"
    And I switch to the main frame
    And I should not see "This site does not allow mini apps to use other servers"
    # The browser keeps the framed file that the teacher loaded, with its policy, so a user who did not load it checks it.
    And I log out
    And I am on the "Fetch" "miniapp activity" page logged in as "admin"
    And I switch to "mod_miniapp-frame" class iframe
    And I switch to "framed" iframe
    And I should see "Framed file not blocked"
    And I should not see "Framed file blocked"
