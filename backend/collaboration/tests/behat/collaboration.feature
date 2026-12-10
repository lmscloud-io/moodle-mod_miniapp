@mod @mod_miniapp @miniappbackend_collaboration
Feature: Students work together on the board of a mini app, and teachers moderate and grade
  In order to use mini apps for chats, shared drawings and maps
  As a student and a teacher
  I need a shared board that updates by itself, with moderation and grades

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
      | student2 | Sue       | Second   | student2@example.com |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | teacher1 | C1     | editingteacher |
    And the following config values are set as admin:
      | enabled        | phppoll | tool_realtime          |
      | checkinterval  | 200     | realtimeplugin_phppoll |
      | requesttimeout | 1       | realtimeplugin_phppoll |
    And the following "activities" exist:
      | activity | name | course | section | backend       | grade | backendconfig                                                                                                                                                                         | contentfile                                                | teachercontentfile                                         |
      | miniapp  | Chat | C1     | 1       | collaboration | 10    | {"collections": [{"id": "messages", "fields": {"text": {"type": "text", "limit": 500}}, "write": ["participants", "contributors"], "ratelimit": {"count": 5, "seconds": 10}, "visible": ["text", "author"]}]} | mod/miniapp/backend/collaboration/tests/fixtures/chat.html | mod/miniapp/backend/collaboration/tests/fixtures/chat.html |

  @javascript
  Scenario: Two students chat, and a message reaches the open page of the other student
    When I am on the "Chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "No grade yet"
    And I click on "Message" "field"
    And I set the field "Message" to "Hello from Sam"
    And I press "Send"
    Then I should see "Sam Student: Hello from Sam"
    And "student2" writes in the collection "messages" of the mini app "Chat":
      | text | Hello from Sue |
    And I wait until "Sue Second: Hello from Sue" "text" exists
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "student2"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Sam Student: Hello from Sam"
    And I should see "Sue Second: Hello from Sue"
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: On a push board, the messages of the others reach the open page in the events, until a teacher locks it
    Given the following "activities" exist:
      | activity | name      | course | section | backend       | grade | backendconfig                                                                                                                                                                                         | contentfile                                                | teachercontentfile                                         |
      | miniapp  | Push chat | C1     | 1       | collaboration | 10    | {"live": "push", "collections": [{"id": "messages", "fields": {"text": {"type": "text", "limit": 500}}, "write": ["participants", "contributors"], "ratelimit": {"count": 5, "seconds": 10}, "visible": ["text", "author"]}]} | mod/miniapp/backend/collaboration/tests/fixtures/chat.html | mod/miniapp/backend/collaboration/tests/fixtures/chat.html |
    When I am on the "Push chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "No grade yet"
    And I click on "Message" "field"
    And I set the field "Message" to "Hello from Sam"
    And I press "Send"
    Then I should see "Sam Student: Hello from Sam"
    And "student2" writes in the collection "messages" of the mini app "Push chat":
      | text | Hello from Sue |
    And I wait until "Sue Second: Hello from Sue" "text" exists
    And "student2" writes in the collection "messages" of the mini app "Push chat":
      | text | Sue again |
    And I wait until "Sue Second: Sue again" "text" exists
    And "teacher1" locks the board of the mini app "Push chat"
    And I wait until "The chat is locked." "text" exists
    And I should see "Sam Student: Hello from Sam"
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: Without tool_realtime, a student refreshes the chat to read the new messages
    Given the following config values are set as admin:
      | enabled | | tool_realtime |
    When I am on the "Chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Chat (refresh for new messages)"
    And "student2" writes in the collection "messages" of the mini app "Chat":
      | text | Hello from Sue |
    And I press "Refresh"
    Then I should see "Sue Second: Hello from Sue"
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: A teacher locks the chat, and after the unlock the open page of a student updates again after a refresh
    When I am on the "Chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "No grade yet"
    And "teacher1" locks the board of the mini app "Chat"
    Then I wait until "The chat is locked." "text" exists
    # A page that loads while the board is locked does not sync by itself.
    And I switch to the main frame
    And I reload the page
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "The chat is locked."
    And "teacher1" unlocks the board of the mini app "Chat"
    And "student2" writes in the collection "messages" of the mini app "Chat":
      | text | After the unlock |
    And I should see "The chat is locked."
    And I should not see "After the unlock"
    And I press "Refresh"
    And I should see "Sue Second: After the unlock"
    And I should not see "The chat is locked."
    And "Refresh" "button" should not be visible
    And "student2" writes in the collection "messages" of the mini app "Chat":
      | text | Live again |
    And I wait until "Sue Second: Live again" "text" exists
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: A teacher hides a message and shows it again
    Given "student1" writes in the collection "messages" of the mini app "Chat":
      | text | Spam message |
    And "student2" writes in the collection "messages" of the mini app "Chat":
      | text | A good question |
    When I am on the "Chat" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I click on "Hide" "button" in the "Spam message" "list_item"
    Then I should see "Sam Student: Spam message (hidden)"
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "student2"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Sue Second: A good question"
    And I should not see "Spam message"
    And I switch to the main frame
    And I log out
    # The teacher reads the hidden message after a reload too.
    And I am on the "Chat" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Sam Student: Spam message (hidden)"
    And I click on "Show" "button" in the "Spam message" "list_item"
    And I should not see "(hidden)"
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "student2"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Sam Student: Spam message"
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: A teacher clears a pixel board after confirming in the dialog of the page
    Given the following "activities" exist:
      | activity | name   | course | section | backend       | backendconfig                                                                                                                                                                                                                                                                       | contentfile                                                  | teachercontentfile                                           |
      | miniapp  | Pixels | C1     | 1       | collaboration | {"collections": [{"id": "pixels", "key": ["x", "y"], "fields": {"x": {"type": "int", "min": 0, "max": 7}, "y": {"type": "int", "min": 0, "max": 7}, "colour": {"type": "choice", "options": ["red", "blue", "green"]}}, "edit": "any", "ratelimit": {"count": 10, "seconds": 10}, "maxitems": 64, "preload": 64, "visible": ["x", "y", "colour"]}]} | mod/miniapp/backend/collaboration/tests/fixtures/pixels.html | mod/miniapp/backend/collaboration/tests/fixtures/pixels.html |
    When I am on the "Pixels" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "0 pixels painted"
    And I click on "Pixel 2, 3" "button"
    And I should see "1 pixel painted"
    # Painting a pixel again replaces it.
    And I set the field "Colour" to "Blue"
    And I click on "Pixel 2, 3" "button"
    And I click on "Pixel 4, 4" "button"
    And I should see "2 pixels painted"
    And I switch to the main frame
    And I log out
    And I am on the "Pixels" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "2 pixels painted"
    And I press "Clear the board"
    And I switch to the main frame
    And I click on "Cancel" "button" in the "Clear the collection" "dialogue"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Cancelled by the user."
    And I should see "2 pixels painted"
    And I press "Clear the board"
    And I switch to the main frame
    And I should see "This cannot be undone." in the "Clear the collection" "dialogue"
    And I click on "Delete all" "button" in the "Clear the collection" "dialogue"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "0 pixels painted"
    And I switch to the main frame
    And I log out
    And I am on the "Pixels" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "0 pixels painted"
    And I switch to the main frame
    And I log out

  @javascript @_file_upload
  Scenario: A student pins a photo on the map, and another student sees it
    Given the following "activities" exist:
      | activity | name | course | section | backend       | backendconfig                                                                                                                                                                                                                                                                                                                  | contentfile                                                |
      | miniapp  | Map  | C1     | 1       | collaboration | {"collections": [{"id": "pins", "fields": {"x": {"type": "number", "min": 0, "max": 100}, "y": {"type": "number", "min": 0, "max": 100}, "label": {"type": "text", "limit": 100}, "photo": {"type": "file", "accept": ["web_image"]}}, "ratelimit": {"count": 10, "seconds": 60}, "maxitems": 200, "visible": ["x", "y", "label", "photo", "author", "mine"]}], "userquota": 10485760} | mod/miniapp/backend/collaboration/tests/fixtures/pins.html |
    When I am on the "Map" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "0 pins"
    And I click on "Label" "field"
    And I set the field "Label" to "Old oak"
    And I attach "mod/miniapp/backend/collaboration/tests/fixtures/oak.png" to the file input "Photo"
    And I press "Add pin"
    Then I should see "Old oak by Sam Student (photo shown)"
    And "Delete" "button" should exist
    And I switch to the main frame
    And I log out
    And I am on the "Map" "miniapp activity" page logged in as "student2"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Old oak by Sam Student (photo shown)"
    And "Delete" "button" should not exist
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: A teacher grades a student, and the student sees the grade and the comment once they are released
    Given "student1" writes in the collection "messages" of the mini app "Chat":
      | text | My contribution |
    When I am on the "Chat" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Not graded" in the "Sam Student" "table_row"
    And I click on "Grade for Sam Student" "field"
    And I set the field "Grade for Sam Student" to "8"
    And I click on "Comment for Sam Student" "field"
    And I set the field "Comment for Sam Student" to "Well done"
    And I click on "Save" "button" in the "Sam Student" "table_row"
    Then I should see "Draft" in the "Sam Student" "table_row"
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "No grade yet"
    And I should not see "Well done"
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I click on "Release" "button" in the "Sam Student" "table_row"
    And I should see "Released" in the "Sam Student" "table_row"
    And I switch to the main frame
    And I log out
    And I am on the "Chat" "miniapp activity" page logged in as "student1"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Your grade: 8 of 10. Well done"
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: The dialog of the page shows the collection that the app sends as text
    Given the following "activities" exist:
      | activity | name  | course | section | backend       | backendconfig                                                                                  | content       | teachercontent                                                                                                                                                                                                                                        |
      | miniapp  | Board | C1     | 1       | collaboration | {"collections": [{"id": "notes", "fields": {"text": {"type": "text"}}, "visible": ["text"]}]} | <p>Board</p> | <button id="go">Clear</button><p id="out"></p><script>document.getElementById('go').onclick = () => miniapp.call('clear', {collection: '<b id=injected>Injected</b>'}).catch((e) => { document.getElementById('out').textContent = e.message; });</script> |
    When I am on the "Board" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    And I press "Clear"
    And I switch to the main frame
    Then I should see "Clear the collection" in the ".modal-dialog" "css_element"
    And "#injected" "css_element" should not exist
    And I should see "<b id=injected>Injected</b>" in the "Clear the collection" "dialogue"
    And I click on "Cancel" "button" in the "Clear the collection" "dialogue"
    And I switch to "mod_miniapp-frame" class iframe
    And I should see "Cancelled by the user."
    And I switch to the main frame
    And I log out

  @javascript
  Scenario: The app shows the profile pictures of the authors, or the default picture
    Given the following "activities" exist:
      | activity | name     | course | section | backend       | backendconfig                                                                                           | content                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
      | miniapp  | Pictures | C1     | 1       | collaboration | {"collections": [{"id": "notes", "fields": {"text": {"type": "text"}}, "visible": ["text", "author"]}]} | <ul id="list"></ul><p id="compare"></p><script>miniapp.ready().then((data) => { const items = data.collections.notes.items; items.forEach((item) => { const li = document.createElement('li'); const img = new Image(); img.alt = item.author.name; img.onload = () => li.append('Picture of ' + item.author.name + ' shown'); img.src = miniapp.userpicture(item.author.id, 'f2'); li.append(img); document.getElementById('list').append(li); }); return Promise.all(items.map((item) => fetch(miniapp.userpicture(item.author.id, 'f2')).then((response) => response.arrayBuffer()))); }).then(([a, b]) => { document.getElementById('compare').textContent = new Uint8Array(a).join() === new Uint8Array(b).join() ? 'The pictures are the same' : 'The pictures differ'; });</script> |
    And the user "student1" has the profile picture "mod/miniapp/backend/collaboration/tests/fixtures/oak.png"
    And "student1" writes in the collection "notes" of the mini app "Pictures":
      | text | With a picture |
    And "student2" writes in the collection "notes" of the mini app "Pictures":
      | text | Without a picture |
    When I am on the "Pictures" "miniapp activity" page logged in as "teacher1"
    And I switch to "mod_miniapp-frame" class iframe
    Then I should see "Picture of Sam Student shown"
    And I should see "Picture of Sue Second shown"
    And I should see "The pictures differ"
    And I switch to the main frame
    And I log out
