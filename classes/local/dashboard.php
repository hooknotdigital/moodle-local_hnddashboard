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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Builds the signed-in user’s workspace from Moodle data.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core\url;
use core_completion\progress;

/**
 * Builds the learning, teaching and site administration pages.
 */
final class dashboard {
    /** Courses shown on one page of the course list. */
    private const COURSES_PER_PAGE = 8;

    /** Courses shown before "Show more". */
    private const COURSES_VISIBLE = 4;

    /** Assignments shown before "Show more". */
    private const GRADING_VISIBLE = 5;

    /** How far back to look for work that is overdue but can still be handed in. */
    private const OVERDUE_WINDOW = 4 * WEEKSECS;

    /** Assignments listed, longest queue first. */
    private const GRADING_LIMIT = 8;

    /** Live classes listed. */
    private const MEETINGS_LIMIT = 6;

    /**
     * Resolve membership against active, accessible course enrolments.
     *
     * @param string $requested Requested workspace key, or empty to pick the first eligible view.
     * @param int $coursepage Zero-based page index for the course list.
     * @param bool $recordvisit Whether to advance the stored last-visit timestamp.
     * @return array
     */
    public static function for_user(string $requested, int $coursepage = 0, bool $recordvisit = true): array {
        global $USER;
        $config = get_config('local_hnddashboard');
        $byview = self::courses_by_view();
        $views = self::views($byview) ?: ['student'];
        if ($requested !== '' && !in_array($requested, $views, true)) {
            throw new \moodle_exception('invalidworkspace', 'local_hnddashboard');
        }
        $view = $requested ?: $views[0];
        $now = \core\di::get(\core\clock::class)->time();
        $zone = \core_date::get_user_timezone_object($USER);
        $period = new period(period::saved(), $now, $view === 'admin' ? \core_date::get_server_timezone_object() : $zone);
        $data = self::page($config, $views, $view, $period, $zone);
        $layout = layout::for_view($view);
        if ($view === 'admin') {
            return $data + self::admin($layout, $period);
        }

        $courses = $byview[$view];
        $data['previewempty'] = $data['preview'] && !$courses;
        $teaching = $view === 'teacher';
        // The overviews of Completion Progress are read with the course list, and teachers can see them without it.
        $overviews = $teaching && $layout->wants('completionprogress');
        if (!empty($config->showcourses) && ($layout->wants('courses') || $overviews)) {
            $tracked = $teaching ? $overviews : !empty($config->showcompletionprogress);
            $data += self::courses($courses, $view, $coursepage, $period, $tracked);
        }
        if ($layout->wants('completionchart')) {
            $data['completionchart'] = role_chart::completions($courses, $period);
        }
        if ($layout->wants('grading')) {
            $data['showgrading'] = true;
            $data['assignments'] = self::grading($courses, $period);
            if (!empty($config->showgradingchart) && ($chart = role_chart::grading($data['assignments']))) {
                $data['gradingchart'] = $chart;
            }
            $data['gradinglist'] = row::split($chart['rows'] ?? $data['assignments'], self::GRADING_VISIBLE);
        }
        $data += self::optional($config, $layout, $courses, $period);
        if (
            $layout->wants('updates') && ($updates = integrations::guard(
                'recent_updates',
                static fn() => recent_updates::card($courses, $view, $period, $config, $recordvisit)
            ))
        ) {
            $data['updates'] = $updates;
        }
        $data = array_merge($data, self::upcoming($config, $layout, $courses, $period, $data['questionnaire'] ?? []));
        $data['extras'] = extras::card($data, $teaching, $layout->apart());
        $data['sections'] = extras::sections($data, $teaching);
        return $data;
    }

    /**
     * Help buttons for the card headings.
     *
     * @param \core\output\core_renderer $output Page renderer.
     * @param string $view Active workspace key.
     * @return array Rendered buttons keyed by card.
     */
    public static function help(\core\output\core_renderer $output, string $view): array {
        $cards = $view === 'admin'
            ? ['signins', 'health']
            : ['actions', 'grading', 'completionchart', 'updates', 'extras'];
        $help = [];
        foreach ($cards as $card) {
            $help[$card] = $output->help_icon($card, 'local_hnddashboard');
        }
        $help['courses'] = $output->help_icon($view === 'teacher' ? 'coursesteaching' : 'courses', 'local_hnddashboard');
        return $help;
    }

    /**
     * Pages this person has: one for the courses they teach, one for those they learn in, and one for site administrators.
     *
     * While the dashboard is switched off, administrators can preview all three.
     *
     * @param array|null $byview Course records under 'teacher' and 'student', or null to read them.
     * @return string[] Page keys, the first one to open first. Empty when the person has no page of their own.
     */
    public static function views(?array $byview = null): array {
        $byview ??= self::courses_by_view();
        $own = array_keys(array_filter($byview));
        if (!is_siteadmin()) {
            return $own;
        }
        return array_merge(['admin'], get_config('local_hnddashboard', 'enabled') ? $own : array_keys($byview));
    }

    /**
     * Sort the person's courses by what they may do in each one.
     *
     * @return array Course records keyed by course ID, under 'teacher' and 'student'.
     */
    private static function courses_by_view(): array {
        global $USER;
        $byview = ['teacher' => [], 'student' => []];
        $courses = enrol_get_my_courses(['enablecompletion', 'showgrades'], 'ul.timeaccess DESC, c.fullname ASC');
        foreach ($courses as $course) {
            $context = \context_course::instance($course->id);
            foreach (['teacher' => 'teach', 'student' => 'learn'] as $view => $capability) {
                if (has_capability('local/hnddashboard:' . $capability, $context, $USER, false)) {
                    $byview[$view][$course->id] = $course;
                }
            }
        }
        return $byview;
    }

    /**
     * Heading, workspace links, period control and colours.
     *
     * @param \stdClass $config Plugin configuration object.
     * @param array $views Workspaces this person can open.
     * @param string $view Active workspace key.
     * @param period $period Chosen period.
     * @param \DateTimeZone $zone The person's time zone.
     * @return array
     */
    private static function page(\stdClass $config, array $views, string $view, period $period, \DateTimeZone $zone): array {
        global $USER;
        $hour = (int)(new \DateTimeImmutable('@' . $period->now))->setTimezone($zone)->format('G');
        $greeting = match (true) {
            $hour < 5 => 'welcome',
            $hour < 12 => 'morning',
            $hour < 17 => 'afternoon',
            default => 'evening',
        };
        $title = get_string('view' . $view, 'local_hnddashboard');
        $appearance = appearance::for_view($config, $view);
        return [
            'view' => $view,
            'title' => $title,
            'heading' => !empty($config->showgreeting) ? get_string($greeting, 'local_hnddashboard', $USER->firstname) : $title,
            'date' => userdate($period->now, get_string('strftimedaydate', 'langconfig')),
            'switch' => count($views) > 1,
            'preview' => empty($config->enabled),
            'views' => array_map(static fn(string $choice): array => [
                'name' => get_string('view' . $choice, 'local_hnddashboard'),
                'url' => self::page_url($choice),
                'selected' => $view === $choice,
            ], $views),
            'formurl' => self::page_url($view),
            'sesskey' => sesskey(),
            'periods' => $period->options(),
            'colourmode' => $appearance['mode'],
            'colourstyle' => $appearance['style'],
        ];
    }

    /**
     * Address of a workspace, or of one page of its course list.
     *
     * @param string $view Workspace key.
     * @param int $coursepage Zero-based page of the course list.
     * @return string
     */
    private static function page_url(string $view, int $coursepage = 0): string {
        $params = array_filter(['view' => $view, 'coursepage' => $coursepage]);
        return (new url('/local/hnddashboard/index.php', $params, $coursepage ? 'hnd-courses' : null))->out(false);
    }

    /**
     * Site administration cards.
     *
     * @param layout $layout Layout of the page.
     * @param period $period Chosen period.
     * @return array
     */
    private static function admin(layout $layout, period $period): array {
        $data = [
            'isadmin' => true,
            'settingsurl' => (new url('/admin/settings.php', ['section' => 'local_hnddashboard']))->out(false),
        ];
        if ($layout->wants('signins')) {
            $data['signins'] = site_activity::summary($period);
        }
        if ($layout->wants('health')) {
            $data['health'] = ['checks' => site_health::checks()];
        }
        if ($layout->wants('integrations')) {
            $data['showintegrations'] = true;
            $data['integrations'] = integrations::inventory();
        }
        return $data;
    }

    /**
     * One page of courses, with the learner's own progress or the learners who opened each course.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $coursepage Requested zero-based page.
     * @param period $period Chosen period.
     * @param bool $progressblocks Whether to read the Completion Progress plugin.
     * @return array
     */
    private static function courses(array $courses, string $view, int $coursepage, period $period, bool $progressblocks): array {
        global $CFG, $USER;
        $teaching = $view === 'teacher';
        $data = ['showcourses' => true, 'teaching' => $teaching, 'courses' => []];
        $lastpage = max(0, (int)ceil(count($courses) / self::COURSES_PER_PAGE) - 1);
        $coursepage = min(max(0, $coursepage), $lastpage);
        if ($coursepage > 0) {
            $data['previouscourses'] = self::page_url($view, $coursepage - 1);
        }
        if ($coursepage < $lastpage) {
            $data['nextcourses'] = self::page_url($view, $coursepage + 1);
        }
        if ($lastpage && !empty($CFG->enablemycourses)) {
            $data['allcoursesurl'] = (new url('/my/courses.php'))->out(false);
        }
        $paged = array_slice($courses, $coursepage * self::COURSES_PER_PAGE, self::COURSES_PER_PAGE, true);
        $next = [];
        if (
            $progressblocks && ($tracked = integrations::guard(
                'block_completion_progress',
                static fn() => completion_progress::summary($paged, $view, $period->now)
            ))
        ) {
            $data['completionprogress'] = $tracked;
            $next = $teaching ? [] : array_column(
                // The first row of each course holds its next activity, and array_column() keeps the last one it meets.
                array_reverse(array_merge($tracked['items'], $tracked['moreitems'])),
                null,
                'courseid'
            );
        }
        $active = $teaching ? learner_activity::counts($paged, $period) : [];
        foreach ($paged as $course) {
            $row = [
                'name' => self::course_name($course),
                'url' => (new url('/course/view.php', ['id' => $course->id]))->out(false),
                'tracked' => false,
                'percent' => 0,
                'progress' => '',
                'tone' => 'accent',
                'nexturl' => '',
                'nextname' => '',
            ];
            if (isset($active[$course->id])) {
                $row['tracked'] = true;
                $row['percent'] = (int)round(100 * $active[$course->id]['active'] / $active[$course->id]['total']);
                $row['progress'] = get_string('learnersactive', 'local_hnddashboard', $active[$course->id]);
            } else if (!$teaching && ($percent = progress::get_course_progress_percentage($course, $USER->id)) !== null) {
                $row['tracked'] = true;
                // Started work never reads as none, and a course with work left never reads 100%.
                $row['percent'] = $percent > 0 && $percent < 100 ? max(1, min(99, (int)round($percent))) : (int)$percent;
                $row['progress'] = match ($row['percent']) {
                    0 => get_string('notstarted', 'local_hnddashboard'),
                    100 => get_string('completed', 'completion'),
                    default => $row['percent'] . '%',
                };
                $row['tone'] = $row['percent'] === 100 ? 'ok' : 'accent';
            }
            if ($row['percent'] < 100 && !empty($next[$course->id]['hasurl'])) {
                $row['nexturl'] = $next[$course->id]['url'];
                $row['nextname'] = $next[$course->id]['name'];
            }
            $data['courses'][] = $row;
        }
        $data['courselist'] = row::split($data['courses'], $coursepage ? self::COURSES_PER_PAGE : self::COURSES_VISIBLE);
        $data['courseswindow'] = $active ? $period->past_label() : '';
        return $data;
    }

    /**
     * Read the optional activities and plugins that are switched on.
     *
     * @param \stdClass $config Plugin configuration object.
     * @param layout $layout Layout of the page.
     * @param array $courses Course records keyed by course ID.
     * @param period $period Chosen period.
     * @return array Data for each source that has something to show.
     */
    private static function optional(\stdClass $config, layout $layout, array $courses, period $period): array {
        global $USER;
        $now = $period->now;
        $view = $layout->view;
        $sources = [
            'attendance' => ['mod_attendance', static fn() => attendance::card($courses, $view, $now, $period->since)],
            'h5p' => ['mod_h5pactivity', static fn() => h5p::summary($courses, $view)],
            'questionnaire' => ['mod_questionnaire', static fn() => questionnaire::summary($courses, $view, $now)],
            'xp' => ['block_xp', static fn() => xp::summary($courses, $view)],
        ];
        if ($view === 'student') {
            $sources['certificates'] = ['mod_customcert', static fn() => certificates::recent($courses, $USER->id, $now)];
        }
        $data = [];
        foreach ($sources as $key => [$component, $read]) {
            // Questionnaires that close soon are also listed under Coming up.
            $listed = $key === 'questionnaire' && $view === 'student'
                && !empty($config->showquestionnaire) && $layout->wants('actions');
            if ($layout->wants($key) || $listed) {
                $result = integrations::guard($component, $read);
                if ($result || $key === 'certificates') {
                    $data[$key] = $result;
                }
            }
        }
        return $data;
    }

    /**
     * The next thing to do, and the list of what follows it.
     *
     * @param \stdClass $config Plugin configuration object.
     * @param layout $layout Layout of the page.
     * @param array $courses Course records keyed by course ID.
     * @param period $period Chosen period.
     * @param array $questionnaire Questionnaire card, if there is one.
     * @return array
     */
    private static function upcoming(
        \stdClass $config,
        layout $layout,
        array $courses,
        period $period,
        array $questionnaire
    ): array {
        $now = $period->now;
        $view = $layout->view;
        $wantspriority = $layout->wants('priority');
        $wantslist = $layout->wants('actions');
        // The next thing to do stays in view for a week, even when the list is set to a single day.
        $until = max($period->until, $now + WEEKSECS);
        $wantactions = $wantspriority || ($wantslist && !empty($config->showactions));
        $actions = $wantactions
            ? integrations::guard('core_calendar', static fn() => deadlines::between($courses, $now, $until))
            : [];
        $meetings = $wantspriority || $wantslist ? self::meetings($config, $courses, $view, $now, $until) : [];
        // Only a learner's next checklist item goes into the other cards.
        $wantschecklist = $layout->wants('checklist') || ($view === 'student' && ($wantspriority || $wantslist));
        $checklist = !empty($config->showchecklist) && $wantschecklist
            ? integrations::guard('mod_checklist', static fn() => checklist::summary($courses, $view, $now, $until))
            : [];
        $checkitem = $checklist['priority'] ?? null;
        $overdue = $wantactions && $view === 'student'
            ? integrations::guard(
                'core_calendar',
                static fn() => deadlines::between($courses, $now - self::OVERDUE_WINDOW, $now - 1, true)
            )
            : [];
        // Overdue work that was given an extension may not be late any more.
        $actions = array_merge($actions, array_filter(
            $overdue,
            static fn(array $row): bool => $row['sorttime'] >= $now && $row['sorttime'] <= $until
        ));
        $overdue = array_filter($overdue, static fn(array $row): bool => $row['sorttime'] < $now);
        usort($actions, static fn(array $a, array $b): int => $a['sorttime'] <=> $b['sorttime']);
        // Each list has a limit. When one is full inside the chosen period, there may be more than it shows.
        $full = static fn(array $times, int $limit): bool => count($times) >= $limit && max($times) <= $period->until;
        $capped = $full(array_column($actions, 'sorttime'), deadlines::LIMIT)
            || $full(array_column($meetings, 'start'), self::MEETINGS_LIMIT);
        $data = [];
        if ($wantspriority) {
            $data['priority'] = self::priority($actions, $meetings, $checkitem, $period);
            if (!$data['priority']) {
                unset($data['priority']);
            }
        }
        if (!empty($checklist['card'])) {
            $data['checklist'] = $checklist['card'];
        }
        $data['actions'] = $actions;
        if ($meetings) {
            $data['meetings'] = $meetings;
        }
        $showlist = !empty($config->showactions);
        if (!$wantslist || (!$showlist && !$meetings)) {
            return $data;
        }
        $agenda = agenda::card(
            $showlist ? array_merge($overdue, $actions) : [],
            $meetings,
            $showlist ? $checkitem : null,
            $showlist && $view === 'student' ? ($questionnaire['items'] ?? []) : [],
            $period
        );
        if ($agenda['rows'] || empty($data['priority'])) {
            $agenda['calendarurl'] = $capped ? (new url('/calendar/view.php', ['view' => 'upcoming']))->out(false) : '';
            $data['agenda'] = $agenda;
        }
        return $data;
    }

    /**
     * Zoom and BigBlueButton classes in one list, with the matching register for teachers.
     *
     * @param \stdClass $config Plugin configuration object.
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $now Current Unix timestamp.
     * @param int $until Latest start time.
     * @return array
     */
    private static function meetings(\stdClass $config, array $courses, string $view, int $now, int $until): array {
        $zoom = !empty($config->showzoom)
            ? integrations::guard('mod_zoom', static fn() => zoom::meetings($courses, $view, $now, false, $until))
            : [];
        $bigbluebutton = !empty($config->showbigbluebutton)
            ? integrations::guard('mod_bigbluebuttonbn', static fn() => bigbluebutton::meetings($courses, $now, $until))
            : [];
        $meetings = array_merge($zoom, $bigbluebutton);
        $order = static fn(array $row): array => [empty($row['live']) ? 1 : 0, $row['start'], $row['providerrank'], $row['id']];
        usort($meetings, static fn(array $a, array $b): int => $order($a) <=> $order($b));
        $meetings = array_slice($meetings, 0, self::MEETINGS_LIMIT);
        if ($view !== 'teacher' || empty($config->showattendance)) {
            return $meetings;
        }
        return array_map(static fn(array $row): array => $row + (integrations::guard(
            'mod_attendance',
            static fn() => attendance::matching_register($courses[$row['courseid']], $row['start'], $row['end']),
            null
        ) ?? []), $meetings);
    }

    /**
     * Choose what to put first, and take it out of the list it came from.
     *
     * @param array $actions Calendar actions in date order.
     * @param array $meetings Live and scheduled classes, live ones first.
     * @param array|null $checkitem Next checklist item. Cleared when it is chosen.
     * @param period $period Chosen period.
     * @return array
     */
    private static function priority(array &$actions, array &$meetings, ?array &$checkitem, period $period): array {
        $candidates = [];
        if ($meetings) {
            $candidates[] = [empty($meetings[0]['live']) ? 1 : 0, $meetings[0]['start'], 0, 'meeting'];
        }
        if ($checkitem && $checkitem['due'] >= $period->today()) {
            // The item is due by the end of its day.
            $candidates[] = [1, $checkitem['due'] + DAYSECS - 1, 1, 'checklist'];
        }
        if ($actions) {
            $candidates[] = [1, $actions[0]['sorttime'], 2, 'action'];
        }
        sort($candidates);
        $choice = $candidates[0][3] ?? ($checkitem ? 'checklist' : '');
        if ($choice === 'meeting') {
            $top = array_shift($meetings);
            return $top + agenda::label($top, $top['start'], $period) + [
                'eyebrow' => get_string('nextliveclass', 'local_hnddashboard'),
                'cta' => get_string('openclass', 'local_hnddashboard'),
                'meta' => $top['time'] . ' · ' . $top['source'] . ' · ' . $top['course'],
                'iszoom' => $top['provider'] === 'zoom',
                'isbbb' => $top['provider'] === 'bigbluebutton',
            ];
        }
        if ($choice === 'checklist') {
            $top = $checkitem;
            $checkitem = null;
            return ($top['due'] > 0 ? agenda::when($top['due'], $period, true) : []) + [
                'eyebrow' => get_string('nextchecklistitem', 'local_hnddashboard'),
                'name' => $top['name'],
                'meta' => $top['meta'],
                'cta' => get_string('openchecklist', 'local_hnddashboard'),
                'url' => $top['url'],
                'ischecklist' => true,
            ];
        }
        if ($choice === 'action') {
            $top = array_shift($actions);
            return $top + agenda::when($top['sorttime'], $period) + [
                'eyebrow' => get_string('nextaction', 'local_hnddashboard'),
                'cta' => get_string('openactivity', 'local_hnddashboard'),
                'meta' => $top['time'] . ' · ' . $top['course'],
            ];
        }
        return [];
    }

    /**
     * Format a timestamp, omitting weekday and year when within seven days of $now.
     *
     * @param int $timestamp Unix timestamp to format.
     * @param int $now Current Unix timestamp.
     * @param bool $withtime True to include time of day, false for date only.
     * @return string
     */
    public static function format_date(int $timestamp, int $now, bool $withtime = true): string {
        $withinweek = abs($timestamp - $now) <= WEEKSECS;
        if ($withtime) {
            return userdate($timestamp, $withinweek ? get_string('strftimerecent', 'langconfig') : '');
        }
        $key = $withinweek ? 'strftimedateshort' : 'strftimedate';
        return userdate($timestamp, get_string($key, 'langconfig'));
    }

    /**
     * Plain text, for an escaped Mustache field.
     *
     * @param \stdClass $course Course record.
     * @return string
     */
    private static function course_name(\stdClass $course): string {
        $context = \context_course::instance($course->id);
        return html_to_text(format_string($course->fullname, true, ['context' => $context]), 0, false);
    }

    /**
     * The longest queues of work to grade in eight recent courses, with the number that each teacher can grade.
     *
     * @param array $courses Teacher course records keyed by course ID.
     * @param period $period Chosen period.
     * @return array
     */
    private static function grading(array $courses, period $period): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $courses = array_slice($courses, 0, 8, true);
        $waiting = self::grading_candidates(array_keys($courses));
        $queue = [];
        foreach ($courses as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('assign') as $cm) {
                if (isset($waiting[$cm->instance]) && $cm->uservisible && has_capability('mod/assign:grade', $cm->context)) {
                    $queue[] = [$waiting[$cm->instance], $cm, $course];
                }
            }
        }
        // The exact count takes several queries, so start where it can be highest and stop when no other can be higher.
        usort($queue, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        $rows = [];
        $counts = [];
        foreach ($queue as [$most, $cm, $course]) {
            rsort($counts);
            if (isset($counts[self::GRADING_LIMIT - 1]) && $counts[self::GRADING_LIMIT - 1] >= $most) {
                break;
            }
            $count = self::grading_count($cm, $course);
            if ($count === 0) {
                continue;
            }
            if ($count !== null) {
                $counts[] = $count;
            }
            $rows[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => self::course_name($course),
                'status' => $count !== null
                    ? get_string('awaitinggrading', 'local_hnddashboard', $count)
                    : get_string('opengrading', 'local_hnddashboard'),
                'cmid' => (int)$cm->id,
                'count' => $count,
                'url' => (new url('/mod/assign/view.php', ['id' => $cm->id, 'action' => 'grading']))->out(false),
            ];
        }
        // Assignments without a count come last.
        usort($rows, static fn(array $a, array $b): int => ($b['count'] ?? 0) <=> ($a['count'] ?? 0));
        $rows = array_slice($rows, 0, self::GRADING_LIMIT);
        $cmids = array_column($rows, 'cmid');
        $new = $rows
            ? integrations::guard('mod_assign', static fn() => recent_updates::new_submissions($courses, $period, $cmids))
            : [];
        foreach ($rows as &$row) {
            $row['newlabel'] = isset($new[$row['cmid']])
                ? get_string('newcount', 'local_hnddashboard', $new[$row['cmid']])
                : '';
        }
        unset($row);
        return $rows;
    }

    /**
     * Ask the assignment how many submissions this teacher can grade.
     *
     * With marking allocation, a marker's own learners count. Someone who allocates the markers sees all the work, so
     * they get a link to the list for as long as something waits.
     *
     * @param \cm_info $cm Assignment course module info.
     * @param \stdClass $course Course record.
     * @return int|null The number, or null when Moodle has no count that fits this teacher.
     */
    private static function grading_count(\cm_info $cm, \stdClass $course): ?int {
        $groups = [];
        if (
            (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS &&
                !has_capability('moodle/site:accessallgroups', $cm->context)
        ) {
            $groups = array_keys(groups_get_activity_allowed_groups($cm));
            if (!$groups) {
                return 0;
            }
        }
        $assign = new \assign($cm->context, $cm, $course);
        $instance = $assign->get_instance();
        if (!empty($instance->markingallocation)) {
            $manages = has_capability('mod/assign:manageallocations', $cm->context);
            $count = self::allocated_count($assign, $groups, !$manages);
            // The work of a team, or of several markers, is not finished one learner at a time.
            $uncounted = $manages || !empty($instance->teamsubmission) || recent_updates::several_markers($instance);
            return $count && $uncounted ? null : $count;
        }
        if (method_exists($assign, 'count_submissions_need_grading_with_groups')) {
            return $assign->count_submissions_need_grading_with_groups($groups);
        }
        if (count($groups) <= 1 && empty($instance->teamsubmission)) {
            return (int)$assign->count_submissions_need_grading($groups[0] ?? 0);
        }
        // Before that method existed, Moodle reported zero for every team assignment.
        return null;
    }

    /**
     * Count the submissions that wait for a grade in an assignment with marking allocation.
     *
     * Moodle's own count takes an empty grade that is newer than the submission for a finished one. Allocating a marker
     * and saving one of several marks both leave such a grade, so an empty grade waits here until the workflow is over.
     *
     * @param \assign $assign Assignment with marking allocation.
     * @param int[] $groups Groups the teacher can see, or empty for everyone.
     * @param bool $own Whether to count only the learners of this marker, without the work they have marked.
     * @return int
     */
    private static function allocated_count(\assign $assign, array $groups, bool $own): int {
        global $DB, $USER;
        $instance = $assign->get_instance();
        [$enrolled, $params] = get_enrolled_sql($assign->get_context(), '', $groups, true);
        $params += [
            'aid' => $instance->id,
            'submitted' => ASSIGN_SUBMISSION_STATUS_SUBMITTED,
            'ready' => ASSIGN_MARKING_WORKFLOW_STATE_READYFORRELEASE,
            'released' => ASSIGN_MARKING_WORKFLOW_STATE_RELEASED,
        ];
        $allocation = '';
        $unmarked = '';
        if ($own) {
            [$allocation, $markerparams] = recent_updates::allocation_join((int)$USER->id);
            [$unmarked, $markparams] = recent_updates::unmarked_condition($assign, (int)$USER->id);
            $params += $markerparams + $markparams;
        }
        // Without a grade to give, feedback finishes the work, and that names the person who gave it.
        $empty = (int)$instance->grade === 0 ? 'g.grader < 0' : 'g.grade < 0';
        return $DB->count_records_sql(
            "SELECT COUNT(DISTINCT s.userid)
               FROM {assign_submission} s
               JOIN ($enrolled) e ON e.id = s.userid
               $allocation
          LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                    AND g.userid = s.userid
                    AND g.attemptnumber = s.attemptnumber
          LEFT JOIN {assign_user_flags} wf ON wf.assignment = s.assignment AND wf.userid = s.userid
              WHERE s.assignment = :aid AND s.latest = 1 AND s.status = :submitted
                    AND (g.id IS NULL OR g.grade IS NULL OR s.timemodified >= g.timemodified
                         OR ($empty AND COALESCE(wf.workflowstate, 'none') NOT IN (:ready, :released)))
                    $unmarked",
            $params
        );
    }

    /**
     * Assignments that may have work to grade, with the most that can be waiting in each.
     *
     * This matches the assignment module's own rule without its enrolment and group limits, so the exact count is
     * never higher. Team work is counted by team and marking allocation depends on the marker, so those have no limit.
     *
     * @param int[] $courseids Course IDs.
     * @return int[] Highest possible counts keyed by assignment ID.
     */
    private static function grading_candidates(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$coursein, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'grdc');
        $params += ['submitted' => ASSIGN_SUBMISSION_STATUS_SUBMITTED, 'notset' => ASSIGN_GRADE_NOT_SET];
        $records = $DB->get_records_sql(
            "SELECT a.id, a.markingallocation, a.teamsubmission, (
                    SELECT COUNT(1)
                      FROM {assign_submission} s
                 LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                           AND g.userid = s.userid
                           AND g.attemptnumber = s.attemptnumber
                     WHERE s.assignment = a.id
                           AND s.userid > 0
                           AND s.latest = 1
                           AND s.status = :submitted
                           AND (g.id IS NULL OR g.grade IS NULL OR g.grade = :notset OR s.timemodified >= g.timemodified)
                    ) AS waiting
               FROM {assign} a
              WHERE a.course $coursein",
            $params
        );
        $most = [];
        foreach ($records as $record) {
            if ($record->waiting) {
                $most[$record->id] = $record->markingallocation || $record->teamsubmission ? PHP_INT_MAX : (int)$record->waiting;
            }
        }
        return $most;
    }
}
