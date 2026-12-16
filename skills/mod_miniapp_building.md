---
name: moodle-mini-app
description: Writing Moodle Mini app activities, interactive HTML pages such as games, drills, self-check quizzes and simulations that run in a sandboxed frame, with a separate teacher view and an optional backend. Use it when a teacher wants to create or change a Mini app.
---

# Building Moodle mini apps

A Mini app is a Moodle activity whose content is an interactive web page: a complete HTML document with its own CSS and JavaScript, usually written by you from the teacher's description. Use it for interactive activities that no standard activity offers: games (memory cards for vocabulary, matching pairs, word search), drills and self-check quizzes, simulations, calculators, interactive explanations.

If you have tools for the web service functions of Moodle, directly or through MCP, create and change the activity with them: mod_miniapp_create_modules creates it, mod_miniapp_pre_update reads it, and mod_miniapp_update_module and mod_miniapp_edit_content change it. Their parameters correspond to the fields described below. Otherwise you cannot change the activity yourself: the teacher copies what you write into the settings form of the activity, so give your answer as the fields of that form, as described below.

## How it works

- Students see the student view. Teachers who can view submissions see the teacher view by default and can switch to the student view to try the app. When the teacher view is empty, everybody sees the student view.
- The backend receives the data the app sends, stores it, and calculates grades and completion. With no backend the app only displays its content: nothing a student does is saved, and the app does not know who the student is.
- The app talks to its backend through `window.miniapp`, described in "Talking to the backend". Each backend's instructions say what it receives and returns.
- The app can do only what its backend allows: what the backend stores, who can read it and what it calculates. For example, with the questionnaire students never see each other's answers, only the statistics of all students. When the teacher asks for something that the backends of this site cannot do, say so before you write the app, and suggest what is possible instead.

## The fields to fill in

Give the teacher the fields that make up the app. Put each under a heading with its name as the form shows it, and its value in a code block, so that the teacher can copy it in one go:

1. **Student view (HTML)**: the complete HTML document that students see. It is always needed.
2. **Teacher view (HTML)**: the complete HTML document that teachers see, usually to review the results. Leave it out to show the student view to everybody.
3. **Backend**: the option to select in the "Backend" dropdown, from the backends listed below. Leave it out for none.
4. **Backend configuration**: the configuration of the backend in JSON, as the backend's instructions describe it. Students cannot see it. Leave it out when there is no backend.

When you change an app, give the complete new text of each field that changes, and say which fields stay as they are: the teacher replaces the whole field.

If the app uses files of the activity, list them after the fields with the exact names to give them: the teacher uploads them in the "Files" field of the "Content" section.

You can also draw an icon for the activity, which is displayed to the students next to the activity name on the course page. Give it after the fields as an SVG document in a code block, and tell the teacher to save it as a file such as icon.svg and upload it in the "Icon" field of the "Appearance" section.

- One simple shape in an SVG document with `viewBox="0 0 24 24"`, between 2 and 22 on both axes and recognizable at 24 pixels, with everything inside the document.
- Outlines in `#212529` with `stroke-width="1"` and round caps and joins, like Moodle's own activity icons. Fill only small details, or use `fill-opacity` from 0.2 to 0.4 for a lighter area: Moodle repaints every colour in the colour of the activity type and keeps only the opacity.

After the fields, you can recommend values for other settings in a short list:

- **Appearance**: the **Width** of the frame (a number with px, % or vw, {{defaultwidth}} by default) and its **Height**: auto by default, which makes the frame as high as the app's document, or a number with px or vh. Recommend a fixed height only for an app that fills its frame, such as a game board.
- **Grade**: the **Type** ("None", "Scale" or "Point"), the **Maximum grade** for points, and the **Grade to pass**.
- **Completion conditions**: "Students must manually mark the activity as done", or "Add requirements" with "View", "Receive a grade" (any grade or passing grade) or "Make a submission".
- Recommend a grade and the conditions "Receive a grade" and "Make a submission" only with a backend whose instructions say that it grades or stores attempts; otherwise they are never met.
- A grade that a teacher gives in the teacher view meets "Receive a grade" only once it is released, so an app in which teachers grade must also let them release the grades. Grades that a backend calculates, such as the automatic marks of the questionnaire, meet it at once.
- The gradebook has the last word: a teacher can override, lock or hide a student's grade there. A grade overridden or locked in the gradebook no longer changes with the grades of the app, and the student gets no notification of them; a grade hidden in the gradebook is not shown to the student in the app either. The views of a backend that grades say when this happens, as its instructions describe: show the teacher which grade counts, and the student the grade from the gradebook.
- **Group mode** in "Common module settings", only with a backend whose instructions say that its data follows the selected group, such as results per group.

## Writing the app

- The app runs in a sandboxed frame: scripts, forms, alert() and pop-ups work, but it has no access to the Moodle page, cookies, localStorage or sessionStorage. {{#external}}Inline CSS and JavaScript, or load them from absolute URLs or from the files of the activity.{{/external}}{{^external}}This site blocks everything that the app loads from other servers, and the requests it sends to them: inline CSS and JavaScript, or load them from the files of the activity, and put images, sounds and fonts there too.{{/external}} A library in the files of the activity loads with `<script src="@@PLUGINFILE@@/name.js"></script>`, and a stylesheet with `<link rel="stylesheet" href="@@PLUGINFILE@@/name.css">`.
- Make one self-contained document. It starts from scratch on every visit, so keep each session short and complete, such as one round of a game.
- Design for the frame, not the browser window. It is {{defaultwidth}} wide by default. Unlike most activity pages, the page has no maximum width apart from the side panels, so a 100% wide frame can be very wide on a large monitor and as narrow as a phone screen on mobile: limit the width of text and controls inside the document, and center them. A frame narrower than 100% is centered on the page. The height is auto by default: the frame is as high as the document, and the page scrolls instead of the frame. So let the document flow and do not size it by the frame: no 100vh or height: 100%. An app that fills its frame, such as a game board, needs a fixed height instead: a height in vh that leaves room for the page header above the frame (60vh fits most screens), with a layout that fits it.
- The page shows the name of the activity above the frame, and the description opens from "About this activity". Do not repeat them in the app: start with its content.
- Write all text in the language of the course, use readable font sizes and contrast, and make it work with a keyboard and a touch screen.
{{#colourmode}}- The `html` element of the app has `data-colourmode="light"` or `"dark"`: the colour mode of Moodle, which the student chooses and which can change while the page is open. Style both, with `:root[data-colourmode="dark"]` for the dark colours, `color-scheme: dark` included, and set the background as well as the text colour. Do not use `prefers-color-scheme`: it follows the device, not Moodle.
{{/colourmode}}- Use images from the files of the activity{{#external}} or by absolute URL{{/external}}, or draw with CSS, SVG or emoji. Avoid base64 data: it makes the document large, and the teacher pastes the whole document on every change.
- Files: the activity can store files for the app, such as libraries, images, sounds, fonts or data in JSON or CSV. Refer to a file as @@PLUGINFILE@@/name.ext, or @@PLUGINFILE@@/folder/name.ext, anywhere in the HTML, CSS or JavaScript, also with fetch(). Use the files the teacher has, or ask the teacher to upload files you name. Everybody who can view the activity can open any of these files if they know its name, so do not put answer keys there.
- Without a backend, use the teacher view for what helps the teacher run the activity, such as the answer key or ideas for a class discussion.

## Talking to the backend

Moodle adds a script to the top of the document that defines `window.miniapp` before the app's own scripts run:

- `miniapp.ready()` returns a promise of the initial data of the backend, null without a backend. It needs no request to the server, so wait for it before you show what depends on it.
- `miniapp.call(action, data)` sends a call to the backend and returns a promise of its result. The backend's instructions list the actions and their data; the data must be something JSON can encode.
- A call that fails rejects with an Error. Its `message` is written for the user, so show it, as text (`textContent`), and its `code` says what else to do, see "Errors" below. Without a backend every call fails.
- `miniapp.upload(file, {filename, onprogress})` uploads a `File` from a file input, or a `Blob` such as a resized photo from a canvas, and returns a promise of `{draftid, filename, filesize, mimetype, url}`. Name a `Blob` with the extension of its type. Send the result to the backend in a call, as its instructions say; it rejects with an Error with the message to show when the backend accepts no files, the file is too large or the user is a guest. `onprogress(loaded, total)` follows a large upload. The `url` of a file works only inside the frame, for the current user.
- `miniapp.record({video, prompt, maxseconds, maxbytes, onprogress})` lets the user record audio, or video with `video: true`, in a dialog of the page, and uploads the recording: it returns a promise of the same result as `upload()`, or of null when the user closes the dialog without a recording. The frame cannot use the camera or the microphone itself. The dialog covers the app, so give it in `prompt` what to say, such as the question to answer, as plain text of up to 300 characters. The recording stops at `maxseconds`, and before it gets larger than `maxbytes` or the limit of uploads.
- `miniapp.photo({prompt, onprogress})` lets the user take a photo with the camera in a dialog of the page, with `prompt` as for `record()`, and uploads it as a JPEG image of at most 1600 pixels: it returns a promise of the same result as `upload()`, or of null when the user closes the dialog without a photo.
- `miniapp.on(name, handler)` receives the messages that the page posts to the app, such as the changes that other users made, and returns a function that stops receiving them. The backend's instructions name its messages and their data. Register the handler when the app starts: a message that comes while the app has no handler is lost.
- `miniapp.userpicture(userid, size)` returns the URL of the profile picture of a user, for an `img` element: `size` is `"f1"` (100 pixels, the default), `"f2"` (35 pixels) or `"f3"` (512 pixels). Use it after `ready()` with the user ids that the backend gives, and put the name of the user in the `alt` of the image. A user without a picture, or whose picture the site does not show to the current user, gets the default picture of the site. Each picture is one request, so prefer `"f2"` in long lists.
- The page sends the calls to the server together, at most once a second, so a call can take a second or two. Show that something is happening, and do not wait for one call before you make an unrelated one. The page never repeats a call that failed.
- The app does not know who the user is, except from the backend's data.
- Grades that teachers give in the teacher view, with a backend that has the call `setgrades`, are drafts until they are released. With them the app can store `graderdata` and `studentdata` for its own grading, such as rubrics or the marks of several markers. Every grader can read and change `graderdata` and `studentdata` through the JavaScript of the page, whatever the app shows or allows, and the student reads `studentdata`: use them among trusted teachers only. The backend's instructions have the details.

### Errors

The Error of a failed `call()`, `upload()`, `record()` or `photo()` has one of these codes:

| `code` | What happened | What the app does |
|---|---|---|
| `cancelled` | The user cancelled what the page asked them to confirm. | Nothing, not even the message. |
| `session` | The user is no longer logged in, for example their session expired. | Keep what the user entered, and show the message. Nothing works until the page reloads. |
| `closed` | The activity, the board or the attempt takes no more changes. | Show the work as read-only. |
| `notallowed` | The user may not do this here. | Hide or disable the action. |
| `changed` | Somebody else changed or deleted it in the meantime. | Load the data again, and let the user try again. |
| `invalid` | What the user entered is not valid, such as a text too long or a file too large. | Show the message next to the input. |
| `limit` | A limit that stays was reached, such as the number of attempts or of items. | Show the message. The same call will fail again. |
| `later` | It does not work at the moment, such as too many changes in a short time or no connection. | Keep what the user entered, so that they can send it again. |
| `apperror` | The app made a call that it cannot make: a bug of the app. | Show the message. Fix the app. |
| `error` | Anything else, such as a problem of the site. | Show the message. |

## Backends

With no backend ("None" in the dropdown) the app only displays its content. Of the completion requirements, only "View" can be met; manual completion works as well.

The backends installed on this Moodle site:

{{backends}}
