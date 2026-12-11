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
 * How many learners opened each course.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Compares the learners a teacher may see with the last time each of them opened the course.
 */
final class learner_activity {
    /**
     * Count the learners who opened each course during the period.
     *
     * @param array $courses Teacher course records keyed by course ID.
     * @param period $period Chosen period.
     * @return array Counts keyed by course ID. Courses without visible learners are left out.
     */
    public static function counts(array $courses, period $period): array {
        global $CFG, $DB, $USER;
        $hidden = array_map('trim', explode(',', (string)($CFG->hiddenuserfields ?? '')));
        $counts = [];
        foreach ($courses as $course) {
            $context = \context_course::instance($course->id);
            if (
                !has_capability('moodle/course:viewparticipants', $context)
                    || (in_array('lastaccess', $hidden, true) && !has_capability('moodle/course:viewhiddenuserfields', $context))
            ) {
                continue;
            }
            $groups = 0;
            if (
                (int)groups_get_course_groupmode($course) === SEPARATEGROUPS
                    && !has_capability('moodle/site:accessallgroups', $context)
            ) {
                $groups = array_keys(groups_get_all_groups($course->id, $USER->id, 0, 'g.id'));
                if (!$groups) {
                    continue;
                }
            }
            $join = get_enrolled_with_capabilities_join($context, '', 'local/hnddashboard:learn', $groups, true);
            if ($join->cannotmatchanyrows) {
                continue;
            }
            $row = $DB->get_record_sql(
                "SELECT COUNT(DISTINCT u.id) AS total,
                        COUNT(DISTINCT CASE WHEN la.timeaccess >= :since THEN u.id ELSE NULL END) AS active
                   FROM {user} u
                   {$join->joins}
              LEFT JOIN {user_lastaccess} la ON la.userid = u.id AND la.courseid = :course
                  WHERE {$join->wheres}",
                $join->params + ['since' => $period->since, 'course' => $course->id]
            );
            $total = (int)($row->total ?? 0);
            if ($total > 0) {
                $counts[(int)$course->id] = ['active' => (int)$row->active, 'total' => $total];
            }
        }
        return $counts;
    }
}
