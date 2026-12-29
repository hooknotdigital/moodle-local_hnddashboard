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
 * Read-only adapter for the optional Checklist activity.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Read required items and pending teacher sign-offs within the signed-in user's scope.
 */
final class checklist {
    /** Minimum tested mod_checklist 4.1.0.9 build. */
    public const VERSION = 2026092500;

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
                'checklist' => ['id', 'course', 'name', 'teacheredit'],
                'checklist_item' => [
                    'id', 'checklist', 'userid', 'displaytext', 'position',
                    'itemoptional', 'duetime', 'hidden', 'groupingid',
                ],
                'checklist_check' => ['id', 'item', 'userid', 'usertimestamp', 'teachermark'],
            ],
            'classes' => [],
        ];
    }

    /** Student-only marking mode in mod_checklist. */
    private const MARK_STUDENT = 0;

    /** Combined student and teacher marking mode in mod_checklist. */
    private const MARK_BOTH = 2;

    /** Required checklist item flag in mod_checklist. */
    private const OPTIONAL_NO = 0;

    /** Visible checklist item flag in mod_checklist. */
    private const HIDDEN_NO = 0;

    /** Undecided teacher sign-off mark in mod_checklist. */
    private const TEACHERMARK_UNDECIDED = 0;

    /** How long an overdue item stays in front of the items without a date. */
    private const OVERDUE_WINDOW = 4 * WEEKSECS;

    /** Checklists listed. */
    private const CARD_LIMIT = 5;

    /** Approved teacher sign-off mark in mod_checklist. */
    private const TEACHERMARK_YES = 1;

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_checklist', self::VERSION);
    }

    /**
     * Return summary rows and any next required learner item across eight recent courses.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $now Current Unix timestamp.
     * @param int|null $until Latest due date to highlight, or null for seven days ahead.
     * @return array
     */
    public static function summary(array $courses, string $view, int $now, ?int $until = null): array {
        if (!$courses || !self::configured()) {
            return [];
        }
        $recent = array_slice($courses, 0, 8, true);
        if ($view === 'teacher') {
            return self::teacher_summary($recent);
        }
        return self::student_summary($recent, $now, $until ?? $now + WEEKSECS);
    }

    /**
     * Compute required items outstanding and next due item for the signed-in learner.
     *
     * @param array $courses Learner course records.
     * @param int $now Current Unix timestamp.
     * @param int $horizon Latest due date to highlight.
     * @return array
     */
    private static function student_summary(array $courses, int $now, int $horizon): array {
        global $DB, $USER;
        $modules = [];
        foreach ($courses as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('checklist') as $cm) {
                if ($cm->visible && $cm->uservisible && has_capability('mod/checklist:updateown', $cm->context)) {
                    $modules[(int)$cm->instance] = [$course, $cm];
                }
            }
        }
        if (!$modules) {
            return [];
        }
        $records = $DB->get_records_list('checklist', 'id', array_keys($modules), '', 'id, course, name, teacheredit');
        $items = self::shared_required_items(array_keys($records));
        if (!$items) {
            return [];
        }
        $checks = self::user_checks((int)$USER->id, array_keys($items));
        $bychecklist = [];
        foreach ($items as $item) {
            $bychecklist[(int)$item->checklist][] = $item;
        }
        $usergroups = [];
        $rows = [];
        $priority = null;
        $today = usergetmidnight($now);
        foreach ($modules as $instanceid => [$course, $cm]) {
            if (empty($records[$instanceid]) || empty($bychecklist[$instanceid])) {
                continue;
            }
            $record = $records[$instanceid];
            $teacherrequired = (int)$record->teacheredit !== self::MARK_STUDENT;
            $courseid = (int)$course->id;
            $total = 0;
            $remaining = 0;
            $firstpending = null;
            $dated = null;
            foreach ($bychecklist[$instanceid] as $item) {
                $groupingid = (int)$item->groupingid;
                if ($groupingid > 0) {
                    $usergroups[$courseid] ??= groups_get_user_groups($courseid, $USER->id);
                    if (empty($usergroups[$courseid][$groupingid])) {
                        continue;
                    }
                }
                $total++;
                $check = $checks[(int)$item->id] ?? null;
                $done = $teacherrequired
                    ? ((int)($check->teachermark ?? 0) === self::TEACHERMARK_YES)
                    : ((int)($check->usertimestamp ?? 0) > 0);
                if ($done) {
                    continue;
                }
                $remaining++;
                $due = (int)$item->duetime;
                if ($due > 0 && $due >= $today - self::OVERDUE_WINDOW && $due <= $horizon) {
                    if ($dated === null || self::rank($due, $today) < self::rank((int)$dated->duetime, $today)) {
                        $dated = $item;
                    }
                }
                // Without a date to go by, the first item in the list comes next. Those with a date have their own time.
                if ($firstpending === null || ($due === 0 && (int)$firstpending->duetime > 0)) {
                    $firstpending = $item;
                }
            }
            if ($total === 0) {
                continue;
            }
            $name = html_to_text($cm->get_formatted_name(), 0, false);
            $coursename = self::course_name($course);
            $url = (new \core\url('/mod/checklist/view.php', ['id' => $cm->id]))->out(false);
            $highlighted = $dated ?? $firstpending;
            $detail = '';
            if ($highlighted) {
                $itemtext = shorten_text(html_to_text(format_string($highlighted->displaytext, true, [
                    'context' => $cm->context,
                ]), 0, false), 90);
                $detail = (int)$highlighted->duetime > 0
                    ? get_string('checklistitemdue', 'local_hnddashboard', (object)[
                        'item' => $itemtext,
                        'date' => dashboard::format_date((int)$highlighted->duetime, $now, false),
                    ])
                    : $itemtext;
            }
            $rows[] = [
                'name' => $name,
                'course' => $coursename,
                'remaining' => $remaining,
                'total' => $total,
                'detail' => $detail,
                'url' => $url,
            ];
            if ($highlighted) {
                $due = $dated ? (int)$dated->duetime : 0;
                $candidate = [
                    'name' => html_to_text(format_string($highlighted->displaytext, true, ['context' => $cm->context]), 0, false),
                    'course' => $coursename,
                    'checklist' => $name,
                    'due' => $due,
                    'meta' => $due > 0
                        ? get_string('checklistprioritydue', 'local_hnddashboard', (object)[
                            'course' => $coursename,
                            'checklist' => $name,
                            'date' => dashboard::format_date($due, $now, false),
                        ])
                        : get_string('checklistpriorityitem', 'local_hnddashboard', (object)[
                            'course' => $coursename,
                            'checklist' => $name,
                            'remaining' => $remaining,
                        ]),
                    'url' => $url,
                ];
                if ($priority === null || self::rank($due, $today) < self::rank($priority['due'], $today)) {
                    $priority = $candidate;
                }
            }
        }
        return self::pack($rows, 'remaining', $priority);
    }

    /**
     * Order items by what to do next: the nearest date from today on, then the latest overdue one, then no date.
     *
     * @param int $due Due date, or 0 when there is none.
     * @param int $today Start of today.
     * @return int[] Comparable rank, lowest first.
     */
    private static function rank(int $due, int $today): array {
        return match (true) {
            $due === 0 => [2, 0],
            $due >= $today => [0, $due],
            default => [1, -$due],
        };
    }

    /**
     * Count pending teacher sign-offs across teacher-marked checklists in permitted groups.
     *
     * @param array $courses Teacher course records.
     * @return array
     */
    private static function teacher_summary(array $courses): array {
        global $DB, $USER;
        $modules = [];
        foreach ($courses as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('checklist') as $cm) {
                if (!$cm->visible || !$cm->uservisible || !has_capability('mod/checklist:updateother', $cm->context)) {
                    continue;
                }
                if (
                    !has_capability('mod/checklist:viewreports', $cm->context) &&
                        !has_capability('mod/checklist:viewmenteereports', $cm->context)
                ) {
                    continue;
                }
                $modules[(int)$cm->instance] = [$course, $cm];
            }
        }
        if (!$modules) {
            return [];
        }
        $records = $DB->get_records_list('checklist', 'id', array_keys($modules), '', 'id, course, name, teacheredit');
        $teachermarked = array_filter($records, static fn($r): bool => (int)$r->teacheredit !== self::MARK_STUDENT);
        if (!$teachermarked) {
            return [];
        }
        $items = self::shared_required_items(array_keys($teachermarked));
        if (!$items) {
            return [];
        }
        $bychecklist = [];
        foreach ($items as $item) {
            $bychecklist[(int)$item->checklist][] = $item;
        }
        $rows = [];
        foreach ($modules as $instanceid => [$course, $cm]) {
            if (empty($teachermarked[$instanceid]) || empty($bychecklist[$instanceid])) {
                continue;
            }
            $learners = self::eligible_learners($cm, $course);
            if (!$learners || !($everyone = self::count_learners($learners, 0))) {
                continue;
            }
            $itemids = array_map(static fn($item): int => (int)$item->id, $bychecklist[$instanceid]);
            if ((int)$teachermarked[$instanceid]->teacheredit === self::MARK_BOTH) {
                $pending = self::count_checks($learners, $itemids, 'c.teachermark = :undecided AND c.usertimestamp > 0');
            } else {
                // Each learner is waiting for each item, apart from those that are decided.
                $pending = -self::count_checks($learners, $itemids, 'c.teachermark <> :undecided');
                $members = [0 => $everyone];
                foreach ($bychecklist[$instanceid] as $item) {
                    $groupingid = (int)$item->groupingid;
                    $pending += $members[$groupingid] ??= self::count_learners($learners, $groupingid);
                }
            }
            $rows[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => self::course_name($course),
                'pending' => $pending,
                'detail' => '',
                'url' => (new \core\url('/mod/checklist/report.php', ['id' => $cm->id]))->out(false),
            ];
        }
        return self::pack($rows, 'pending', null);
    }

    /**
     * Fetch shared visible required items only, excluding optional items, headings and personal student items.
     *
     * @param array $checklistids Checklist instance IDs.
     * @return array
     */
    private static function shared_required_items(array $checklistids): array {
        global $DB;
        if (!$checklistids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($checklistids, SQL_PARAMS_NAMED, 'chklist');
        $params += ['owner' => 0, 'opt' => self::OPTIONAL_NO, 'vis' => self::HIDDEN_NO];
        return $DB->get_records_select(
            'checklist_item',
            "checklist $in AND userid = :owner AND itemoptional = :opt AND hidden = :vis",
            $params,
            'position ASC, id ASC',
            'id, checklist, displaytext, duetime, groupingid'
        );
    }

    /**
     * Fetch check marks for one learner indexed by item id.
     *
     * @param int $userid Learner user ID.
     * @param array $itemids Checklist item IDs.
     * @return array
     */
    private static function user_checks(int $userid, array $itemids): array {
        global $DB;
        if (!$itemids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'chkitem');
        $params['userid'] = $userid;
        $records = $DB->get_records_select(
            'checklist_check',
            "userid = :userid AND item $in",
            $params,
            '',
            'id, item, usertimestamp, teachermark'
        );
        $byitem = [];
        foreach ($records as $record) {
            $byitem[(int)$record->item] = $record;
        }
        return $byitem;
    }

    /**
     * Count the learners who have an item.
     *
     * @param \core\dml\sql_join $learners Learners this teacher may see, with the alias u.
     * @param int $groupingid Grouping that limits the item, or 0 when it is for everyone.
     * @return int
     */
    private static function count_learners(\core\dml\sql_join $learners, int $groupingid): int {
        global $DB;
        $params = $learners->params;
        $limit = '';
        if ($groupingid) {
            $limit = 'AND ' . self::in_grouping(':chkgrouping', 'u.id');
            $params['chkgrouping'] = $groupingid;
        }
        return $DB->count_records_sql(
            "SELECT COUNT(DISTINCT u.id)
               FROM {user} u
               {$learners->joins}
              WHERE {$learners->wheres} $limit",
            $params
        );
    }

    /**
     * Count the marks on these items that meet a condition, once for each learner and item.
     *
     * @param \core\dml\sql_join $learners Learners this teacher may see, with the alias u.
     * @param int[] $itemids Checklist item IDs.
     * @param string $condition Condition on the marks, with the alias c and the parameter undecided.
     * @return int
     */
    private static function count_checks(\core\dml\sql_join $learners, array $itemids, string $condition): int {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'chkitem');
        $grouping = self::in_grouping('i.groupingid', 'u.id');
        return $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM (
                    SELECT DISTINCT c.item, c.userid
                      FROM {checklist_check} c
                      JOIN {checklist_item} i ON i.id = c.item
                      JOIN {user} u ON u.id = c.userid
                      {$learners->joins}
                     WHERE c.item $in AND $condition AND {$learners->wheres}
                           AND (COALESCE(i.groupingid, 0) = 0 OR $grouping)
                    ) marks",
            $params + $learners->params + ['undecided' => self::TEACHERMARK_UNDECIDED]
        );
    }

    /**
     * Condition for members of a grouping.
     *
     * @param string $groupingid SQL for the grouping ID.
     * @param string $userid SQL for the user ID.
     * @return string
     */
    private static function in_grouping(string $groupingid, string $userid): string {
        return "EXISTS (SELECT 1
                          FROM {groupings_groups} chkgg
                          JOIN {groups_members} chkgm ON chkgm.groupid = chkgg.groupid
                         WHERE chkgg.groupingid = $groupingid AND chkgm.userid = $userid)";
    }

    /**
     * Find the active learners permitted under separate-group and mentee report boundaries.
     *
     * @param \cm_info $cm Checklist course module info.
     * @param \stdClass $course Course record.
     * @return \core\dml\sql_join|null Joins and conditions on users with the alias u, or null when there can be none.
     */
    private static function eligible_learners(\cm_info $cm, \stdClass $course): ?\core\dml\sql_join {
        global $USER;
        $groups = [];
        if (
            (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS &&
                !has_capability('moodle/site:accessallgroups', $cm->context)
        ) {
            $groups = array_keys(groups_get_all_groups($course->id, $USER->id, $cm->groupingid, 'g.id'));
            if (!$groups) {
                return null;
            }
        }
        $learners = get_enrolled_with_capabilities_join($cm->context, '', 'mod/checklist:updateown', $groups, true);
        if ($learners->cannotmatchanyrows) {
            return null;
        }
        if (
            !has_capability('mod/checklist:viewreports', $cm->context) &&
                has_capability('mod/checklist:viewmenteereports', $cm->context)
        ) {
            $learners->wheres .= ' AND u.id IN (SELECT chkctx.instanceid
                                                  FROM {role_assignments} chkra
                                                  JOIN {context} chkctx ON chkctx.id = chkra.contextid
                                                 WHERE chkctx.contextlevel = :chklevel AND chkra.userid = :chkmentor)';
            $learners->params += ['chklevel' => CONTEXT_USER, 'chkmentor' => $USER->id];
        }
        return $learners;
    }

    /**
     * Build the card, with the checklists that still need something first.
     *
     * @param array $rows Checklist summary rows.
     * @param string $open Field that counts what is open: 'remaining' for learners, 'pending' for teachers.
     * @param array|null $priority Optional highlighted due item for learners.
     * @return array
     */
    private static function pack(array $rows, string $open, ?array $priority): array {
        usort($rows, static fn(array $a, array $b): int => ($b[$open] > 0) <=> ($a[$open] > 0));
        $card = $rows ? [
            'title' => get_string($open === 'remaining' ? 'mychecklists' : 'checklistsignoffstitle', 'local_hnddashboard'),
            'items' => array_slice($rows, 0, self::CARD_LIMIT),
            'total' => count($rows),
            'open' => array_sum(array_column($rows, $open)),
        ] : [];
        return ['card' => $card, 'priority' => $priority];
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
