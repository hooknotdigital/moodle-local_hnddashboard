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
 * Workspace charts for activity completion and assignment grading.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Prepares the bars of each chart and the numbers beside them from the same records.
 */
final class role_chart {
    /**
     * Count the learner's completed activities by the day or week of their latest change.
     *
     * @param array $courses Learner course records.
     * @param period $period Chosen period, in the learner's time zone.
     * @return array
     */
    public static function completions(array $courses, period $period): array {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/completionlib.php');
        $eligible = [];
        $recent = array_slice($courses, 0, 8, true);
        foreach ($recent as $course) {
            $completion = new \completion_info($course);
            if (!$completion->is_enabled() || !$completion->is_tracked_user($USER->id)) {
                continue;
            }
            foreach ($completion->get_activities() as $cm) {
                if ($cm->uservisible && $cm->is_visible_on_course_page()) {
                    $eligible[$cm->id] = true;
                }
            }
        }
        if (!$eligible) {
            return ['empty' => get_string('notrackedactivities', 'local_hnddashboard')];
        }
        $buckets = array_map(static fn(array $bucket): array => $bucket + ['count' => 0], $period->buckets());
        // Bound the query to eight course IDs even when a site has thousands of tracked activities.
        [$in, $params] = $DB->get_in_or_equal(array_column($recent, 'id'), SQL_PARAMS_NAMED);
        $params += ['userid' => $USER->id, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS,
            'since' => $period->since, 'now' => $period->now];
        $sql = "SELECT cc.coursemoduleid, cc.timemodified
                  FROM {course_modules_completion} cc
                  JOIN {course_modules} cm ON cm.id = cc.coursemoduleid
                 WHERE cc.userid = :userid AND cm.course $in AND cc.completionstate IN (:complete, :pass)
                       AND cc.timemodified BETWEEN :since AND :now";
        $records = $DB->get_recordset_sql($sql, $params);
        foreach ($records as $record) {
            if (!isset($eligible[$record->coursemoduleid])) {
                continue;
            }
            foreach ($buckets as &$bucket) {
                if ($record->timemodified < $bucket['end']) {
                    $bucket['count']++;
                    break;
                }
            }
            unset($bucket);
        }
        $records->close();
        $total = array_sum(array_column($buckets, 'count'));
        return self::series($buckets) + [
            'total' => $total,
            'totallabel' => get_string($total === 1 ? 'activitycompleted' : 'activitiescompleted', 'local_hnddashboard'),
            // One day is a single number, and a run of zeros says no more than the number does.
            'bars' => $total > 0 && count($buckets) > 1,
            'window' => $period->past_label(),
        ];
    }

    /**
     * Reuse the native, permission-filtered assignment counts already loaded for the grading card.
     *
     * @param array $assignments Grading queue rows from the dashboard.
     * @return array|null
     */
    public static function grading(array $assignments): ?array {
        if (!array_filter($assignments, static fn(array $row): bool => ($row['count'] ?? 0) > 0)) {
            return null;
        }
        return self::series($assignments);
    }

    /**
     * Scale known values together and retain source-only entries for allocated marking.
     *
     * @param array $rows Chart data rows.
     * @return array
     */
    private static function series(array $rows): array {
        $max = 1;
        foreach ($rows as $row) {
            $max = max($max, $row['count'] ?? 0);
        }
        foreach ($rows as &$row) {
            $row['known'] = isset($row['count']);
            $row['any'] = !empty($row['count']);
            $row['size'] = (int)round(10000 * ($row['count'] ?? 0) / $max) / 100;
        }
        unset($row);
        return ['rows' => $rows];
    }
}
