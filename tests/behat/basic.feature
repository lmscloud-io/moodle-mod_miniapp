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
  Scenario: Viewing Mini app module in the Activities tab in the course
    And the following "activities" exist:
      | activity | name             | course | intro                   | section |
      | miniapp   | Test module name | C1     | Test module description | 1       |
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
