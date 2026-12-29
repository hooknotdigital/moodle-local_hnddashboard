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
 * Aggregate recorded site logins without retaining personal events.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Sign-in figures for site administrators.
 */
final class site_activity {
    /**
     * Count the people who signed in, for the whole period and for each day of it.
     *
     * @param period $period Chosen period, in the server's time zone.
     * @return array
     */
    public static function summary(period $period): array {
        require_admin();
        $zone = $period->zone;
        $result = ['timezone' => $zone->getName(), 'window' => $period->past_label()];
        $reader = get_log_manager()->get_readers(\core\log\sql_internal_table_reader::class)['logstore_standard'] ?? null;
        if (!$reader) {
            return $result;
        }
        // The figures read every log entry of the period, so they are kept for a few minutes.
        $cache = \cache::make('local_hnddashboard', 'signins');
        $key = "{$period->since}_{$period->days}_" . sha1($zone->getName());
        $figures = $cache->get($key);
        if ($figures === false) {
            $figures = self::figures($reader->get_internal_log_table_name(), $period);
            $cache->set($key, $figures);
        }
        ['counts' => $counts, 'covered' => $coverage] = $figures;
        $result['available'] = true;
        $totals = $counts[-1] ?? null;
        $result['totals'] = [
            'count' => (int)($totals->total ?? 0),
            'students' => (int)($totals->students ?? 0),
            'teachers' => (int)($totals->teachers ?? 0),
        ];
        foreach ($period->days() as $i => $date) {
            $row = $counts[$i] ?? null;
            $covered = $coverage[$i];
            $day = [
                'label' => userdate($date->getTimestamp(), $period->days > 7 ? '%d %b' : '%a %d', $zone->getName()),
                'date' => userdate($date->getTimestamp(), get_string('strftimedateshortmonthabbr', 'langconfig'), $zone->getName()),
                'covered' => $covered,
                'count' => $covered ? (int)($row->total ?? 0) : null,
                'students' => $covered ? (int)($row->students ?? 0) : null,
                'teachers' => $covered ? (int)($row->teachers ?? 0) : null,
                'both' => $covered ? (int)($row->overlapcount ?? 0) : null,
            ];
            $result['days'][] = $day;
        }
        $result['covered'] = in_array(true, array_column($result['days'], 'covered'), true);
        $result['trend'] = $result['covered'] && $period->days > 1;
        return $result;
    }

    /**
     * Read the figures from the log.
     *
     * @param string $table Internal log table name.
     * @param period $period Chosen period, in the server's time zone.
     * @return array Counts keyed by day of the period, with the whole period under -1, and whether each day has log entries.
     */
    private static function figures(string $table, period $period): array {
        global $DB;
        $now = $period->now;
        $params = ['event' => '\\' . \core\event\user_loggedin::class, 'now' => $now, 'guest' => guest_user()->id,
            'startlimit' => $now, 'endlimit' => $now, 'courselevel' => CONTEXT_COURSE, 'first' => $period->since];
        $dates = $period->days();
        $buckets = [];
        foreach ($dates as $i => $date) {
            if ($i > 0) {
                array_unshift($buckets, "WHEN timecreated >= :day$i THEN $i");
                $params["day$i"] = $date->getTimestamp();
            }
        }
        $bucket = $buckets ? 'CASE ' . implode(' ', $buckets) . ' ELSE 0 END' : '0';
        // Rows marked -1 count each person once for the whole period.
        $descendants = $DB->sql_concat('rc.path', "'/%'");
        // Collapse repeat logins and repeated or inherited roles before summing the two independent groups.
        $sql = "WITH logins AS (
                    SELECT DISTINCT $bucket AS daybucket, userid
                      FROM {{$table}}
                     WHERE eventname = :event AND timecreated BETWEEN :first AND :now
                           AND userid > 0 AND userid <> :guest
                ), roleflags AS (
                    SELECT u.id AS userid,
                           MAX(CASE WHEN r.archetype = 'student' THEN 1 ELSE 0 END) AS learner,
                           MAX(CASE WHEN r.archetype IN ('teacher', 'editingteacher') THEN 1 ELSE 0 END) AS teacher
                      FROM (SELECT DISTINCT userid FROM logins) people
                      JOIN {user} u ON u.id = people.userid
                      JOIN {user_enrolments} ue ON ue.userid = u.id
                      JOIN {enrol} e ON e.id = ue.enrolid
                      JOIN {context} cc ON cc.instanceid = e.courseid AND cc.contextlevel = :courselevel
                      JOIN {role_assignments} ra ON ra.userid = u.id
                      JOIN {context} rc ON rc.id = ra.contextid AND (rc.id = cc.id OR cc.path LIKE $descendants)
                      JOIN {role} r ON r.id = ra.roleid
                     WHERE u.deleted = 0 AND u.suspended = 0 AND ue.status = 0 AND e.status = 0
                           AND ue.timestart <= :startlimit AND (ue.timeend = 0 OR ue.timeend > :endlimit)
                           AND r.archetype IN ('student', 'teacher', 'editingteacher')
                  GROUP BY u.id
                )
                SELECT l.daybucket, COUNT(*) AS total, SUM(COALESCE(f.learner, 0)) AS students,
                       SUM(COALESCE(f.teacher, 0)) AS teachers,
                       SUM(CASE WHEN f.learner = 1 AND f.teacher = 1 THEN 1 ELSE 0 END) AS overlapcount
                  FROM (SELECT daybucket, userid FROM logins
                         UNION ALL
                        SELECT DISTINCT -1 AS daybucket, userid FROM logins) l
             LEFT JOIN roleflags f ON f.userid = l.userid
              GROUP BY l.daybucket";
        $counts = $DB->get_records_sql($sql, $params);
        $covered = [];
        foreach ($dates as $i => $date) {
            // An indexed existence check distinguishes a recorded quiet day from a day without retained evidence.
            $covered[$i] = isset($counts[$i]) || $DB->record_exists_select(
                $table,
                'timecreated BETWEEN ? AND ?',
                [$date->getTimestamp(), min($now, $date->modify('+1 day')->setTime(0, 0)->getTimestamp() - 1)]
            );
        }
        return ['counts' => $counts, 'covered' => $covered];
    }
}
