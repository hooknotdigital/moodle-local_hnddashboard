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
 * Read-only adapter for core Moodle H5P activities (mod_h5pactivity).
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use mod_h5pactivity\local\manager;

/**
 * Read permitted H5P attempt summaries, released grades and teacher review metrics.
 */
final class h5p {
    /** Minimum tested core mod_h5pactivity build (Moodle 4.5 LTS). */
    public const VERSION = 2024100700;

    /** Latest tested core mod_h5pactivity build (Moodle 5.3.1). */
    public const TESTED_VERSION = 2026100500;

    /** Maximum activities surfaced in one dashboard card. */
    private const CARD_LIMIT = 5;

    /**
     * Declare provider build, schema, and API dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::TESTED_VERSION,
            'tables' => [
                'h5pactivity' => ['id', 'course', 'name', 'grade', 'enabletracking', 'grademethod', 'reviewmode'],
                'h5pactivity_attempts' => ['id', 'h5pactivityid', 'userid', 'attempt', 'completion'],
            ],
            'classes' => [
                manager::class => ['can_view_own_attempts', 'can_submit', 'is_tracking_enabled'],
            ],
        ];
    }

    /**
     * Check core H5P activity availability, enabled state, and required schema/API.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_h5pactivity', self::VERSION);
    }

    /**
     * Return learner or teacher H5P card context across eight recently accessed courses.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @return array
     */
    public static function summary(array $courses, string $view): array {
        global $DB;
        if (!$courses || !self::configured()) {
            return [];
        }
        $capability = $view === 'teacher' ? 'mod/h5pactivity:reviewattempts' : 'mod/h5pactivity:view';
        $modules = [];
        foreach (array_slice($courses, 0, 8, true) as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('h5pactivity') as $cm) {
                if ($cm->visible && $cm->uservisible && has_capability($capability, $cm->context)) {
                    $modules[(int)$cm->instance] = [$course, $cm];
                }
            }
        }
        if (!$modules) {
            return [];
        }
        $records = $DB->get_records_list(
            'h5pactivity',
            'id',
            array_keys($modules),
            '',
            'id, course, name, grade, enabletracking, grademethod, reviewmode'
        );
        if (!$records) {
            return [];
        }
        $items = $view === 'teacher'
            ? self::teacher_summary($modules, $records)
            : self::student_summary($modules, $records);
        if (!$items) {
            return [];
        }
        $sliced = array_slice($items, 0, self::CARD_LIMIT);
        return [
            'title' => get_string($view === 'teacher' ? 'h5pattempts' : 'myh5p', 'local_hnddashboard'),
            'items' => $sliced,
            'more' => count($items) > self::CARD_LIMIT,
        ];
    }

    /**
     * Build learner rows showing only permitted tracked attempts or non-hidden released grades.
     *
     * @param array $modules Visible course modules keyed by instance ID.
     * @param array $records H5P activity records keyed by instance ID.
     * @return array
     */
    private static function student_summary(array $modules, array $records): array {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/gradelib.php');
        [$in, $params] = $DB->get_in_or_equal(array_keys($records), SQL_PARAMS_NAMED, 'h5pa');
        $params['userid'] = (int)$USER->id;
        $attemptrows = $DB->get_records_select(
            'h5pactivity_attempts',
            "userid = :userid AND h5pactivityid $in",
            $params,
            'attempt ASC, id ASC',
            'id, h5pactivityid, attempt, completion'
        );
        $byactivity = [];
        foreach ($attemptrows as $row) {
            $aid = (int)$row->h5pactivityid;
            $byactivity[$aid] ??= ['total' => 0, 'completed' => 0];
            $byactivity[$aid]['total']++;
            if ((int)$row->completion === 1) {
                $byactivity[$aid]['completed']++;
            }
        }

        $hidden = self::in_hidden_categories($records);
        $items = [];
        foreach ($modules as $id => [$course, $cm]) {
            if (empty($records[$id])) {
                continue;
            }
            $record = $records[$id];
            $manager = new manager($cm, $record);
            $canreview = $manager->can_view_own_attempts();
            $released = isset($hidden[$id]) ? null : self::released_grade($course, $record, (int)$USER->id);
            if (!$canreview && $released === null) {
                continue;
            }
            $counts = $byactivity[$id] ?? ['total' => 0, 'completed' => 0];
            $coursename = self::course_name($course);
            $subdetail = '';
            $urlpath = '/mod/h5pactivity/view.php';
            $urlparams = ['id' => $cm->id];
            if ($released !== null) {
                $status = get_string('h5pgrade', 'local_hnddashboard', $released);
                if ($canreview && $counts['completed'] > 0) {
                    $subdetail = self::attempt_phrase('h5pcompletedattempt', 'h5pcompletedattempts', $counts['completed']);
                    $urlpath = '/mod/h5pactivity/report.php';
                    $urlparams = ['a' => $record->id, 'userid' => $USER->id];
                }
            } else if ($counts['completed'] > 0) {
                $status = self::attempt_phrase('h5pcompletedattempt', 'h5pcompletedattempts', $counts['completed']);
                $urlpath = '/mod/h5pactivity/report.php';
                $urlparams = ['a' => $record->id, 'userid' => $USER->id];
            } else if ($counts['total'] > 0) {
                $status = self::attempt_phrase('h5pinprogressattempt', 'h5pinprogressattempts', $counts['total']);
            } else if ($manager->can_submit()) {
                $status = get_string('h5pnotattempted', 'local_hnddashboard');
            } else {
                continue;
            }
            $items[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => $coursename,
                'subdetail' => $subdetail,
                'status' => $status,
                'completedattempts' => $canreview ? $counts['completed'] : 0,
                'totalattempts' => $canreview ? $counts['total'] : 0,
                'releasedgrade' => $released,
                'url' => (new \core\url($urlpath, $urlparams))->out(false),
            ];
            // One more than the card lists is enough to know that there are more.
            if (count($items) > self::CARD_LIMIT) {
                break;
            }
        }
        return $items;
    }

    /**
     * Build teacher rows keeping completed attempts and unique participating learners distinct.
     *
     * @param array $modules Visible course modules keyed by instance ID.
     * @param array $records H5P activity records keyed by instance ID.
     * @return array
     */
    private static function teacher_summary(array $modules, array $records): array {
        global $DB;
        $items = [];
        foreach ($modules as $id => [$course, $cm]) {
            if (empty($records[$id])) {
                continue;
            }
            $record = $records[$id];
            $manager = new manager($cm, $record);
            if (!$manager->is_tracking_enabled()) {
                continue;
            }
            $learnerids = self::eligible_learner_ids($cm);
            if ($learnerids === null) {
                continue;
            }
            $eligible = count($learnerids);
            $completedattempts = 0;
            $uniquelearners = 0;
            if ($learnerids) {
                $attempts = array_intersect_key($DB->get_records_sql_menu(
                    "SELECT userid, COUNT(id)
                       FROM {h5pactivity_attempts}
                      WHERE h5pactivityid = :aid AND completion = 1
                   GROUP BY userid",
                    ['aid' => $record->id]
                ), array_flip($learnerids));
                $completedattempts = (int)array_sum($attempts);
                $uniquelearners = count($attempts);
            }
            $coursename = self::course_name($course);
            $attemptslabel = self::attempt_phrase('h5pcompletedattempt', 'h5pcompletedattempts', $completedattempts);
            $learnerslabel = get_string(
                $eligible === 1 ? 'h5plearnerunique' : 'h5plearnersunique',
                'local_hnddashboard',
                ['learners' => $uniquelearners, 'eligible' => $eligible]
            );
            $items[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => $coursename,
                'subdetail' => $attemptslabel,
                'status' => $learnerslabel,
                'completedattempts' => $completedattempts,
                'uniquelearners' => $uniquelearners,
                'eligiblelearners' => $eligible,
                'url' => (new \core\url('/mod/h5pactivity/report.php', ['id' => $cm->id]))->out(false),
            ];
            // One more than the card lists is enough to know that there are more.
            if (count($items) > self::CARD_LIMIT) {
                break;
            }
        }
        return $items;
    }

    /**
     * Find the activities whose grade is in a hidden category of the gradebook.
     *
     * @param array $records H5P activity records keyed by instance ID.
     * @return array True for each of them, keyed by instance ID.
     */
    private static function in_hidden_categories(array $records): array {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $categories = recent_updates::hidden_categories(array_unique(array_column($records, 'course')), $now);
        if (!$categories) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($records), SQL_PARAMS_NAMED, 'h5pg');
        $paths = $DB->get_records_sql_menu(
            "SELECT gi.iteminstance, gc.path
               FROM {grade_items} gi
               JOIN {grade_categories} gc ON gc.id = gi.categoryid
              WHERE gi.itemtype = 'mod' AND gi.itemmodule = 'h5pactivity' AND gi.itemnumber = 0 AND gi.iteminstance $in",
            $params
        );
        return array_filter(array_map(static fn($path): bool => recent_updates::in_category((string)$path, $categories), $paths));
    }

    /**
     * Return visible non-hidden gradebook text for a learner, or null if absent or hidden.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $record H5P activity record.
     * @param int $userid Learner user ID.
     * @return string|null
     */
    private static function released_grade(\stdClass $course, \stdClass $record, int $userid): ?string {
        global $DB;
        $coursecontext = \context_course::instance($course->id);
        $showgrades = property_exists($course, 'showgrades')
            ? !empty($course->showgrades)
            : (bool)$DB->get_field('course', 'showgrades', ['id' => $course->id]);
        if (!$showgrades || !has_capability('moodle/grade:view', $coursecontext)) {
            return null;
        }
        $grading = grade_get_grades($course->id, 'mod', 'h5pactivity', $record->id, $userid);
        $gradeitem = $grading->items[0] ?? null;
        $grade = $gradeitem?->grades[$userid] ?? null;
        if (
            !$gradeitem || !$grade || !empty($gradeitem->hidden) || !empty($grade->hidden) ||
                $grade->grade === null || $grade->grade === false
        ) {
            return null;
        }
        $formatted = trim(html_to_text((string)$grade->str_long_grade, 0, false));
        return ($formatted === '' || $formatted === '-') ? null : $formatted;
    }

    /**
     * Return active submitter user IDs within the teacher's group scope, or null when no group matches.
     *
     * @param \cm_info $cm H5P course module info.
     * @return array|null
     */
    private static function eligible_learner_ids(\cm_info $cm): ?array {
        global $DB;
        $groupids = 0;
        if (
            (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS &&
                !has_capability('moodle/site:accessallgroups', $cm->context)
        ) {
            $groups = groups_get_activity_allowed_groups($cm);
            if (!$groups) {
                return null;
            }
            $groupids = array_keys($groups);
        }
        $join = get_enrolled_with_capabilities_join($cm->context, '', 'mod/h5pactivity:view', $groupids, true);
        if ($join->cannotmatchanyrows) {
            return [];
        }
        $users = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT u.id FROM {user} u {$join->joins} WHERE {$join->wheres}",
            $join->params
        ));
        if (!$users) {
            return [];
        }
        $reviewers = get_enrolled_users($cm->context, 'mod/h5pactivity:reviewattempts', 0, 'u.id', null, 0, 0, true);
        return array_values(array_diff($users, array_map('intval', array_keys($reviewers))));
    }

    /**
     * Singular/plural attempt label.
     *
     * @param string $singular Language string key for a single attempt.
     * @param string $plural Language string key for multiple attempts.
     * @param int $count Attempt count.
     * @return string
     */
    private static function attempt_phrase(string $singular, string $plural, int $count): string {
        return get_string($count === 1 ? $singular : $plural, 'local_hnddashboard', $count);
    }

    /**
     * Plain text course name.
     *
     * @param \stdClass $course Course record.
     * @return string
     */
    private static function course_name(\stdClass $course): string {
        return html_to_text(format_string($course->fullname, true, [
            'context' => \context_course::instance($course->id),
        ]), 0, false);
    }
}
