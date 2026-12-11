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
 * Read-only adapter for the optional Zoom meeting activity.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Read scheduled Zoom sessions within the signed-in user's workspace and visibility scope.
 */
final class zoom {
    /** Minimum tested mod_zoom v5.5.2 build. */
    public const VERSION = 2026110600;

    /**
     * Declare provider build and schema dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::VERSION,
            'tables' => [
                'zoom' => [
                    'id', 'course', 'name', 'start_time', 'duration',
                    'recurring', 'recurrence_type', 'exists_on_zoom',
                ],
            ],
            'classes' => [],
        ];
    }

    /**
     * Confirm the provider plugin configuration is complete before reading activity rows.
     *
     * @return bool
     */
    public static function has_credentials(): bool {
        $config = get_config('zoom');
        if (empty($config->clientid) || empty($config->clientsecret) || empty($config->accountid)) {
            return false;
        }
        return empty($config->utmost) || !empty($config->licensesnumber);
    }

    /**
     * Check both verified version support and site-level provider setup.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_zoom', self::VERSION) && self::has_credentials();
    }

    /**
     * Return live and upcoming scheduled meetings across the user's eight most recent courses.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $now Current Unix timestamp.
     * @param bool $withregister Whether to attach matching Attendance register links for teachers.
     * @param int|null $until Latest start time to include, or null for seven days ahead.
     * @return array
     */
    public static function meetings(
        array $courses,
        string $view,
        int $now,
        bool $withregister = false,
        ?int $until = null
    ): array {
        global $DB;
        if (!$courses || !self::configured()) {
            return [];
        }
        $recent = array_slice($courses, 0, 8, true);
        $modules = [];
        foreach ($recent as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('zoom') as $cm) {
                if (!$cm->visible || !$cm->uservisible || !has_capability('mod/zoom:view', $cm->context)) {
                    continue;
                }
                $modules[(int)$cm->instance] = [$course, $cm];
            }
        }
        if (!$modules) {
            return [];
        }
        $records = $DB->get_records_list(
            'zoom',
            'id',
            array_keys($modules),
            '',
            'id, course, name, start_time, duration, recurring, recurrence_type, exists_on_zoom'
        );
        $lead = max(0, (int)(get_config('zoom', 'firstabletojoin') ?? 15)) * MINSECS;
        $until ??= $now + WEEKSECS;
        $rows = [];
        foreach ($records as $record) {
            if ((int)$record->exists_on_zoom !== 1) {
                continue;
            }
            if (!empty($record->recurring) && (int)$record->recurrence_type === 0) {
                continue;
            }
            [$start, $duration] = self::next_window($record, $now, $until);
            $end = $start + $duration;
            if ($start <= 0 || $end < $now || $start > $until) {
                continue;
            }
            [$course, $cm] = $modules[(int)$record->id];
            $live = $start <= $now;
            $open = !$live && ($start - $lead) <= $now;
            $status = get_string($live ? 'zoomlive' : ($open ? 'zoomopen' : 'zoomscheduled'), 'local_hnddashboard');
            $rows[] = [
                'id' => (int)$record->id,
                'cmid' => (int)$cm->id,
                'courseid' => (int)$course->id,
                'provider' => 'zoom',
                'providerrank' => 0,
                'source' => get_string('liveclasszoom', 'local_hnddashboard'),
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => html_to_text(format_string($course->fullname, true, [
                    'context' => \context_course::instance($course->id),
                ]), 0, false),
                'start' => $start,
                'end' => $end,
                'time' => dashboard::format_date($start, $now),
                'live' => $live,
                'joinable' => $open,
                'status' => $status,
                'url' => (new \core\url('/mod/zoom/view.php', ['id' => $cm->id]))->out(false),
            ];
        }
        if (!$rows) {
            return [];
        }
        usort($rows, static fn($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
        $rows = array_slice($rows, 0, 6);
        if ($view === 'teacher' && $withregister) {
            foreach ($rows as &$row) {
                $match = attendance::matching_register($recent[$row['courseid']], $row['start'], $row['end']);
                if ($match !== null) {
                    $row += $match;
                }
            }
            unset($row);
        }
        return $rows;
    }

    /**
     * Find the meetings that have been deleted in Zoom while their activity is still in the course.
     *
     * @param array $instances Zoom activity instance IDs.
     * @return array The same IDs, limited to cancelled meetings.
     */
    public static function cancelled(array $instances): array {
        global $DB;
        if (!$instances) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($instances);
        return array_map('intval', $DB->get_fieldset_select('zoom', 'id', "id $in AND exists_on_zoom <> 1", $params));
    }

    /**
     * Resolve the current or next scheduled occurrence window without relying on PHP wall time.
     *
     * @param \stdClass $record Zoom activity record.
     * @param int $now Current Unix timestamp.
     * @param int $until Lookahead cutoff timestamp.
     * @return array
     */
    private static function next_window(\stdClass $record, int $now, int $until): array {
        global $DB;
        if (empty($record->recurring)) {
            return [(int)$record->start_time, max(0, (int)$record->duration)];
        }
        $events = $DB->get_records_select(
            'event',
            'modulename = :mod AND instance = :id AND visible = 1 AND (timestart + timeduration) >= :now AND timestart <= :until',
            ['mod' => 'zoom', 'id' => $record->id, 'now' => $now, 'until' => $until],
            'timestart ASC, id ASC',
            'id, timestart, timeduration',
            0,
            1
        );
        if (!$events) {
            return [0, 0];
        }
        $occurrence = reset($events);
        return [(int)$occurrence->timestart, max(0, (int)$occurrence->timeduration)];
    }
}
