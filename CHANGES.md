# Changes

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
