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
 * Updates since the user's previous dashboard visit, stabilized per session and workspace.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core\url;

/**
 * Lists released grades and feedback, issued certificates and confirmed date changes, and counts new submissions.
 */
final class recent_updates {
    /** User preference prefix storing the last successful visit per workspace. */
    public const PREF_PREFIX = 'local_hnddashboard_visit_';

    /** Most entries listed, with the same item never listed twice. */
    private const MAX_ITEMS = 10;

    /** Entries shown before "Show more". */
    private const VISIBLE = 4;

    /**
     * Find when this person last opened the workspace, and record this visit once per session.
     *
     * The answer stays the same for a whole session, so "New" marks survive a page refresh.
     *
     * @param string $view Workspace key ('student' or 'teacher').
     * @param int $now Current Unix timestamp.
     * @param bool $record Whether to store the new visit timestamp.
     * @return int Time of the previous visit, or 0 on the first one.
     */
    public static function previous_visit(string $view, int $now, bool $record = true): int {
        global $SESSION, $USER;
        $userid = (int)($USER->id ?? 0);
        if (isset($SESSION->hnddashboard_visit[$userid][$view])) {
            return (int)$SESSION->hnddashboard_visit[$userid][$view];
        }
        $pref = self::PREF_PREFIX . $view;
        $previous = $userid > 0 ? (int)get_user_preferences($pref, 0, $userid) : 0;
        if (!isset($SESSION->hnddashboard_visit) || !is_array($SESSION->hnddashboard_visit)) {
            $SESSION->hnddashboard_visit = [];
        }
        $SESSION->hnddashboard_visit[$userid][$view] = $previous;
        // Looking at someone else's page is not a visit by that person.
        $record = $record && !\core\session\manager::is_loggedinas();
        if ($record && $userid > 0 && !isguestuser() && $previous < $now) {
            set_user_preference($pref, $now, $userid);
        }
        return $previous;
    }

    /**
     * List what changed during the chosen period and mark what is new since the last visit.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param period $period Chosen period.
     * @param \stdClass $config Plugin configuration object.
     * @param bool $recordvisit Whether to advance the stored last-visit timestamp.
     * @return array
     */
    public static function card(
        array $courses,
        string $view,
        period $period,
        \stdClass $config,
        bool $recordvisit = true
    ): array {
        global $USER;
        if (!$courses || !in_array($view, ['student', 'teacher'], true)) {
            return [];
        }
        $now = $period->now;
        $since = $period->since;
        $previous = self::previous_visit($view, $now, $recordvisit);
        $recent = array_slice($courses, 0, 8, true);
        $userid = (int)$USER->id;

        if ($view === 'student') {
            $candidates = array_merge(
                integrations::guard('core_grades', static fn() => self::grade_updates($recent, $userid, $since, $now, $config)),
                integrations::guard(
                    'mod_customcert',
                    static fn() => self::certificate_updates($recent, $userid, $since, $now, $config)
                ),
                integrations::guard(
                    'core_calendar',
                    static fn() => self::deadline_updates($recent, $userid, $since, $now, $config, false)
                )
            );
        } else {
            $candidates = integrations::guard(
                'core_calendar',
                static fn() => self::deadline_updates($recent, $userid, $since, $now, $config, true)
            );
        }

        if (!$candidates) {
            return [];
        }
        usort($candidates, static fn($a, $b) => [$b['time'], $a['name']] <=> [$a['time'], $b['name']]);
        $items = [];
        $seen = [];
        foreach ($candidates as $item) {
            $key = $item['dedupekey'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            unset($item['dedupekey']);
            $item['isnew'] = $previous > 0 && $item['time'] > $previous;
            $items[] = $item;
            if (count($items) === self::MAX_ITEMS) {
                break;
            }
        }
        return [
            'window' => $period->past_label(),
            'items' => $items,
            'list' => row::split(array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['subdetail'] !== '' ? $item['subdetail'] : $item['timeformatted'], $item['course']],
                'chip' => $item['label'],
                'tone' => $item['tone'],
                'isnew' => $item['isnew'],
            ]), $items), self::VISIBLE),
        ];
    }

    /**
     * Collect visible, non-hidden grades and written feedback released since the baseline timestamp.
     *
     * @param array $courses Learner course records.
     * @param int $userid User ID.
     * @param int $since Window start timestamp.
     * @param int $now Current Unix timestamp.
     * @param \stdClass $config Plugin configuration object.
     * @return array
     */
    private static function grade_updates(array $courses, int $userid, int $since, int $now, \stdClass $config): array {
        global $CFG, $DB;
        $eligible = [];
        foreach ($courses as $course) {
            if (
                !empty($course->showgrades)
                && has_capability('moodle/grade:view', \context_course::instance($course->id), $userid, false)
            ) {
                $eligible[$course->id] = $course;
            }
        }
        if (!$eligible) {
            return [];
        }
        [$coursein, $params] = $DB->get_in_or_equal(array_keys($eligible), SQL_PARAMS_NAMED, 'upgc');
        $params += ['userid' => $userid, 'now' => $now];
        // A grade can also be hidden until a date, and then it is news on that date.
        $recent = [];
        foreach (['gg.timemodified', 'gg.hidden', 'gi.hidden'] as $i => $field) {
            $recent[] = "($field > :since$i AND $field <= :until$i)";
            $params += ["since$i" => $since, "until$i" => $now];
        }
        $recent = implode(' OR ', $recent);
        $sql = "SELECT gg.id, gg.itemid, gg.finalgrade, gg.feedback, gg.hidden AS gradehidden, gg.timemodified,
                       gi.courseid, gi.itemtype, gi.itemmodule, gi.iteminstance, gi.itemname, gi.gradetype, gi.hidden AS itemhidden,
                       gc.path AS categorypath
                  FROM {grade_grades} gg
                  JOIN {grade_items} gi ON gi.id = gg.itemid
             LEFT JOIN {grade_categories} gc ON gc.id = gi.categoryid
                 WHERE gi.courseid $coursein AND gg.userid = :userid
                       AND gg.timemodified <= :now AND ($recent)
                       AND (gg.finalgrade IS NOT NULL OR gg.feedback IS NOT NULL)";
        $records = $DB->get_records_sql($sql, $params);
        if (!$records) {
            return [];
        }

        // Verify assignment marking workflow release state in one query when assignment items appear.
        $releasedassigns = null;
        $assignids = [];
        foreach ($records as $row) {
            if ($row->itemtype === 'mod' && $row->itemmodule === 'assign') {
                $assignids[(int)$row->iteminstance] = (int)$row->iteminstance;
            }
        }
        if ($assignids) {
            $releasedassigns = self::released_assign_map($assignids, $userid);
        }

        require_once($CFG->libdir . '/gradelib.php');
        $hiddencategories = self::hidden_categories(array_keys($eligible), $now);
        $rows = [];
        foreach ($records as $row) {
            if (self::is_hidden((int)$row->itemhidden, $now) || self::is_hidden((int)$row->gradehidden, $now)) {
                continue;
            }
            if (self::in_category((string)$row->categorypath, $hiddencategories)) {
                continue;
            }
            $feedback = trim(html_to_text((string)($row->feedback ?? ''), 0, false));
            $hasgrade = $row->finalgrade !== null && (int)$row->gradetype !== GRADE_TYPE_NONE;
            if (!$hasgrade && $feedback === '') {
                continue;
            }
            $course = $eligible[$row->courseid];
            $coursecontext = \context_course::instance($course->id);
            $coursename = html_to_text(format_string($course->fullname, true, ['context' => $coursecontext]), 0, false);

            if ($row->itemtype === 'mod') {
                if (empty($row->itemmodule) || !self::source_enabled((string)$row->itemmodule, $config)) {
                    continue;
                }
                if ($row->itemmodule === 'assign' && empty($releasedassigns[(int)$row->iteminstance])) {
                    continue;
                }
                $cm = get_fast_modinfo($course, $userid)->instances[$row->itemmodule][$row->iteminstance] ?? null;
                if (!$cm || !$cm->visible || !$cm->uservisible || !empty($cm->deletioninprogress)) {
                    continue;
                }
                $name = html_to_text($cm->get_formatted_name(), 0, false);
                $url = (new url('/mod/' . $row->itemmodule . '/view.php', ['id' => $cm->id]))->out(false);
                $dedupekey = 'grade:mod:' . $row->itemmodule . ':' . $cm->id;
            } else if ($row->itemtype === 'manual') {
                if (!has_capability('gradereport/user:view', $coursecontext, $userid, false)) {
                    continue;
                }
                $name = html_to_text(format_string((string)$row->itemname, true, ['context' => $coursecontext]), 0, false);
                $url = (new url('/grade/report/user/index.php', ['id' => $course->id]))->out(false);
                $dedupekey = 'grade:manual:' . $row->itemid;
            } else {
                continue;
            }

            $subdetail = '';
            if ($hasgrade) {
                $gi = \grade_item::fetch(['id' => $row->itemid]);
                if ($gi) {
                    $formatted = trim(html_to_text(grade_format_gradevalue($row->finalgrade, $gi, true), 0, false));
                    if ($formatted !== '') {
                        $subdetail = $formatted;
                    }
                }
            }
            // A hidden value of 1 means always hidden, and those grades were left out above.
            $released = max((int)$row->timemodified, (int)$row->itemhidden, (int)$row->gradehidden);
            $rows[] = [
                'dedupekey' => $dedupekey,
                'label' => get_string($feedback !== '' ? 'updatefeedback' : 'updategrade', 'local_hnddashboard'),
                'name' => $name,
                'course' => $coursename,
                'tone' => 'info',
                'subdetail' => $subdetail,
                'time' => $released,
                'timeformatted' => dashboard::format_date($released, $now),
                'url' => $url,
            ];
        }
        return $rows;
    }

    /**
     * Batch-check which assignments have either no workflow or workflow released for this learner.
     *
     * @param array $assignids Assignment instance IDs.
     * @param int $userid Learner user ID.
     * @return array
     */
    private static function released_assign_map(array $assignids, int $userid): array {
        global $DB;
        [$aidin, $params] = $DB->get_in_or_equal(array_values($assignids), SQL_PARAMS_NAMED, 'upassign');
        $params['userid'] = $userid;
        $records = $DB->get_records_sql(
            "SELECT a.id, a.markingworkflow, uf.workflowstate
               FROM {assign} a
          LEFT JOIN {assign_user_flags} uf ON uf.assignment = a.id AND uf.userid = :userid
              WHERE a.id $aidin",
            $params
        );
        $allowed = [];
        foreach ($records as $record) {
            if (empty($record->markingworkflow) || $record->workflowstate === 'released') {
                $allowed[(int)$record->id] = true;
            }
        }
        return $allowed;
    }

    /**
     * Collect visible non-revoked certificates issued since the baseline timestamp.
     *
     * @param array $courses Learner course records.
     * @param int $userid User ID.
     * @param int $since Window start timestamp.
     * @param int $now Current Unix timestamp.
     * @param \stdClass $config Plugin configuration object.
     * @return array
     */
    private static function certificate_updates(array $courses, int $userid, int $since, int $now, \stdClass $config): array {
        if (empty($config->showcertificates)) {
            return [];
        }
        $rows = [];
        foreach (certificates::recent($courses, $userid, $now) as $cert) {
            $issued = (int)($cert['timecreated'] ?? 0);
            if ($issued <= $since || $issued > $now) {
                continue;
            }
            $rows[] = [
                'dedupekey' => 'cert:' . $cert['id'],
                'label' => get_string('updatecertificate', 'local_hnddashboard'),
                'name' => $cert['name'],
                'course' => $cert['course'],
                'tone' => 'ok',
                'subdetail' => '',
                'time' => $issued,
                'timeformatted' => dashboard::format_date($issued, $now),
                'url' => $cert['url'],
            ];
        }
        return $rows;
    }

    /**
     * Collect deadlines that moved, and personal or group dates that were set, each confirmed by the Moodle log.
     *
     * A learner sees the date that applies to them. A teacher sees the main date and, when only that of a group
     * changed, the group's.
     *
     * @param array $courses Course records keyed by course ID.
     * @param int $userid User ID.
     * @param int $since Window start timestamp.
     * @param int $now Current Unix timestamp.
     * @param \stdClass $config Plugin configuration object.
     * @param bool $teaching True when building teacher workspace updates.
     * @return array
     */
    private static function deadline_updates(
        array $courses,
        int $userid,
        int $since,
        int $now,
        \stdClass $config,
        bool $teaching
    ): array {
        global $DB;
        $reader = get_log_manager()->get_readers(\core\log\sql_internal_table_reader::class)['logstore_standard'] ?? null;
        if (!$reader || !$courses) {
            return [];
        }
        [$coursein, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'upevc');
        $params += ['now' => $now, 'since' => $since, 'eu' => $userid];
        $applies = '1 = 1';
        if (!$teaching) {
            [$applies, $ownparams] = deadlines::applies_to($userid, deadlines::groups(array_keys($courses), $userid));
            $params += $ownparams;
        }
        // Moodle changes an extension without noting the time, so those are checked whatever it says.
        $events = $DB->get_records_sql(
            "SELECT e.id, e.modulename, e.instance, e.courseid, e.groupid, e.userid, e.eventtype, e.timestart, e.timemodified
               FROM {event} e
              WHERE e.visible = 1 AND e.timestart >= :now AND e.instance > 0
                    AND (e.timemodified > :since OR e.eventtype = 'extension')
                    AND (e.courseid $coursein OR (e.courseid = 0 AND e.groupid = 0 AND e.userid = :eu))
                    AND $applies",
            $params
        );
        if (!$events) {
            return [];
        }

        // Index visible course modules once to validate courseid = 0 override events cleanly.
        $modindex = [];
        foreach ($courses as $course) {
            $modinfo = get_fast_modinfo($course, $teaching ? 0 : $userid);
            foreach ($modinfo->get_cms() as $cm) {
                $modindex[$cm->modname][$cm->instance] = [$course, $cm];
            }
        }

        $candidates = [];
        foreach ($events as $event) {
            $modname = (string)$event->modulename;
            if ($modname === '' || !self::source_enabled($modname, $config)) {
                continue;
            }
            if (!$teaching && $modname === 'assign' && $event->eventtype === 'gradingdue') {
                continue;
            }
            [$course, $cm] = $modindex[$modname][(int)$event->instance] ?? [null, null];
            if (!$cm || !$cm->visible || (!$teaching && !$cm->uservisible) || !empty($cm->deletioninprogress)) {
                continue;
            }
            if (
                $teaching && !$cm->uservisible
                && !has_capability('moodle/course:viewhiddenactivities', $cm->context, $userid, false)
            ) {
                continue;
            }
            $isuseroverride = ((int)$event->courseid === 0 && (int)$event->groupid === 0 && (int)$event->userid > 0);
            if ($isuseroverride && (int)$event->userid !== $userid) {
                continue;
            }
            if ((int)$event->groupid > 0) {
                $allowed = groups_is_member((int)$event->groupid, $userid)
                    || ($teaching && has_capability('moodle/site:accessallgroups', $cm->context, $userid, false));
                if (!$allowed) {
                    continue;
                }
            } else if (
                $teaching && (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS
                    && !has_capability('moodle/site:accessallgroups', $cm->context, $userid, false)
                    && !groups_get_activity_allowed_groups($cm, $userid)
            ) {
                continue;
            }
            $candidates[(int)$event->id] = [
                'event' => $event,
                'course' => $course,
                'cm' => $cm,
                'own' => $isuseroverride || (int)$event->groupid > 0,
            ];
        }
        // A new due date changes nothing for a learner whose extension runs longer.
        $extended = [];
        foreach ($teaching ? [] : $events as $event) {
            if ($event->modulename === 'assign' && $event->eventtype === 'extension') {
                $extended[(int)$event->instance] = (int)$event->timestart;
            }
        }
        $candidates = array_filter($candidates, static fn(array $c): bool => $c['event']->modulename !== 'assign'
            || $c['event']->eventtype !== 'due' || $c['event']->timestart > ($extended[(int)$c['event']->instance] ?? 0));
        $iszoom = static fn($c) => $c['event']->modulename === 'zoom';
        $cancelled = zoom::cancelled(array_values(array_map(
            static fn($c) => (int)$c['event']->instance,
            array_filter($candidates, $iszoom)
        )));
        $candidates = array_filter(
            $candidates,
            static fn($c) => !$iszoom($c) || !in_array((int)$c['event']->instance, $cancelled, true)
        );
        if (!$candidates) {
            return [];
        }

        $table = $reader->get_internal_log_table_name();
        [$moved, $created] = self::confirmed_event_changes($table, $candidates, $userid, $since, $now);
        $set = self::confirmed_own_dates($table, $candidates, $userid, $since, $now);
        $changed = [];
        $mainchanged = [];
        foreach ($candidates as $eventid => $entry) {
            $time = $moved[$eventid] ?? 0;
            if ($entry['event']->eventtype === 'extension') {
                $time = $set[$eventid] ?? 0;
            } else if (isset($set[$eventid], $created[$eventid])) {
                // An override can be saved without a new date. Only a calendar event made in this period shows that it has one.
                $time = max($time, $created[$eventid]);
            }
            if ($time > $since) {
                $changed[$eventid] = $time;
                if (!$entry['own']) {
                    $mainchanged[$entry['cm']->id] = true;
                }
            }
        }

        $rows = [];
        foreach ($changed as $eventid => $changetime) {
            $entry = $candidates[$eventid];
            if ($teaching && $entry['own'] && isset($mainchanged[$entry['cm']->id])) {
                continue;
            }
            $event = $entry['event'];
            $course = $entry['course'];
            $cm = $entry['cm'];
            $coursename = html_to_text(format_string($course->fullname, true, [
                'context' => \context_course::instance($course->id),
            ]), 0, false);
            $eventdate = dashboard::format_date((int)$event->timestart, $now);
            $rows[] = [
                'dedupekey' => 'deadline:' . $event->modulename . ':' . $cm->id,
                'label' => get_string($entry['own'] && !$teaching ? 'updateoverride' : 'updatedeadline', 'local_hnddashboard'),
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => $coursename,
                // A learner may need to act on a new date. The teacher has usually set it.
                'tone' => $teaching ? 'neutral' : 'warn',
                'subdetail' => get_string('newdate', 'local_hnddashboard', $eventdate),
                'time' => $changetime,
                'timeformatted' => dashboard::format_date($changetime, $now),
                'url' => (new url('/mod/' . $event->modulename . '/view.php', ['id' => $cm->id]))->out(false),
            ];
        }
        return $rows;
    }

    /**
     * Work out which calendar events were given another date, and which were made, in the period.
     *
     * @param string $table Internal log table name.
     * @param array $candidates Candidate event entries keyed by event ID.
     * @param int $userid User ID.
     * @param int $since Window start timestamp.
     * @param int $now Current Unix timestamp.
     * @return array Times of the latest moves and times of creation, both keyed by event ID.
     */
    private static function confirmed_event_changes(
        string $table,
        array $candidates,
        int $userid,
        int $since,
        int $now
    ): array {
        // An extension is confirmed by its own log entry, never by its calendar event.
        $candidates = array_filter($candidates, static fn(array $c): bool => $c['event']->eventtype !== 'extension');
        $created = [];
        $moved = [];
        foreach (self::date_histories($table, $candidates, $userid, $now) as $eventid => $history) {
            $initial = null;
            $prior = null;
            foreach ($history as [$time, $iscreation, $start]) {
                if ($time > $now) {
                    break;
                }
                if ($iscreation) {
                    $created[$eventid] = $time;
                }
                // Edits in the first hour are still part of setting the activity up, so they are not news.
                if ($time <= max($since, ($created[$eventid] ?? 0) + HOURSECS)) {
                    $initial = $start;
                    $prior = $start;
                    continue;
                }
                if ($prior === null || $start === $prior) {
                    continue;
                }
                $prior = $start;
                if ($start === $initial) {
                    unset($moved[$eventid]);
                } else {
                    $moved[$eventid] = $time;
                }
            }
        }
        return [$moved, array_filter($created, static fn(int $time): bool => $time > $since)];
    }

    /**
     * Read every date that calendar events have had from the Moodle log.
     *
     * The log has no index on events, so this can mean reading all entries of a course. The dates are the same for
     * everyone, so they are kept until the event changes again.
     *
     * @param string $table Internal log table name.
     * @param array $candidates Candidate event entries keyed by event ID.
     * @param int $userid User ID.
     * @param int $now Current Unix timestamp.
     * @return array Lists of [time, whether the event was made then, date], oldest first, keyed by event ID.
     */
    private static function date_histories(string $table, array $candidates, int $userid, int $now): array {
        global $DB;
        if (!$candidates) {
            return [];
        }
        $keys = array_map(
            static fn(array $c): string => "{$c['event']->id}_{$c['event']->timemodified}_{$c['event']->timestart}",
            $candidates
        );
        $cache = \cache::make('local_hnddashboard', 'eventdates');
        $stored = $cache->get_many(array_values($keys));
        $histories = [];
        $missing = [];
        foreach ($keys as $eventid => $key) {
            if ($stored[$key] === false) {
                $histories[$eventid] = [];
                $missing[$eventid] = $candidates[$eventid];
            } else {
                $histories[$eventid] = $stored[$key];
            }
        }
        if (!$missing) {
            return $histories;
        }
        // The log has an index on context, and calendar events are logged in their course or, for a person's own, with the user.
        $contextids = [\context_user::instance($userid)->id];
        foreach ($missing as $entry) {
            $contextids[] = \context_course::instance($entry['course']->id)->id;
        }
        [$ctxsql, $params] = $DB->get_in_or_equal(array_unique($contextids), SQL_PARAMS_NAMED, 'evctx');
        [$evsql, $evparams] = $DB->get_in_or_equal(array_keys($missing), SQL_PARAMS_NAMED, 'evlog');
        $params += $evparams + [
            'evcreated' => '\\' . \core\event\calendar_event_created::class,
            'evupdated' => '\\' . \core\event\calendar_event_updated::class,
        ];
        $logs = $DB->get_records_sql(
            "SELECT id, objectid, eventname, other, timecreated
               FROM {{$table}}
              WHERE contextid $ctxsql AND objecttable = 'event' AND objectid $evsql
                    AND eventname IN (:evcreated, :evupdated)
           ORDER BY timecreated ASC, id ASC",
            $params
        );
        foreach ($logs as $log) {
            $other = self::decode_other($log->other);
            if (array_key_exists('timestart', $other)) {
                $histories[(int)$log->objectid][] = [
                    (int)$log->timecreated,
                    $log->eventname === $params['evcreated'],
                    (int)$other['timestart'],
                ];
            }
        }
        $complete = [];
        foreach ($missing as $eventid => $entry) {
            $last = end($histories[$eventid]);
            // Moodle writes the log at the end of a request, so the latest change may not be there yet.
            if (
                ($last && $last[2] === (int)$entry['event']->timestart)
                    || (int)$entry['event']->timemodified < $now - 5 * MINSECS
            ) {
                $complete[$keys[$eventid]] = $histories[$eventid];
            }
        }
        if ($complete) {
            $cache->set_many($complete);
        }
        return $histories;
    }

    /**
     * Read from the Moodle log when a personal or group override, or an extension, was last saved in the period.
     *
     * @param string $table Internal log table name.
     * @param array $candidates Candidate event entries keyed by event ID.
     * @param int $userid User ID.
     * @param int $since Window start timestamp.
     * @param int $now Current Unix timestamp.
     * @return array Times keyed by event ID.
     */
    private static function confirmed_own_dates(string $table, array $candidates, int $userid, int $since, int $now): array {
        global $DB;
        $bycontext = [];
        foreach ($candidates as $eventid => $entry) {
            if ($entry['own'] && in_array($entry['event']->modulename, ['assign', 'quiz'], true)) {
                $bycontext[$entry['cm']->context->id][$eventid] = $entry['event'];
            }
        }
        if (!$bycontext) {
            return [];
        }
        $extension = '\mod_assign\event\extension_granted';
        $names = [$extension];
        foreach (['assign', 'quiz'] as $modname) {
            foreach (['user', 'group'] as $scope) {
                foreach (['created', 'updated'] as $action) {
                    $names[] = "\\mod_{$modname}\\event\\{$scope}_override_{$action}";
                }
            }
        }
        [$ctxsql, $params] = $DB->get_in_or_equal(array_keys($bycontext), SQL_PARAMS_NAMED, 'ovctx');
        [$evsql, $eparams] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED, 'ovev');
        $params += $eparams + ['since' => $since, 'now' => $now];
        $logs = $DB->get_records_sql(
            "SELECT id, eventname, contextid, relateduserid, other, timecreated
               FROM {{$table}}
              WHERE contextid $ctxsql AND eventname $evsql AND timecreated > :since AND timecreated <= :now",
            $params
        );
        $matched = [];
        foreach ($logs as $log) {
            $loggroup = (int)(self::decode_other($log->other)['groupid'] ?? 0);
            foreach ($bycontext[$log->contextid] as $eventid => $event) {
                $matches = (int)$event->groupid > 0
                    ? $loggroup === (int)$event->groupid
                    : (int)$log->relateduserid === $userid
                        && ($log->eventname === $extension) === ($event->eventtype === 'extension');
                if ($matches) {
                    $matched[$eventid] = max($matched[$eventid] ?? 0, (int)$log->timecreated);
                }
            }
        }
        return $matched;
    }

    /**
     * Count the submissions that arrived during the chosen period and still need a grade.
     *
     * Only learners in the teacher's own groups and, where markers are allocated, the teacher's own learners count.
     *
     * @param array $courses Teacher course records.
     * @param period $period Chosen period.
     * @param int[] $cmids Course module IDs of the assignments to count.
     * @return array Numbers of submissions keyed by course module ID.
     */
    public static function new_submissions(array $courses, period $period, array $cmids): array {
        global $CFG, $DB, $USER;
        $userid = (int)$USER->id;
        $since = $period->since;
        $now = $period->now;
        $courses = array_slice($courses, 0, 8, true);
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $rows = [];
        if (!$courses) {
            return $rows;
        }
        // Find assignments with a submission in this window first, so quiet ones need no query of their own.
        [$coursein, $recentparams] = $DB->get_in_or_equal(array_column($courses, 'id'), SQL_PARAMS_NAMED, 'subc');
        $recent = $DB->get_records_sql_menu(
            "SELECT a.id, a.course
               FROM {assign} a
              WHERE a.course $coursein AND EXISTS (
                    SELECT 1
                      FROM {assign_submission} s
                     WHERE s.assignment = a.id AND s.userid > 0 AND s.status = 'submitted' AND s.latest = 1
                           AND s.timemodified > :since AND s.timemodified <= :now
              )",
            $recentparams + ['since' => $since, 'now' => $now]
        );
        foreach ($courses as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('assign') as $cm) {
                if (
                    !isset($recent[$cm->instance]) || !in_array((int)$cm->id, $cmids, true)
                        || !$cm->visible || !$cm->uservisible || !empty($cm->deletioninprogress)
                        || !has_capability('mod/assign:grade', $cm->context)
                ) {
                    continue;
                }
                $groups = [];
                if (
                    (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS
                        && !has_capability('moodle/site:accessallgroups', $cm->context)
                ) {
                    $groups = array_keys(groups_get_activity_allowed_groups($cm));
                    if (!$groups) {
                        continue;
                    }
                }
                $assign = new \assign($cm->context, $cm, $course);
                $instance = $assign->get_instance();
                $usersjoin = get_enrolled_with_capabilities_join($cm->context, '', 'mod/assign:submit', $groups ?: 0, true);
                $allocjoin = '';
                $unmarked = '';
                $params = ['aid' => $cm->instance, 'since' => $since, 'now' => $now] + $usersjoin->params;
                if (!empty($instance->markingallocation)) {
                    [$allocjoin, $markerparams] = self::allocation_join($userid);
                    [$unmarked, $markparams] = self::unmarked_condition($assign, $userid);
                    $params += $markerparams + $markparams;
                }
                $count = $DB->count_records_sql(
                    "SELECT COUNT(DISTINCT s.userid)
                       FROM {assign_submission} s
                       JOIN {user} u ON u.id = s.userid
                       {$usersjoin->joins}
                       $allocjoin
                  LEFT JOIN {assign_grades} ag ON ag.assignment = s.assignment AND ag.userid = s.userid
                            AND ag.attemptnumber = s.attemptnumber AND ag.grade IS NOT NULL
                            AND ag.grade >= 0 AND ag.timemodified >= s.timemodified
                      WHERE s.assignment = :aid AND s.status = 'submitted' AND s.latest = 1
                            AND s.timemodified > :since AND s.timemodified <= :now
                            AND {$usersjoin->wheres} AND ag.id IS NULL
                            $unmarked",
                    $params
                );
                if ($count > 0) {
                    $rows[$cm->id] = $count;
                }
            }
        }
        return $rows;
    }

    /**
     * Join that keeps the submissions, with the alias s, of the learners allocated to one marker.
     *
     * Moodle 5.2 moved the markers to a table of their own, and 5.3 added optional markers, who count once enabled.
     *
     * @param int $userid Marker's user ID.
     * @return array SQL join and its parameters.
     */
    public static function allocation_join(int $userid): array {
        global $DB;
        static $columns = null;
        $columns ??= $DB->get_manager()->table_exists('assign_allocated_marker')
            ? array_keys($DB->get_columns('assign_allocated_marker'))
            : [];
        if (!$columns) {
            $join = 'JOIN {assign_user_flags} uf ON uf.assignment = s.assignment
                          AND uf.userid = s.userid AND uf.allocatedmarker = :marker';
        } else {
            $join = 'JOIN {assign_allocated_marker} am ON am.assignment = s.assignment
                          AND am.student = s.userid AND am.marker = :marker';
            if (in_array('optional', $columns, true)) {
                $join .= ' AND (am.optional = 0 OR am.enabled = 1)';
            }
        }
        return [$join, ['marker' => $userid]];
    }

    /**
     * Whether more than one marker can mark each submission, which Moodle 5.2 and later allow.
     *
     * @param \stdClass $instance Assignment record.
     * @return bool
     */
    public static function several_markers(\stdClass $instance): bool {
        return (int)($instance->markercount ?? 1) + (int)($instance->optionalmarkercount ?? 0) > 1;
    }

    /**
     * Condition that leaves out the submissions, with the alias s, that one of several markers has already marked.
     *
     * The grade stays empty until every marker is ready, or until someone enters it, so it does not show who has finished.
     * A submission that was changed after the mark has to be marked again.
     *
     * @param \assign $assign Assignment with marking allocation.
     * @param int $userid Marker's user ID.
     * @return array SQL condition that starts with AND, or an empty text for a single marker, and its parameters.
     */
    public static function unmarked_condition(\assign $assign, int $userid): array {
        if (!self::several_markers($assign->get_instance())) {
            return ['', []];
        }
        $params = ['markedby' => $userid];
        $finished = '';
        // From Moodle 5.3 a mark counts only once its marker has set it to complete.
        if (method_exists($assign, 'has_unfinished_marks')) {
            $finished = 'AND mk.workflowstate = :markcomplete';
            $params['markcomplete'] = ASSIGN_MARKING_WORKFLOW_STATE_READYFORREVIEW;
        }
        return ["AND NOT EXISTS (
                SELECT 1
                  FROM {assign_mark} mk
                  JOIN {assign_grades} mg ON mg.id = mk.gradeid
                 WHERE mg.assignment = s.assignment AND mg.userid = s.userid AND mg.attemptnumber = s.attemptnumber
                       AND mk.marker = :markedby AND mk.mark >= 0 AND mk.timemodified > s.timemodified $finished)", $params];
    }

    /**
     * Check whether the dashboard switch and Moodle module status permit displaying updates from this module.
     *
     * @param string $modname Activity module name without prefix.
     * @param \stdClass $config Plugin configuration object.
     * @return bool
     */
    private static function source_enabled(string $modname, \stdClass $config): bool {
        $plugin = \core_plugin_manager::instance()->get_plugin_info('mod_' . $modname);
        if (!$plugin || !$plugin->is_enabled()) {
            return false;
        }
        return match ($modname) {
            'customcert' => !empty($config->showcertificates),
            'zoom' => !empty($config->showzoom) && zoom::configured(),
            'bigbluebuttonbn' => !empty($config->showbigbluebutton) && bigbluebutton::configured(),
            'checklist' => !empty($config->showchecklist) && checklist::configured(),
            'h5pactivity' => !empty($config->showh5p) && h5p::configured(),
            'questionnaire' => !empty($config->showquestionnaire) && questionnaire::configured(),
            default => true,
        };
    }

    /**
     * List the hidden grade categories of some courses.
     *
     * An item that was moved into a hidden category does not carry the hidden mark itself.
     *
     * @param int[] $courseids Course IDs.
     * @param int $now Current Unix timestamp.
     * @return int[] Category IDs.
     */
    public static function hidden_categories(array $courseids, int $now): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'upgh');
        $categories = $DB->get_records_select_menu('grade_categories', "courseid $in AND hidden <> 0", $params, '', 'id, hidden');
        return array_keys(array_filter($categories, static fn($flag): bool => self::is_hidden((int)$flag, $now)));
    }

    /**
     * Whether a grade category is one of these, or inside one of them.
     *
     * @param string $path Path of the category.
     * @param int[] $categoryids Category IDs.
     * @return bool
     */
    public static function in_category(string $path, array $categoryids): bool {
        return (bool)array_intersect(explode('/', trim($path, '/')), $categoryids);
    }

    /**
     * Interpret Moodle's hidden flag (0 = visible, 1 = hidden, >1 = hidden until timestamp).
     *
     * @param int $flag Stored hidden flag or timestamp.
     * @param int $now Current Unix timestamp.
     * @return bool
     */
    private static function is_hidden(int $flag, int $now): bool {
        return $flag === 1 || ($flag > 1 && $flag > $now);
    }

    /**
     * Decode JSON or serialized legacy log event payloads safely without object instantiation.
     *
     * @param string|null $raw Raw log event 'other' column value.
     * @return array
     */
    private static function decode_other(?string $raw): array {
        if ($raw === null || $raw === '') {
            return [];
        }
        if ($raw[0] === '{' || $raw[0] === '[') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        if (str_starts_with($raw, 'a:')) {
            $decoded = @unserialize_array($raw);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
