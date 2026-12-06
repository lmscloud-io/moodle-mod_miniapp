# Mini app

Vibe-code your interactive and *graded* activity within minutes and make your Moodle courses more engaging
without installing any other plugins.

Flexible and safe, and can run even with `$CFG->forceclean`.

Here are some examples of what you can create:

- a quiz with drag and drop, sorting or matching questions, with the grade in the gradebook
- flashcards or a memory game for vocabulary
- a listening exercise with audio files uploaded to the activity
- an interactive simulation or graph: a pendulum, a supply and demand curve, a geometry construction
- a poll or a feedback form, with the results summarised in charts for the teacher
- a timeline, a map or a labelled diagram to explore
- a branching scenario or a role play

## How it works

The teacher describes the activity to an AI assistant, with the skill they can download from the activity form,
and pastes the HTML that the assistant writes into the form. With the
[AI agent](https://lmscloud.io/products/ai-agent) plugin, the agent can create the activity itself.

The HTML runs in a sandboxed frame with its own origin: it cannot read the Moodle page, its cookies or its
sesskey, and it is never added to the page, so text cleaning does not apply to it. The app sends data to the
server only through the activity's backend, a subplugin that checks the data and records the responses, grades
and completion.

## License

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with this program. If not, see
<https://www.gnu.org/licenses/>.
