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
 * Read-only adapter for the optional Attendance activity.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Read recent sessions within the signed-in user's workspace and group memberships.
 */
final class attendance {
    /** Minimum supported mod_attendance build (Moodle 4.5 release 2024082405). */
    public const VERSION = 2024082405;

    /** Tested mod_attendance build in the Moodle 5.3 lab (2026111201). */
    public const TESTED_VERSION = 2026111201;

    /** Sessions listed. */
    private const CARD_LIMIT = 5;

    /** Most sessions counted in one register. */
    private const REGISTER_LIMIT = 100;

    /**
     * Declare provider build and schema dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::TESTED_VERSION,
            'tables' => [
                'attendance_sessions' => [
                    'id', 'attendanceid', 'groupid', 'sessdate', 'duration',
                    'lasttaken', 'description', 'descriptionformat',
                ],
                'attendance_log' => ['sessionid', 'studentid', 'statusid'],
                'attendance_statuses' => ['id', 'attendanceid', 'description', 'visible', 'deleted'],
            ],
            'classes' => [],
        ];
    }

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_attendance', self::VERSION);
    }

    /**
     * Return an empty context when an integration offers no applicable data.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $now Current Unix timestamp.
     * @param int|null $since Earliest session to include, or null for the past seven days.
     * @return array
     */
    public static function card(array $courses, string $view, int $now, ?int $since = null): array {
        global $USER;
        if (!$courses || !self::configured()) {
            return [];
        }
        $teaching = $view === 'teacher';
        $capability = $teaching ? 'mod/attendance:takeattendances' : 'mod/attendance:view';
        // A register that still has to be taken stays on the list for a week, however short the chosen period is.
        $since = $teaching ? min($since ?? $now, $now - WEEKSECS) : $since ?? $now - WEEKSECS;
        $sessions = [];
        $registers = 0;
        foreach (array_slice($courses, 0, 8, true) as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('attendance') as $cm) {
                if (
                    !$cm->visible || !$cm->uservisible || !has_capability($capability, $cm->context) ||
                        (!$teaching && !has_capability('mod/attendance:canbelisted', $cm->context))
                ) {
                    continue;
                }
                foreach (self::sessions($cm, $course, $USER->id, $now, $teaching, $since) as $session) {
                    $sessions[] = [(int)$session->sessdate, (int)$session->id, $session, $cm];
                }
                if (++$registers === 8) {
                    break 2;
                }
            }
        }
        if (!$sessions) {
            return [];
        }
        usort($sessions, static fn(array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        return [
            'title' => get_string($teaching ? 'attendancetotake' : 'myattendance', 'local_hnddashboard'),
            'sessions' => array_map(
                static fn(array $entry): array => self::row($entry[2], $entry[3], $now, $teaching),
                array_slice($sessions, 0, self::CARD_LIMIT)
            ),
            'total' => count($sessions),
        ];
    }

    /**
     * Describe one session.
     *
     * @param \stdClass $session Session record, with the learner's own mark on the learning page.
     * @param \cm_info $cm Attendance course module info.
     * @param int $now Current Unix timestamp.
     * @param bool $teaching True when building teacher take-attendance rows.
     * @return array
     */
    private static function row(\stdClass $session, \cm_info $cm, int $now, bool $teaching): array {
        global $USER;
        $name = trim(html_to_text(format_text(
            $session->description,
            $session->descriptionformat,
            ['context' => $cm->context, 'filter' => false]
        ), 0, false));
        $activityname = html_to_text($cm->get_formatted_name(), 0, false);
        if ($teaching) {
            $status = get_string('attendancepending', 'local_hnddashboard');
            $url = new \core\url('/mod/attendance/take.php', [
                'id' => $cm->id, 'sessionid' => $session->id, 'grouptype' => $session->groupid,
            ]);
        } else {
            $status = $session->label === null ? get_string(
                $session->statusid ? 'attendancerecorded' : 'attendanceunmarked',
                'local_hnddashboard'
            ) : html_to_text(format_string($session->label, true, ['context' => $cm->context]), 0, false);
            $url = new \core\url('/mod/attendance/view.php', ['id' => $cm->id, 'studentid' => $USER->id]);
        }
        return [
            'name' => $name !== '' ? shorten_text($name, 100) : $activityname,
            'activity' => $activityname,
            'date' => dashboard::format_date((int)$session->sessdate, $now),
            'status' => $status,
            'url' => $url->out(false),
        ];
    }

    /**
     * Read only the allowed group's sessions and the current learner's status.
     *
     * @param \cm_info $cm Attendance course module info.
     * @param \stdClass $course Course record.
     * @param int $userid User ID.
     * @param int $now Current Unix timestamp.
     * @param bool $teaching True when building teacher take-attendance rows.
     * @param int $since Earliest session to include.
     * @return array
     */
    private static function sessions(
        \cm_info $cm,
        \stdClass $course,
        int $userid,
        int $now,
        bool $teaching,
        int $since
    ): array {
        global $DB;
        $params = ['aid' => $cm->instance, 'since' => max((int)$course->startdate, $since), 'until' => $now];
        $where = 's.attendanceid = :aid AND s.sessdate BETWEEN :since AND :until';
        if (!$teaching || !has_capability('moodle/site:accessallgroups', $cm->context)) {
            $groups = array_keys(groups_get_all_groups($course->id, $userid, $cm->groupingid, 'g.id'));
            if (!$teaching || (int)groups_get_activity_groupmode($cm) !== SEPARATEGROUPS) {
                $groups[] = 0;
            }
            if (!$groups) {
                return [];
            }
            [$allowed, $gparams] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'attgroup');
            $where .= " AND s.groupid $allowed";
            $params += $gparams;
        }
        $joins = '';
        $extra = '';
        if ($teaching) {
            $where .= ' AND COALESCE(s.lasttaken, 0) = 0';
        } else {
            $extra = ', l.statusid, st.description AS label';
            $joins = 'LEFT JOIN {attendance_log} l ON l.sessionid = s.id AND l.studentid = :learner
                      LEFT JOIN {attendance_statuses} st ON st.id = l.statusid AND st.attendanceid = s.attendanceid
                            AND st.visible = 1 AND st.deleted = 0';
            $where .= ' AND EXISTS (SELECT 1 FROM {enrol} e JOIN {user_enrolments} ue ON ue.enrolid = e.id
                                     WHERE ue.userid = :member AND e.courseid = :course AND e.status = 0 AND ue.status = 0
                                       AND ue.timestart <= :active AND ue.timestart <= s.sessdate + s.duration
                                       AND (ue.timeend = 0 OR ue.timeend > :ending))';
            $params += ['learner' => $userid, 'member' => $userid, 'course' => $course->id, 'active' => $now, 'ending' => $now];
        }
        return $DB->get_records_sql("SELECT s.id, s.groupid, s.sessdate, s.description, s.descriptionformat $extra
                                       FROM {attendance_sessions} s $joins WHERE $where
                                   ORDER BY s.sessdate DESC, s.id DESC", $params, 0, self::REGISTER_LIMIT);
    }

    /**
     * Return an unambiguous Attendance register shortcut matching a live-class window.
     *
     * @param \stdClass $course Course record.
     * @param int $start Meeting start timestamp.
     * @param int $end Meeting end timestamp.
     * @return array|null
     */
    public static function matching_register(\stdClass $course, int $start, int $end): ?array {
        global $DB, $USER;
        if (!self::configured()) {
            return null;
        }
        $window = 15 * MINSECS;
        $from = $start - $window;
        $to = max($start + $window, $end);
        $match = null;
        foreach (get_fast_modinfo($course)->get_instances_of('attendance') as $cm) {
            if (!$cm->visible || !$cm->uservisible || !has_capability('mod/attendance:takeattendances', $cm->context)) {
                continue;
            }
            $params = ['aid' => $cm->instance, 'from' => $from, 'to' => $to];
            $where = 'attendanceid = :aid AND sessdate BETWEEN :from AND :to';
            if (!has_capability('moodle/site:accessallgroups', $cm->context)) {
                $groups = array_keys(groups_get_all_groups($course->id, $USER->id, $cm->groupingid, 'g.id'));
                if ((int)groups_get_activity_groupmode($cm) !== SEPARATEGROUPS) {
                    $groups[] = 0;
                }
                if (!$groups) {
                    continue;
                }
                [$allowed, $gparams] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'regattgroup');
                $where .= " AND groupid $allowed";
                $params += $gparams;
            }
            $sessions = $DB->get_records_select(
                'attendance_sessions',
                $where,
                $params,
                'sessdate ASC, id ASC',
                'id, groupid, lasttaken',
                0,
                2
            );
            foreach ($sessions as $session) {
                if ($match !== null) {
                    return null;
                }
                $match = [$cm->id, $session];
            }
        }
        if ($match === null) {
            return null;
        }
        [$cmid, $session] = $match;
        return [
            'registerurl' => (new \core\url('/mod/attendance/take.php', [
                'id' => $cmid, 'sessionid' => $session->id, 'grouptype' => $session->groupid,
            ]))->out(false),
            'registerlabel' => get_string(empty($session->lasttaken) ? 'takeattendance' : 'openregister', 'local_hnddashboard'),
        ];
    }
}
