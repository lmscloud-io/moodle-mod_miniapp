# Mini app

✨ Vibe-code your own activity, exactly the way you like it!

Supports:

- ✅ completion on submission
- 🏆 automatic and manual grading
- 👥 group mode

🔒 Flexible and [safe](#-why-is-it-safe). The app runs in a sandboxed frame, so it cannot reach the Moodle page: no XSS
or HTML injection on the site, and it works even with "Content cleaning everywhere" (`$CFG->forceclean`). The answers
of other users reach the app as data, and the app must show them as text.

## 🎯 What can you do with it?

- quizzes
- games
- polls
- graphs and charts
- interactive content
- audio and video recordings, and photos from the camera
- and much more

## 🖼️ Examples

| Prompt | Result |
| --- | --- |
| 🚩 *Make a flag quiz with 10 countries. Draw the flags yourself, and give four options for each, with look-alike flags to make it tricky. Grade it and show the right answers at the end.* | ![Flag quiz](https://lmscloud.io/images/mod_miniapp/flags.png) |
| 🐾 *Make a drag-and-drop game for young learners: sort 12 animals into mammals, birds, reptiles and fish. Include a few tricky ones like the dolphin and the bat. Grade it and show which ones were right.* | ![Sort the animals](https://lmscloud.io/images/mod_miniapp/animals-result.png) |
| 🌈 *Ask students to describe today's lesson in one word. After they answer, show everyone's words as a colourful word cloud, and give me a teacher view with the counts.* | ![Word cloud](https://lmscloud.io/images/mod_miniapp/words.png) |
| 🗳️ *Make a vote on where our class trip should go: the science museum, the zoo, the aquarium or a castle. Students see the results after they vote and can change their vote. In my view, show who voted for what and who hasn't voted yet.* | ![Class trip vote](https://lmscloud.io/images/mod_miniapp/vote.png) |
| 🦇 *Make an "Animal detective" miniapp activity: three quick multiple-choice questions about tricky animals (graded automatically), then one open question: "Explain why a bat is a mammal and not a bird." I will mark the explanation myself with a rubric: Science facts (0-2) and Explaining clearly (0-2). Until I mark it, students should see that their answer is waiting for my feedback, then their marks and my comments. Give me a teacher view where I see the answers that need marking, pick the rubric levels, write a comment and save.* | ![Animal detective](https://lmscloud.io/images/mod_miniapp/detective-teacher.png) |
| 🎯 *Make a physics simulation: students set the angle and the speed of a cannon and try to hit a target. Draw the trajectory and show the maximum height and the distance.* | ![Cannon challenge](https://lmscloud.io/images/mod_miniapp/cannon.png) |
| 🧠 *Make a 4x4 memory game with these pictures (25 attached). Use 8 random ones in each game, and remove the matched pairs from the board.* | ![Memory game](https://lmscloud.io/images/mod_miniapp/memory.png) |
| 🌊 *Make a brainstorm wall about plastic in the ocean with three columns: causes, effects and solutions. Students post short sticky notes that everyone sees as they appear, and can edit or delete their own. I want to hide notes, lock the wall, and give each student a participation grade with a comment.* | ![Brainstorm wall](https://lmscloud.io/images/mod_miniapp/wall.png) |
| 👋 *Make a morning check-in: students check in, their picture appears in a random place on a map with four moods, and they drag it to how they feel today. Everyone sees the pictures move. In my view, show who checked in and who hasn't yet.* | ![Morning check-in](https://lmscloud.io/images/mod_miniapp/checkin.png) |
| 🎮 *Make a tic-tac-toe arena: students press "I want to play" and get a random opponent. Whoever thinks longer than 30 seconds on a move loses. When they don't play, they can watch the other games, and a log shows who played and who won.* | ![Tic-tac-toe arena](https://lmscloud.io/images/mod_miniapp/tictactoe.png) |
| 🎙️ *Make a voice discussion: ask "If you could take only one thing to a desert island, what would it be and why?" Students answer with a voice message of up to 30 seconds. Show the answers as a chat with everyone's picture and a waveform, and let everyone play them.* | ![Voice discussion](https://lmscloud.io/images/mod_miniapp/voices.png) |

## 🚀 How to use it

<table>
<tr>
<td width="400"><img src="https://lmscloud.io/images/mod_miniapp/how-it-works.png" alt="Download the Mini app skill from the activity form" width="400"></td>
<td>

#### Option 1: Copy and paste

Open the activity form, **download the skill** and give it to your AI assistant. Paste the content and the settings
that the assistant writes into the form.

#### Option 2: Web services

Create a **web service** token for a service with the `mod_miniapp_*` functions, and give it to your AI assistant with
the skill. The assistant calls the web services of Moodle and creates or updates the activities for you.

#### Option 3: AI agent

Use it with the [AI agent](https://lmscloud.io/products/ai-agent). It already has the skill and all the functions.
The [AI agent demo sites](https://demo.lmscloud.io/) have Mini app installed, with a course that has all the
examples above.

</td>
</tr>
</table>

## 🔌 Backend subplugins

- 📋 **Questionnaire** stores the answers to quizzes, polls and feedback forms, and grades them automatically or by
  hand. Students work and submit independently. Only aggregated statistics from all students can be shared, such as
  the results of a vote.
- 🤝 **Collaboration** keeps a shared board for each group, where students write together and see each other's
  changes live: a chat, a brainstorm wall, a pixel board or a wiki. Teachers can hide items, lock the board and grade
  each student by hand. Live updates need [tool_realtime](https://marketplace.moodle.com/plugins/tool_realtime);
  without it, students refresh the board to see the changes.

If this is not enough, you can extend the plugin functionality with additional backend plugins.

## 🔒 Why is it safe?

- 🧱 **Sandbox**: the app runs in a sandboxed frame with its own origin. It cannot read the Moodle page, its cookies or
  its sesskey, and the Moodle page cannot reach into the app. Its HTML is never added to a Moodle page, so text
  cleaning does not apply to it.
- 🌐 **No external resources**: by default the app loads and requests only its own files from the site, so it does not
  share the students' IP addresses or data with other servers by accident. The administrator can allow external
  resources, for example for libraries from a CDN.
- 🚩 **No XSS risk flag**: `mod/miniapp:addinstance` carries no risk, because the app adds no XSS risk. The activity
  description is shown without cleaning, as in every activity, and `moodle/course:manageactivities` already carries
  RISK_XSS for it. mod_miniapp works with "Content cleaning everywhere" (`$CFG->forceclean`).
- 📁 **Files**: the app gets its files, recordings and user pictures from the plugin's own endpoint, with a key that
  belongs to one user and one activity and expires within two days. The endpoint serves only the files of this
  activity.
- 🌉 **Bridge with guardrails**: only the app that the page loaded can talk to Moodle, through a private channel. Its
  calls reach the server in batches, and the Collaboration backend limits how often each student can write.
- ⚙️ **Backend configuration**: next to the app's HTML, the teacher who creates the activity sets its "Backend
  configuration", which the AI assistant usually writes together with the app. It holds the questions with their
  correct answers, or the fields of a shared board with their limits. Students cannot see it: the app gets only what it
  needs to show, such as the questions and their options.
- ✅ **Validation on the server**: students cannot forge their requests. The server checks every answer against the
  backend configuration, such as the options of a question, the range of a number, the length of a text, and the type
  and size of a file, and the site's antivirus scans every upload. It also enforces the number of attempts, the dates
  of the activity and the locks, and cleans HTML answers when it saves them.
- 🎯 **Answers stay on the server**: the app never gets the correct answers while a student works. After submitting,
  students see whether their own answers were right, and the correct answers only if the teacher chooses so.
- 🛡️ **The server decides**: grades, completion and who sees what are decided on the server, never in the app.
- 🔍 **Security review**: every release is reviewed by [MDL Shield](https://mdlshield.com).
  [![MDL Shield](https://img.shields.io/endpoint?url=https%3A%2F%2Fmdlshield.com%2Fapi%2Fbadge%2Fpublisher%2Flmscloud%2Fmod_miniapp)](https://mdlshield.com/reviews/publisher/lmscloud/mod_miniapp)

## 📜 License

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with this program. If not, see
<https://www.gnu.org/licenses/>.
