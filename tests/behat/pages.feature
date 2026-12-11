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
    And I should see "tell you which backend to select"
    And following "Download the Mini app skill" should download a file that:
      | Contains text | Building Moodle mini apps |
      | Contains text | Questionnaire             |
    And I set the following fields to these values:
      | Name                  | Fruit game                                                                                                                                                                                                     |
      | Student view (HTML)   | <p>Hello students</p><p id="out"></p><script>const quote = '&#39;'; fetch('@@PLUGINFILE@@/fruit.txt').then(r => r.text()).then(t => { document.getElementById('out').textContent = 'Loaded ' + t; });</script> |
      | Teacher view (HTML)   | <p>Hello teachers</p>                                                                                                                                                                                          |
      | Backend               | Questionnaire                                                                                                                                                                                                  |
      | Backend configuration | {"questions": []}                                                                                                                                                                                              |
      | Width                 | 800px                                                                                                                                                                                                          |
      | Height                | 400px                                                                                                                                                                                                          |
      | Student view button   | Try the game                                                                                                                                                                                                   |
      | grade[modgrade_type]  | Point                                                                                                                                                                                                          |
      | grade[modgrade_point] | 10                                                                                                                                                                                                             |
      | Grade to pass         | 5                                                                                                                                                                                                              |
      | Group mode            | Separate groups                                                                                                                                                                                                |
      | Add requirements      | 1                                                                                                                                                                                                              |
      | Make a submission     | 1                                                                                                                                                                                                              |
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
    And I click on "About this activity" "text"
    And the "Make a submission" completion condition of "Fruit game" is displayed as "todo"
    And I press the escape key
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
      | activity | name      | course | section | content                                                                                                                                                                                                                                                                                                                                                                                                                            |
      | miniapp  | Call game | C1     | 1       | <p id="out">Waiting</p><script>miniapp.ready().then((data) => Promise.allSettled([1, 2, 3].map((i) => miniapp.call('ping', {i}))).then((r) => { document.getElementById('out').textContent = 'Ready with ' + JSON.stringify(data) + ', ' + r.filter((x) => x.status === 'rejected').length + ' calls failed: ' + r[0].reason.message + ', nonce ' + (document.querySelector('[data-nonce]') ? 'visible' : 'hidden'); }));</script> |
    When I am on the "Call game" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Ready with null, 3 calls failed: This mini app has no backend to receive the data., nonce hidden"

  @javascript
  Scenario: A frame with the height auto is as high as the document of the app
    Given the following "activities" exist:
      | activity | name       | course | section | height | content                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
      | miniapp  | Tall app   | C1     | 1       | auto   | <div id="box" style="height: 900px"><button id="shrink">Shrink</button><button id="grow">Grow</button><p id="out">Waiting</p></div><script>const out = document.getElementById('out'); const show = () => { out.textContent = 'Frame ' + window.innerHeight; }; window.addEventListener('resize', show); document.getElementById('shrink').addEventListener('click', () => { document.getElementById('box').style.height = '200px'; }); document.getElementById('grow').addEventListener('click', () => { document.getElementById('box').style.height = '900px'; }); show();</script> |
      | miniapp  | Fixed app  | C1     | 1       | 300px  | <div id="box" style="height: 900px"><button id="shrink">Shrink</button><p id="out">Waiting</p></div><script>const out = document.getElementById('out'); const show = () => { out.textContent = 'Frame ' + window.innerHeight; }; window.addEventListener('resize', show); document.getElementById('shrink').addEventListener('click', () => { document.getElementById('box').style.height = '200px'; }); show();</script>                                                                                                                                                             |
      | miniapp  | Screen app | C1     | 1       | auto   | <style>body { min-height: 100vh; margin: 0; padding: 10px; }</style><p id="out">Waiting</p><script>const out = document.getElementById('out'); const show = () => { out.textContent = 'Frame ' + window.innerHeight; }; window.addEventListener('resize', show); show();</script>                                                                                                                                                                                                                                                                                                     |
    When I am on the "Tall app" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Frame 916"
    And I press "Shrink"
    And I should see "Frame 216"
    # The frame follows the document also when it grows right after the frame was resized.
    And I press "Grow"
    And I should see "Frame 916"
    And I switch to the main frame
    # A fixed height does not follow the document.
    And I am on the "Fixed app" "miniapp activity" page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Frame 300"
    And I switch to the main frame
    # A document as high as the frame grows with it, so the frame follows it only once.
    And I am on the "Screen app" "miniapp activity" page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Frame 620"
    And I wait "1" seconds
    And I should see "Frame 620"

  @javascript
  Scenario: The description and the completion are on one line above the app
    Given the following config values are set as admin:
      | config          | value | plugin        |
      | enablelinearnav | 0     | format_topics |
    And the following "activities" exist:
      | activity | name        | course | section | intro           | content     | completion |
      | miniapp  | Manual game | C1     | 1       | Read this first | <p>Game</p> | 1          |
    When I am on the "Manual game" "miniapp activity" page logged in as "student1"
    Then I should not see "Read this first"
    And the manual completion button of "Manual game" is displayed as "Mark as done"
    And I click on "About this activity" "text"
    And I should see "Read this first"
    And I press the escape key
    And I should not see "Read this first"
    And I click on "About this activity" "text"
    And I click on "#page-header" "css_element"
    And I should not see "Read this first"
    And I toggle the manual completion state of "Manual game"
    And the manual completion button of "Manual game" is displayed as "Done"

  @javascript
  Scenario: With the linear navigation footer, the line above the app shows the completion that the footer changes
    Given the site is running Moodle version 5.3 or higher
    And the following "activities" exist:
      | activity | name        | course | section | content     | completion |
      | miniapp  | Manual game | C1     | 1       | <p>Game</p> | 1          |
    When I am on the "Manual game" "miniapp activity" page logged in as "student1"
    Then I should not see "Done" in the ".mod_miniapp-completion" "css_element"
    And I toggle the manual completion state of "Manual game"
    And I should see "Done" in the ".mod_miniapp-completion" "css_element"

  @javascript
  Scenario: The app gets the colour mode of the page and follows its changes
    Given the site is running Moodle version 5.3 or higher
    And the following config values are set as admin:
      | enablecolourmodes | 1 | theme_boost |
    # Pinned with a preference, so that the scenario starts from light in a run with a colour mode too.
    And the following "user preferences" exist:
      | user     | preference             | value |
      | student1 | theme_boost_colourmode | light |
    And the following "activities" exist:
      | activity | name      | course | section | content                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
      | miniapp  | Mode game | C1     | 1       | <p id="out">Waiting</p><script>const root = document.documentElement; const first = root.getAttribute('data-colourmode'); const query = matchMedia('(prefers-color-scheme: dark)'); const show = () => { document.getElementById('out').textContent = 'First ' + first + ', now ' + root.getAttribute('data-colourmode') + ', scheme ' + (query.matches ? 'dark' : 'light'); }; new MutationObserver(show).observe(root, {attributes: true}); query.addEventListener('change', show); show();</script> |
    When I am on the "Mode game" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "First light, now light, scheme light"
    And I switch to the main frame
    And I click on "Colour mode: Light" "button"
    And I click on "Dark" "button" in the "#colourmode-action-menu" "css_element"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "First light, now dark, scheme dark"
    And I switch to the main frame
    And I reload the page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "First dark, now dark, scheme dark"

  @javascript
  Scenario: The recording and photo dialogs show the text of the app as plain text
    Given the following "activities" exist:
      | activity | name  | course | section | backend       | backendconfig                                                                                                         | content                                                                                                                                                                                                                                                                                                                                                                                  |
      | miniapp  | Clips | C1     | 1       | collaboration | {"collections": [{"id": "clips", "fields": {"clip": {"type": "file", "accept": ["web_audio"]}}, "visible": ["clip"]}]} | <button id="rec">Record</button><button id="photo">Photo</button><script>document.getElementById('rec').addEventListener('click', () => miniapp.record({prompt: '<b>Say</b> hello to the class', maxseconds: 30}).catch(() => null)); document.getElementById('photo').addEventListener('click', () => miniapp.photo({prompt: 'Show us your <u>model</u>'}).catch(() => null));</script> |
    When I am on the "Clips" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I press "Record"
    And I switch to the main frame
    Then I should see "<b>Say</b> hello to the class" in the "Record audio" "dialogue"
    And "b" "css_element" should not exist in the "Record audio" "dialogue"
    And I click on "Close" "button" in the "Record audio" "dialogue"
    And I switch to "mod_miniapp-frame" class iframe
    And I press "Photo"
    And I switch to the main frame
    And I should see "Show us your <u>model</u>" in the "Take a photo" "dialogue"
    And "u" "css_element" should not exist in the "Take a photo" "dialogue"
