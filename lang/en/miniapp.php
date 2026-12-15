<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English language pack for Mini app
 *
 * @package    mod_miniapp
 * @category   string
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['aboutactivity'] = 'About this activity';
$string['activitybackenddisabled'] = 'This activity does not work at the moment: its backend "{$a}" is disabled on this site.';
$string['activitybackendmissing'] = 'This activity does not work at the moment: its backend "{$a}" is not installed on this site.';
$string['aiwarning'] = 'The sections "Content" and "Backend" are meant to be filled in by AI. <a href="{$a}">Download the Mini app skill</a>, give it to your AI assistant and describe the activity you want.';
$string['aiwarningresult'] = 'The assistant will write the <b>Student view</b>, the <b>Teacher view</b> and the <b>Backend configuration</b> for you to paste here, tell you which <b>backend</b> to select, and may recommend values for other settings.';
$string['allowexternal'] = 'Allow external resources';
$string['allowexternal_desc'] = 'Lets mini apps load scripts, styles, fonts, images and videos from other servers and send requests to them. Those servers learn the IP addresses of the users and receive whatever the app sends them. When this is off, a mini app loads and requests only its own files from this site. Turning it off does not stop a mini app that is deliberately written to send data to another server, for example by redirecting to it.';
$string['attemptchanged'] = 'The student changed this attempt. Reload to see the new answers.';
$string['attemptfinished'] = 'This attempt is already finished.';
$string['attemptlocked'] = 'Someone else is saving this attempt. Try again in a moment.';
$string['attemptnotfinished'] = 'Only finished attempts can be graded.';
$string['backend'] = 'Backend';
$string['backend_help'] = 'Processes the data that the mini app sends to the server: stores the responses, calculates grades and completion. With "None" the mini app only displays the content.';
$string['backendactionnotsupported'] = 'The backend does not support the action "{$a}".';
$string['backendconfig'] = 'Backend configuration';
$string['backendconfig_help'] = 'Configuration of the backend in JSON format. It is usually created together with the content. Students cannot see it.';
$string['backenddisabled'] = 'The backend "{$a}" is disabled on this site.';
$string['backendlocked'] = 'The backend cannot be changed because the activity has user data. To use another backend, duplicate the activity, as the copy has no user data, or reset the course.';
$string['backendnotinstalled'] = 'The backend "{$a}" is not installed.';
$string['backendwarning'] = 'Warning';
$string['bridgeinvalidjson'] = 'The data of the call is not valid JSON.';
$string['calendaraction'] = 'Open';
$string['calendaropen'] = '{$a} opens';
$string['closebeforeopen'] = 'The closing time must be after the opening time.';
$string['codechoosefile'] = 'choose a file';
$string['codecopy'] = 'Copy';
$string['codecopy_label'] = 'Copy {$a}';
$string['codedownload_label'] = 'Download {$a}';
$string['codefiletype'] = 'Drop or choose one file of these types: {$a}.';
$string['codehint_html'] = 'Paste the HTML, drag an HTML file here, or {$a}.';
$string['codehint_json'] = 'Paste the JSON, drag a JSON file here, or {$a}.';
$string['codereplace'] = 'Replace the content of this field with the file {$a}?';
$string['codereplacebutton'] = 'Replace';
$string['codereplacetitle'] = 'Replace the content';
$string['completiondetail:submit'] = 'Make a submission';
$string['completionsubmit'] = 'Make a submission';
$string['content'] = 'Student view (HTML)';
$string['content_help'] = 'The page that students see. It is displayed in a sandboxed frame and can use any JavaScript and CSS.';
$string['editnotfound'] = 'Edit {$a}: the old text was not found in the document. Read the current document and try again.';
$string['editnotunique'] = 'Edit {$a->index}: the old text occurs {$a->count} times in the document. Include more surrounding text so that it occurs once.';
$string['eventboardcleared'] = 'Board cleared';
$string['eventboardlocked'] = 'Board locked';
$string['eventboardunlocked'] = 'Board unlocked';
$string['eventgradeupdated'] = 'Grade updated';
$string['eventitemimported'] = 'Item imported';
$string['eventitemshidden'] = 'Items hidden';
$string['eventitemsshown'] = 'Items shown again';
$string['eventsubmissionfinished'] = 'Submission finished';
$string['eventsubmissiongraded'] = 'Submission graded';
$string['eventsubmissionimported'] = 'Submission imported';
$string['eventsubmissionreopened'] = 'Submission reopened';
$string['eventsubmissionstarted'] = 'Submission started';
$string['externalblocked'] = 'This site does not allow mini apps to use other servers, so parts of this app may not work. It tried to use: {$a}. Put what it needs in the files of the activity, or ask your AI assistant to change the app.';
$string['fieldfileaccept'] = '"accept" must be a list of file types, such as ["web_image"], ["web_audio"], ["web_video"], ["document"] or ["*"] for any file.';
$string['fieldfilemaxbytes'] = '"maxbytes" must be a whole number of bytes, greater than 0.';
$string['fieldfilemaxfiles'] = '"maxfiles" must be a whole number from 1 to {$a}.';
$string['fieldfileunknowntypes'] = 'unknown file types in "accept": {$a}.';
$string['fieldtext'] = 'expected a string';
$string['filenotfound'] = 'The activity has no file "{$a}".';
$string['files'] = 'Files';
$string['files_help'] = 'Files that the student and teacher views can use, such as images, sounds or data. In the HTML, refer to a file as @@PLUGINFILE@@/filename, or @@PLUGINFILE@@/folder/filename for a file in a folder.

Everybody who can view the activity can open any of these files if they know its name, even if the app does not show it. Do not upload answer keys or other files that students must not see.';
$string['gradecomment'] = 'A comment must be text of at most {$a} characters, or null.';
$string['gradedatainvalid'] = 'The grading data must be a JSON object, or null.';
$string['gradedatatoolarge'] = 'The grading data of a user are larger than {$a} bytes.';
$string['gradelocked'] = 'Someone else is saving grades in this activity. Try again in a moment.';
$string['gradenotpoints'] = 'The activity is not graded in points.';
$string['gradeoutofrange'] = 'A grade must be a number from 0 to {$a}.';
$string['gradereleasenograde'] = 'The user with id {$a} has no grade to release.';
$string['gradeunknownuser'] = 'The user with id {$a} is not a participant whom you can grade.';
$string['gradingstarted'] = 'Your teacher has started grading this attempt.';
$string['height'] = 'Height';
$string['height_help'] = 'Height of the frame: auto to make it as high as the content of the app, or a number in px or vh (percent of the browser window height), for example 600px or 80vh. Use a fixed height for an app that fills its frame, such as a game board.';
$string['icon'] = 'Icon';
$string['icon_help'] = 'An icon of the activity, one SVG file, displayed next to the activity name on the course page. Moodle paints it in the colour of the activity type, like the standard icons. Leave it empty for the standard icon.';
$string['importdatainvalid'] = 'The data must be JSON text.';
$string['importentry'] = 'Entry {$a->number}: {$a->error}';
$string['importgrade'] = 'Grade {$a->number}: {$a->error}';
$string['importgradeduplicate'] = 'The user with id {$a} has another grade in this import.';
$string['importgroup'] = 'The group with id {$a} is not a group of the user that you can see in this activity.';
$string['importinprogress'] = 'The user with id {$a} has an attempt in progress.';
$string['importnotsupported'] = 'The backend of this activity does not support the import of work.';
$string['importtime'] = 'The time must be in the past, or 0 for now.';
$string['importunknownuser'] = 'The user with id {$a} is not a participant whom you can see.';
$string['invalidbackendconfig'] = 'The configuration is not valid JSON: {$a}';
$string['invalideditfield'] = 'Only content or teachercontent can be edited.';
$string['invalidgradepass'] = 'The passing grade must be between 0 and the maximum grade.';
$string['invalidgradesdata'] = 'The data must be an object such as {"grades": [{"userid": 7, "grade": 8.5, "released": true}]}, with each user once, and with userid and at least one of grade, comment, graderdata, studentdata and released in each entry; released is true or false.';
$string['invalidgroupid'] = 'The group is not one that you can see in this activity.';
$string['invalidgroupmode'] = 'The group mode must be 0 (no groups), 1 (separate groups) or 2 (visible groups).';
$string['invalidheight'] = 'Enter auto or a height such as 600px or 80vh.';
$string['invalidicon'] = 'The icon must be one SVG file.';
$string['invalidview'] = 'The view must be "student" or "teacher".';
$string['invalidwidth'] = 'Enter a width such as 100%, 800px or 90vw.';
$string['managebackends'] = 'Manage mini app backend plugins';
$string['messageattemptgradedbody'] = 'Your attempt in {$a->name} has been graded: {$a->url}';
$string['messageattemptgradedhtml'] = 'Your attempt in <a href="{$a->url}">{$a->name}</a> has been graded.';
$string['messageattemptgradedsubject'] = 'Your attempt in {$a} has been graded';
$string['messagegradeupdatedbody'] = 'Your grade in {$a->name} has been updated: {$a->url}';
$string['messagegradeupdatedhtml'] = 'Your grade in <a href="{$a->url}">{$a->name}</a> has been updated.';
$string['messagegradeupdatedsubject'] = 'Your grade in {$a} has been updated';
$string['messageprovider:attemptgraded'] = 'Notification that a teacher graded your work in a mini app';
$string['miniapp:addinstance'] = 'Add a new Mini app';
$string['miniapp:contribute'] = 'Contribute to Mini app without being a participant';
$string['miniapp:grade'] = 'Grade in Mini app';
$string['miniapp:hidesubmissions'] = 'Hide submissions of other users in Mini app';
$string['miniapp:importsubmissions'] = 'Import submissions and grades in Mini app';
$string['miniapp:locksubmissions'] = 'Lock and unlock submissions in Mini app';
$string['miniapp:submit'] = 'Participate in Mini app';
$string['miniapp:view'] = 'View Mini app';
$string['miniapp:viewsubmissions'] = 'View Mini app submissions';
$string['modulename'] = 'Mini app';
$string['modulenameplural'] = 'Mini apps';
$string['needsgrading'] = 'Needs grading';
$string['nobackend'] = 'None';
$string['nobackendcalls'] = 'This mini app has no backend to receive the data.';
$string['nocontent'] = 'This mini app has no content yet.';
$string['pluginadministration'] = 'Mini app administration';
$string['pluginname'] = 'Mini app';
$string['privacy:grade'] = 'Grade';
$string['privacy:gradedsubmissions'] = 'Graded submissions';
$string['privacy:gradesgiven'] = 'Grades given';
$string['privacy:items'] = 'Items on the board';
$string['privacy:log'] = 'Log of the items on the board';
$string['privacy:metadata:core_files'] = 'The files that users upload as their answers are stored with their submissions.';
$string['privacy:metadata:core_userkey'] = 'The app loads the files of the activity, and the files that users upload, through links with a key of the user. The key is created when the app first shows such a file, and expires after a day or two.';
$string['privacy:metadata:miniapp_grade'] = 'The grades that teachers give to users in the mini apps, in place of the grades from their submissions.';
$string['privacy:metadata:miniapp_grade:feedback'] = 'The comment of the teacher on the grade';
$string['privacy:metadata:miniapp_grade:grade'] = 'The grade, as a fraction of the maximum grade';
$string['privacy:metadata:miniapp_grade:graderdata'] = 'Data of the app that only the teachers who grade get, such as their marks on a rubric';
$string['privacy:metadata:miniapp_grade:graderid'] = 'The teacher who last changed the grade';
$string['privacy:metadata:miniapp_grade:released'] = 'Whether the grade is released to the user and the gradebook';
$string['privacy:metadata:miniapp_grade:studentdata'] = 'Data of the app that the teachers who grade and the user get, such as the marks on a rubric';
$string['privacy:metadata:miniapp_grade:timegraded'] = 'The time when the grade was last changed';
$string['privacy:metadata:miniapp_grade:timemodified'] = 'The time when the record was last changed';
$string['privacy:metadata:miniapp_grade:userid'] = 'The user who got the grade';
$string['privacy:metadata:miniapp_item'] = 'The items that users write on the boards of the mini apps, which they share with the other users of the board.';
$string['privacy:metadata:miniapp_item:authorid'] = 'The user who wrote the item last';
$string['privacy:metadata:miniapp_item:creatorid'] = 'The user who created the item';
$string['privacy:metadata:miniapp_item:data'] = 'The content of the item';
$string['privacy:metadata:miniapp_item:state'] = 'Whether the item is on the board, deleted or hidden';
$string['privacy:metadata:miniapp_item:stateuserid'] = 'The user who deleted or hid the item';
$string['privacy:metadata:miniapp_item:timecreated'] = 'The time when the item was created';
$string['privacy:metadata:miniapp_item:timemodified'] = 'The time when the item was last written';
$string['privacy:metadata:miniapp_item:timestate'] = 'The time when the item was deleted or hidden';
$string['privacy:metadata:miniapp_itemlog'] = 'The log of the changes of the items on the boards, which keeps what the configuration of the mini app chooses.';
$string['privacy:metadata:miniapp_itemlog:action'] = 'Whether the change created, updated or deleted the item';
$string['privacy:metadata:miniapp_itemlog:data'] = 'The content of the item after the change';
$string['privacy:metadata:miniapp_itemlog:timecreated'] = 'The time of the change';
$string['privacy:metadata:miniapp_itemlog:userid'] = 'The user who made the change';
$string['privacy:metadata:miniapp_submission'] = 'The submissions of the users in the mini apps, with the data that the backend of the mini app stores for them.';
$string['privacy:metadata:miniapp_submission:attempt'] = 'The number of the attempt of the user';
$string['privacy:metadata:miniapp_submission:data'] = 'The data of the submission, such as the answers of the user';
$string['privacy:metadata:miniapp_submission:feedback'] = 'The comment of the teacher on the submission';
$string['privacy:metadata:miniapp_submission:graderid'] = 'The teacher who last graded the submission';
$string['privacy:metadata:miniapp_submission:needsgrading'] = 'Whether the submission waits for a teacher to grade it';
$string['privacy:metadata:miniapp_submission:rawgrade'] = 'The grade of the submission';
$string['privacy:metadata:miniapp_submission:status'] = 'Whether the submission is in progress or finished';
$string['privacy:metadata:miniapp_submission:timecreated'] = 'The time when the submission was started';
$string['privacy:metadata:miniapp_submission:timefinished'] = 'The time when the submission was finished';
$string['privacy:metadata:miniapp_submission:timegraded'] = 'The time when the submission was last graded';
$string['privacy:metadata:miniapp_submission:timemodified'] = 'The time when the submission was last changed';
$string['privacy:metadata:miniapp_submission:userid'] = 'The user who made the submission';
$string['privacy:metadata:realtimeplugin'] = 'On a board of the Collaboration backend with the update mode "push", each change of the items goes through the plugins of "Real time events" to the open pages of the board.';
$string['privacy:metadata:realtimeplugin:authorid'] = 'The user who changed the item last, where the board shows it.';
$string['privacy:metadata:realtimeplugin:creatorid'] = 'The user who created the item, where the board shows it.';
$string['privacy:metadata:realtimeplugin:data'] = 'The values of the item that the board shows.';
$string['privacy:submissions'] = 'Submissions';
$string['recordagain'] = 'Record again';
$string['recordaudio'] = 'Record audio';
$string['recordblockedaudio'] = 'The browser does not let this page use the microphone. Allow it from the icon in the address bar, then try again.';
$string['recordblockedphoto'] = 'The browser does not let this page use the camera. Allow it from the icon in the address bar, then try again.';
$string['recordblockedvideo'] = 'The browser does not let this page use the camera and the microphone. Allow them from the icon in the address bar, then try again.';
$string['recordfailed'] = 'The recording could not start: {$a}';
$string['recordmirror'] = 'Mirror the preview';
$string['recordnotfoundaudio'] = 'No microphone was found. Connect one, then try again.';
$string['recordnotfoundphoto'] = 'No camera was found. Connect one, then try again.';
$string['recordnotfoundvideo'] = 'No camera or microphone was found. Connect them, then try again.';
$string['recordnotreadable'] = 'The browser cannot use the device. Another application may be using it: close that application, then try again.';
$string['recordphoto'] = 'Take a photo';
$string['recordphotoalt'] = 'The photo that you took';
$string['recordphototoolarge'] = 'The photo is too large to upload.';
$string['recordsizelimit'] = 'The recording stopped because a longer one would be too large to upload.';
$string['recordstart'] = 'Start recording';
$string['recordstop'] = 'Stop recording';
$string['recordtakeagain'] = 'Take again';
$string['recordtakephoto'] = 'Take photo';
$string['recordtime'] = 'Recording time';
$string['recordtoolarge'] = 'The recording is too large to upload. Record a shorter one.';
$string['recordtryagain'] = 'Try again';
$string['recordunsupported'] = 'This browser cannot record audio or video.';
$string['recordunsupportedphoto'] = 'This browser cannot use the camera.';
$string['recordupto'] = 'Up to {$a}';
$string['recorduse'] = 'Use this recording';
$string['recordusephoto'] = 'Use this photo';
$string['recordvideo'] = 'Record video';
$string['resetsubmissions'] = 'Delete all submissions and grades';
$string['scalenotavailable'] = 'The scale with id {$a} is not available in this course.';
$string['settings'] = 'Mini app settings';
$string['stealthnotallowed'] = 'An activity can be available but not shown on the course page only if the site allows it (allowstealth).';
$string['studentview'] = 'Student view';
$string['studentviewlabel'] = 'Student view button';
$string['studentviewlabel_help'] = 'Text of the button that switches to the student view. Only teachers see it. Leave it empty for "Student view".';
$string['submitnote:allowed'] = 'You have the capability "{$a}" and can participate as a student.';
$string['submitnote:nocapability'] = 'Preview only: you do not have the capability "{$a}" in this activity.';
$string['submitnote:notenrolled'] = 'Preview only: you are not enrolled in this course.';
$string['submitnote:preview'] = 'Preview only';
$string['subplugintype_miniappbackend'] = 'Mini app backend';
$string['subplugintype_miniappbackend_plural'] = 'Mini app backends';
$string['taskpurgeitems'] = 'Purge the items deleted or hidden on the boards more than 30 days ago';
$string['teachercontent'] = 'Teacher view (HTML)';
$string['teachercontent_help'] = 'The page that teachers see, usually to review the results. It is displayed in a sandboxed frame and can use any JavaScript and CSS. Leave empty to display the student view to everybody.';
$string['teacherview'] = 'Teacher view';
$string['teacherviewlabel'] = 'Teacher view button';
$string['teacherviewlabel_help'] = 'Text of the button that switches to the teacher view. Only teachers see it. Leave it empty for "Teacher view".';
$string['timeclose'] = 'Close the activity';
$string['timeclose_help'] = 'After this time the activity takes no answers, and its boards are locked. Students can still view it.';
$string['timeopen'] = 'Open the activity';
$string['timeopen_help'] = 'Before this time the activity takes no answers, and its boards are locked. Students can still view it. The calendar shows the opening time, with the time until the closing time when that is at most 9 hours later.';
$string['uploadfailed'] = 'The file could not be uploaded.';
$string['uploadguest'] = 'Guests cannot upload files. Log in to upload them.';
$string['uploadlimitreached'] = 'You have uploaded too many files in a short time. Wait a few minutes and try again.';
$string['uploadnotaccepted'] = 'This activity does not accept files.';
$string['uploadtoolarge'] = 'The file is too large: the limit is {$a}.';
$string['valuefilenotfound'] = 'The file "{$a}" was not found. Upload it again.';
$string['valuefilestoomany'] = 'There are too many files: the limit is {$a}.';
$string['valuefiletoolarge'] = 'The file "{$a->filename}" is too large: the limit is {$a->limit}.';
$string['valuefiletype'] = 'The type of the file "{$a}" is not accepted.';
$string['valuenumbermax'] = 'The number must be at most {$a}.';
$string['valuenumbermin'] = 'The number must be at least {$a}.';
$string['valuenumberstep'] = 'The number must be in steps of {$a}.';
$string['valuetexttags'] = 'The text cannot contain HTML tags. If you mean "<", put a space after it.';
$string['valuetexttoolong'] = 'The text can have at most {$a} characters.';
$string['viewmode'] = 'View';
$string['width'] = 'Width';
$string['width_help'] = 'Width of the frame in px, % or vw (percent of the browser window width), for example 100% or 800px.';
