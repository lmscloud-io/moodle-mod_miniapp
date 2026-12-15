@mod @mod_miniapp @javascript
Feature: Load the HTML and the configuration of a mini app from files, and copy them
  In order to use what an AI assistant made, and give it back
  As a teacher
  I need to drop a file on a field of the form, and copy or download a field

  Background:
    Given the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Terry     | Teacher  |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |

  Scenario: A teacher drops files on the fields, confirms before a file replaces what a field has, and copies a field
    Given I log in as "teacher1"
    And I am on "Course 1" course homepage with editing mode on
    And I add a "Mini app" to section 1 using the activity chooser
    And I expand all fieldsets
    And I should see "Paste the HTML, drag an HTML file here, or choose a file."
    And I should see "Paste the JSON, drag a JSON file here, or choose a file."
    And "Copy to clipboard" "button" in the "Student view (HTML)" "form_row" should not be visible
    And "Download" "button" in the "Student view (HTML)" "form_row" should not be visible
    When I drop the file "app.html" with the content "<p>Hello</p>" on the "Student view (HTML)" field
    Then the field "Student view (HTML)" matches value "<p>Hello</p>"
    And "Download" "button" in the "Student view (HTML)" "form_row" should be visible
    And "Download" "button" in the "Teacher view (HTML)" "form_row" should not be visible
    And I click on "Copy to clipboard" "button" in the "Student view (HTML)" "form_row"
    And I should see "Text copied to clipboard"
    And I drop the file "Other.HTM" with the content "<p>Bye</p>" on the "Student view (HTML)" field
    And I should see "Replace the content of this field with the file Other.HTM?"
    And I click on "Cancel" "button" in the "Confirm" "dialogue"
    And the field "Student view (HTML)" matches value "<p>Hello</p>"
    And I drop the file "Other.HTM" with the content "<p>Bye</p>" on the "Student view (HTML)" field
    And I click on "Replace" "button" in the "Confirm" "dialogue"
    And the field "Student view (HTML)" matches value "<p>Bye</p>"
    And I drop the file "config.html" with the content "{}" on the "Backend configuration" field
    And I should see "Drop or choose one file of these types: .json, .txt."
    And I click on "OK" "button" in the "Error" "dialogue"
    And the field "Backend configuration" matches value ""
    And I drop the file "config.json" with the content "{}" on the "Backend configuration" field
    And the field "Backend configuration" matches value "{}"
