# Hooknot Dashboard (local_hnddashboard)

A dashboard for Moodle that shows each person the work that matters to them: learners, teachers and site administrators each get their own page. It works on Moodle 4.5 to 5.3 and needs no other plugin.

## What each page shows

**Learning** starts with the next thing to do. Below it are the learner's courses with their progress, what is coming up, what they have completed, and recent grades, feedback and date changes. Overdue work stays on the list for four weeks while it can still be handed in. A learner with a group date, a personal date or an extension sees that date and not the original one.

**Teaching** shows the assignments waiting to be graded, how many learners opened each course, what is coming up and recent date changes.

**Site administration** shows how many people signed in, two of Moodle's own system checks, and which optional plugins are in use.

People who both teach and learn can switch between the two pages.

## Choose a period

The buttons at the top set the period for the whole page: Day, Week, 2 weeks or Month (four weeks). Everyone starts with a week, and the dashboard remembers the last choice of each person. Lists that look back use the past period, and lists that look ahead use the next one.

## Arrange the cards

**Arrange cards** lets each person set up their own page. They can move cards by dragging or with the arrows, hide the ones they do not need, and give attendance, checklists, questionnaires, H5P, certificates, Completion Progress or Level Up XP a card of its own. **Back to the standard layout** undoes all of it.

The administrator's settings still decide which cards are available. Switch off **Let people arrange their own cards** to show everyone the standard layout.

## What the colours mean

Red is overdue or a problem, amber is due today or needs attention, blue is due tomorrow or new, green is done or live now, and grey is later. Every colour comes with a word, so nothing depends on colour alone.

## Requirements

- Moodle 4.5 to 5.3
- PHP 8.1 or later

## Install

This is a beta release, so try it on a test site first. Installing it changes nothing until you switch it on.

1. Copy this folder to `public/local/hnddashboard` on Moodle 5.1 and later, or to `local/hnddashboard` on Moodle 4.5 and 5.0.
2. Open Site administration > Notifications, or run `php admin/cli/upgrade.php`.
3. Preview the dashboard with the link under Site administration > Plugins > Local plugins > Hooknot Dashboard. You can open all three pages. Learning and Teaching show your own courses, so enrol yourself in a course to see them with content.
4. When you are happy with it, switch on **Use Hooknot Dashboard for normal Dashboard visits**.

Moodle's own Dashboard has to be on: **Enable Dashboard** under Site administration > Appearance > Navigation. People without a page of their own, such as managers who are not enrolled in a course, keep the Moodle Dashboard. To change your own Moodle Dashboard later, open `/my/index.php?edit=1`. It stays open until you turn editing off.

Switching **Use Hooknot Dashboard for normal Dashboard visits** off brings back the Moodle Dashboard. Uninstalling the plugin also removes the preferences it stored.

## Optional plugins

The dashboard reads H5P and BigBlueButton from Moodle itself. It also reads [Attendance](https://marketplace.moodle.com/plugins/mod_attendance), [Custom certificate](https://marketplace.moodle.com/plugins/mod_customcert), [Zoom meeting](https://marketplace.moodle.com/plugins/mod_zoom), [Checklist](https://marketplace.moodle.com/plugins/mod_checklist), [Completion Progress](https://marketplace.moodle.com/plugins/block_completion_progress), [Questionnaire](https://marketplace.moodle.com/plugins/mod_questionnaire) and [Level Up XP](https://marketplace.moodle.com/plugins/block_xp) when they are installed. Questionnaire and Custom certificate are read on Moodle 5.0 and later, and the others on every supported version. A plugin that is missing, switched off, too old or failing is left out, and the rest of the page still loads. The administrator page lists each one and its status.

A BigBlueButton room that stays open for weeks is listed as a live class on its first day only, so it does not stand above real deadlines all term.

## Permissions and privacy

The dashboard follows Moodle's permissions, separate groups, hidden activities and hidden grades. Teachers see totals for learners they are allowed to see. Only site administrators see the sign-in totals, which come from the Moodle log.

For each person it stores the time of their last visit to the Learning and Teaching pages, their chosen period, and how they arranged their cards. These are part of Moodle's data export. It sends nothing to another server.

## Colours

Under Dashboard colours on the settings page, **Follow Moodle theme** uses the active theme, including Boost's light and dark modes. **Dashboard role colours** gives Learning a teal banner, Teaching a blue one and Site administration a plum one. **Custom colours** lets you set your own, and each page can have its own accent and banner. A preview shows the result before you save.

## Documentation and bug reports

The documentation is at <https://hooknotdigital.com/plugins/hooknot-dashboard/>. Report problems in the [GitHub issues](https://github.com/hooknotdigital/moodle-local_hnddashboard/issues); they are public, so leave out people's names and email addresses.

## Licence

GNU GPL v3 or later (see [COPYING.txt](COPYING.txt)). Copyright 2026 Hooknot Digital.

The licence covers the code. It does not give permission to use the Hooknot Digital name or logo, or the name Hooknot Dashboard, for a changed version or another product, or to suggest that Hooknot Digital made or supports it. If you share a changed version, keep the copyright notices, say that you changed it, and give it a different name.

## Contributors

[Rohin Grover](https://github.com/rohingrover)
