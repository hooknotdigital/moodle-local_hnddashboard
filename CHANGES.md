# Changes

## 0.17.1 (beta)

- Edit mode no longer brings back the Moodle Dashboard for teachers and administrators. To change your own Moodle Dashboard, open `/my/index.php?edit=1`. It stays open until you turn editing off, and the settings page has a link to it. The link also works for someone who has never opened the Moodle Dashboard, so the first block they add is kept.
- The page where administrators set up the default Dashboard is no longer replaced.
- People without a page of their own, such as managers who are not enrolled in a course, keep the Moodle Dashboard and no longer get an empty page.
- Administrators can preview all three pages before switching the dashboard on.
- The preview link is now part of the main setting, so it is also on the page Moodle opens after an installation. The setting warns you when Moodle's own Dashboard is switched off.
- A link to a page you do not have opens your own page and no longer shows an error.
- Grades that were moved into a hidden grade category are no longer shown under What has changed or in the H5P section.
- Assignments with marking allocation are listed only while work is waiting. A marker who cannot allocate markers sees the number for their own learners, and everyone else gets a link to the grading list. Assignments for teams or with several markers always get the link. Work stays listed after a marker has been allocated and until it has been marked, and a marker who has finished no longer sees it. The number of new submissions now also works with allocated markers on Moodle 5.2 and 5.3.
- A teacher with many quizzes and assignments no longer misses the grading deadlines that come after them. Someone who may take only one quiz or hand in only one assignment of a course still sees its date.
- With the colours of the theme, buttons use the theme's own text colour, so they can be read on a light brand colour.
- Large sites: date changes are read from the Moodle log once and not again for each person, sign-in figures are kept for five minutes, and counting checklist sign-offs needs less memory.
- Custom certificate and Questionnaire say that they need Moodle 5.0 when the site is older, and no longer ask for a version that does not exist for it.
- H5P and BigBlueButton come with Moodle, so the list of integrations now only says that they work. Before, it called the BigBlueButton of Moodle 4.5 older than the tested version.
- The table under "Show the numbers" in the Sign-ins card no longer breaks words in the middle. It has short dates and slightly smaller text, so a month is less than half as long as before, and its first heading starts with a capital. On Moodle 4.5 the line above the table has the same small text as the table.
- In the preview, the notes under the banner have space above them.

## 0.17.0 (beta)

- Arrange cards: each person can put the cards of their own pages in the order they want. Drag a card by its handle with a mouse or a finger, or use its arrows. The arrows also work with a keyboard, and without JavaScript.
- Hide the cards you do not need, and bring them back from the list of hidden cards. A hidden card is not read either, unless another card uses the same information.
- Attendance, checklists, questionnaires, H5P, certificates, Completion Progress and Level Up XP can each be a card of their own, so a page can show only a checklist or only attendance.
- "Back to the standard layout" undoes all of a person's changes to a page.
- The administrator's switches still decide which cards are available. A new setting, "Let people arrange their own cards", is on by default. Turning it off shows everyone the standard layout.
- The saved layouts are part of Moodle's data export, and are removed when the plugin is uninstalled.

## 0.16.0 (beta)

First public release.

- One dashboard page for each role: Learning, Teaching and Site administration. People with more than one role can switch between them.
- A period for the whole page: Day, Week, 2 weeks or Month (four weeks). It starts with a week and remembers each person's last choice.
- Learners see the next thing to do, their progress in each course, what is coming up or overdue, what they have completed, and recent grades, feedback and date changes. Group dates, personal dates and extensions replace the original date.
- Teachers see the assignments waiting to be graded, how many learners opened each course, what is coming up and recent date changes.
- Site administrators see how many people signed in, two of Moodle's own system checks and which optional plugins are in use.
- The same colours everywhere: red for overdue, amber for today, blue for tomorrow or new, green for done, grey for later. Each colour comes with a word.
- Reads H5P and BigBlueButton from Moodle core, and Attendance, Custom certificate, Zoom, Checklist, Completion Progress, Questionnaire and Level Up XP when they are installed. A plugin that is missing, switched off or failing is skipped, and the rest of the page still loads.
- Follows the colours of the active theme, or uses role colours or your own palette.
- Off by default. Administrators can preview it first, and turning it off brings back the Moodle Dashboard.
- Works on Moodle 4.5 to 5.3, in right-to-left languages and with a keyboard.
