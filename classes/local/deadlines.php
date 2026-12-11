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
 * Deadlines from the Moodle calendar.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core_calendar\local\event\container;
use core_calendar\local\event\entities\action_event_interface;
use core_calendar\local\event\strategies\raw_event_retrieval_strategy;

/**
 * Reads the deadlines Moodle keeps in its calendar, each with the date that applies to this person.
 */
final class deadlines {
    /** Most deadlines listed, earliest first. */
    public const LIMIT = 8;

    /** Most overdue items listed, so that old work never buries what is next. */
    private const OVERDUE_LIMIT = 3;

    /** Calendar events read at a time. */
    private const BATCH = 12;

    /** Activities with a card or a section of their own. Their calendar events would repeat it. */
    private const ELSEWHERE = ['zoom', 'bigbluebuttonbn', 'questionnaire'];

    /**
     * Conditions on time. Moodle saves an assignment extension without a sort time, so its start time counts.
     *
     * Moodle's reader repeats these conditions in a subquery and renames these parameters, so they keep its names.
     */
    private const WINDOW = [
        '(timesort >= :timefrom OR (timesort IS NULL AND timestart >= :timefrom1))',
        '(timesort <= :timeto OR (timesort IS NULL AND timestart <= :timeto1))',
    ];

    /**
     * List the deadlines between two times that this person can act on.
     *
     * @param array $courses Course records keyed by course ID.
     * @param int $from Earliest time.
     * @param int $until Latest time.
     * @param bool $overdue True to keep the latest few that can still be completed, instead of the first eight.
     * @return array Rows in date order.
     */
    public static function between(array $courses, int $from, int $until, bool $overdue = false): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $courseids = $courses ? self::courses_with_events($courses, $from, $until) : null;
        if ($courseids === null) {
            return [];
        }
        $groupids = self::groups($courseids, (int)$USER->id);
        [$where, $params] = self::conditions($from, $until, $groupids);
        $direction = $overdue ? 'DESC' : 'ASC';
        $limit = $overdue ? self::OVERDUE_LIMIT : self::LIMIT;
        $now = \core\di::get(\core\clock::class)->time();
        $factory = container::get_event_factory();
        $reader = new raw_event_retrieval_strategy();
        $rows = [];
        for ($page = 0; $page < 4 && count($rows) < $limit; $page++) {
            $records = $reader->get_raw_events(
                [(int)$USER->id],
                $groupids,
                $courseids ?: [-1],
                [],
                $where,
                $params,
                "COALESCE(e.timesort, e.timestart) $direction, e.id $direction",
                $page * self::BATCH,
                self::BATCH
            );
            $extensions = self::extensions($records);
            foreach ($records as $record) {
                $due = (int)($record->timesort ?? $record->timestart);
                if ($record->modulename === 'assign' && $record->eventtype === 'due') {
                    $extension = $extensions[$record->instance] ?? null;
                    if ($extension && $extension->extensionduedate >= $due) {
                        if ($extension->eventid) {
                            // The calendar has an entry of its own for the extension.
                            continue;
                        }
                        $due = (int)$extension->extensionduedate;
                    }
                }
                // Each activity decides here whether there is something left to do, so one that fails is skipped alone.
                $event = integrations::guard('mod_' . $record->modulename, static fn() => $factory->create_instance($record), null);
                $row = $event instanceof action_event_interface ? self::row($event, $courses, $due, $now, $overdue) : null;
                if ($row) {
                    $rows[] = $row;
                }
                if (count($rows) === $limit) {
                    break;
                }
            }
            if (count($records) < self::BATCH) {
                break;
            }
        }
        usort($rows, static fn(array $a, array $b): int => $a['sorttime'] <=> $b['sorttime']);
        return $rows;
    }

    /**
     * Turn one calendar event into a row.
     *
     * @param action_event_interface $event Calendar event with its action.
     * @param array $courses Course records keyed by course ID.
     * @param int $due Date that applies to this person.
     * @param int $now Current Unix timestamp.
     * @param bool $actionable Whether to leave out work that can no longer be handed in.
     * @return array|null
     */
    private static function row(action_event_interface $event, array $courses, int $due, int $now, bool $actionable): ?array {
        $course = $courses[$event->get_course()->get('id')] ?? null;
        $action = $event->get_action();
        if (!$course || !$action->get_url() || ($actionable && !$action->is_actionable())) {
            return null;
        }
        $context = \context_course::instance($course->id);
        return [
            'name' => html_to_text(format_string($event->get_name(), true, ['context' => $context]), 0, false),
            'course' => html_to_text(format_string($course->fullname, true, ['context' => $context]), 0, false),
            'time' => dashboard::format_date($due, $now),
            'sorttime' => $due,
            'url' => $action->get_url()->out(false),
        ];
    }

    /**
     * Courses with a deadline in the window, so that the others cost nothing more.
     *
     * A teacher's courses are full of due dates for other people, and those are left out here.
     *
     * @param array $courses Course records keyed by course ID.
     * @param int $from Earliest time.
     * @param int $until Latest time.
     * @return int[]|null Course IDs, empty when the only deadlines are the person's own, or null when there are none.
     */
    private static function courses_with_events(array $courses, int $from, int $until): ?array {
        global $DB, $USER;
        [$coursein, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'actc');
        [$notelsewhere, $moduleparams] = $DB->get_in_or_equal(self::ELSEWHERE, SQL_PARAMS_NAMED, 'actm', false);
        $params += $moduleparams + self::window($from, $until) + [
            'actiontype' => CALENDAR_EVENT_TYPE_ACTION,
            'uid' => (int)$USER->id,
        ];
        $records = $DB->get_recordset_sql(
            "SELECT DISTINCT e.courseid, e.modulename, e.eventtype
               FROM {event} e
              WHERE e.type = :actiontype AND e.visible = 1 AND " . implode(' AND ', self::WINDOW) . "
                    AND (e.courseid $coursein OR (e.userid = :uid AND e.courseid = 0 AND e.groupid = 0 AND e.categoryid = 0))
                    AND e.modulename $notelsewhere",
            $params
        );
        $found = null;
        foreach ($records as $record) {
            $courseid = (int)$record->courseid;
            if (
                $courseid && $record->modulename === 'assign' && $record->eventtype === 'due'
                    && !has_capability('mod/assign:submit', \context_course::instance($courseid), $USER->id, false)
            ) {
                continue;
            }
            $found ??= [];
            if ($courseid) {
                $found[$courseid] = $courseid;
            }
        }
        $records->close();
        return $found === null ? null : array_values($found);
    }

    /**
     * Parameters for the conditions on time.
     *
     * @param int $from Earliest time.
     * @param int $until Latest time.
     * @return array
     */
    private static function window(int $from, int $until): array {
        return ['timefrom' => $from, 'timefrom1' => $from, 'timeto' => $until, 'timeto1' => $until];
    }

    /**
     * Conditions for the calendar reader.
     *
     * Moodle looks for a personal or group date inside the same window only, so a deadline that was moved out of
     * the window would still be listed with its original date. The last condition leaves it out.
     *
     * @param int $from Earliest time.
     * @param int $until Latest time.
     * @param int[] $groupids The person's groups.
     * @return array SQL conditions and their parameters.
     */
    private static function conditions(int $from, int $until, array $groupids): array {
        global $DB, $USER;
        [$notelsewhere, $params] = $DB->get_in_or_equal(self::ELSEWHERE, SQL_PARAMS_NAMED, 'dlmod', false);
        [$applies, $ownparams] = self::applies_to((int)$USER->id, $groupids);
        $params += $ownparams + self::window($from, $until) + ['dltype' => CALENDAR_EVENT_TYPE_ACTION];
        return [[...self::WINDOW, 'e.type = :dltype', "e.modulename $notelsewhere", $applies], $params];
    }

    /**
     * Condition that leaves out a date when the person has a personal or group date that takes its place.
     *
     * @param int $userid User ID.
     * @param int[] $groupids The person's groups.
     * @return array SQL condition on events with the alias e, and its parameters.
     */
    public static function applies_to(int $userid, array $groupids): array {
        global $DB;
        $mine = '(own.userid = :dlme AND own.courseid = 0)';
        $params = ['dlme' => $userid];
        if ($groupids) {
            [$groupin, $groupparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'dlgrp');
            $mine .= " OR own.groupid $groupin";
            $params += $groupparams;
        }
        return ["NOT EXISTS (
                SELECT 1
                  FROM {event} own
                 WHERE own.modulename = e.modulename AND own.instance = e.instance AND own.eventtype = e.eventtype
                       AND own.visible = 1 AND own.priority IS NOT NULL
                       AND (e.priority IS NULL OR own.priority < e.priority) AND ($mine))", $params];
    }

    /**
     * Groups this person belongs to in a list of courses.
     *
     * @param int[] $courseids Course IDs.
     * @param int $userid User ID.
     * @return int[]
     */
    public static function groups(array $courseids, int $userid): array {
        $groupids = [];
        foreach ($courseids as $courseid) {
            array_push($groupids, ...(groups_get_user_groups($courseid, $userid)[0] ?? []));
        }
        return array_values(array_unique(array_map('intval', $groupids)));
    }

    /**
     * Extensions this person was given for the assignments in a list of events.
     *
     * @param \stdClass[] $records Calendar event records.
     * @return \stdClass[] The extended date and the calendar event for it, if there is one, keyed by assignment ID.
     */
    private static function extensions(array $records): array {
        global $DB, $USER;
        $instances = [];
        foreach ($records as $record) {
            if ($record->modulename === 'assign' && $record->eventtype === 'due') {
                $instances[] = (int)$record->instance;
            }
        }
        if (!$instances) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_unique($instances), SQL_PARAMS_NAMED, 'ext');
        return $DB->get_records_sql(
            "SELECT uf.assignment, MAX(uf.extensionduedate) AS extensionduedate, MAX(e.id) AS eventid
               FROM {assign_user_flags} uf
          LEFT JOIN {event} e ON e.modulename = 'assign' AND e.instance = uf.assignment AND e.eventtype = 'extension'
                    AND e.userid = uf.userid AND e.visible = 1
              WHERE uf.userid = :userid AND uf.extensionduedate > 0 AND uf.assignment $in
           GROUP BY uf.assignment",
            $params + ['userid' => $USER->id]
        );
    }
}
