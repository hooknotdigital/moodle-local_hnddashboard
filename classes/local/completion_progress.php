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
 * Read-only adapter for the optional Completion Progress block.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use block_completion_progress\completion_progress as provider;
use block_completion_progress\defaults;

/**
 * Read deduplicated course Completion Progress state and next accessible actions.
 */
final class completion_progress {
    /** Minimum tested block_completion_progress v2026101200 build. */
    public const VERSION = 2026101200;

    /**
     * Declare provider build and API dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::VERSION,
            'tables' => [],
            'classes' => [
                provider::class => [
                    'for_user', 'for_block_instance', 'has_visible_activities', 'get_block_config',
                    'get_completions', 'get_visible_activities', 'has_activities', 'get_activities',
                ],
                defaults::class => [],
            ],
        ];
    }

    /** Show up to this many primary rows before grouping extras in-place. */
    private const VISIBLE_LIMIT = 3;

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('block_completion_progress', self::VERSION);
    }

    /**
     * Return Completion Progress summary rows for the displayed courses card.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int|null $now Current Unix timestamp, or null to read the Moodle clock.
     * @return array
     */
    public static function summary(array $courses, string $view, ?int $now = null): array {
        global $CFG;
        if (!$courses || empty($CFG->enablecompletion) || !self::configured()) {
            return [];
        }
        require_once($CFG->libdir . '/completionlib.php');
        $now ??= \core\di::get(\core\clock::class)->time();
        return $view === 'teacher' ? self::teacher_summary($courses) : self::student_summary($courses, $now);
    }

    /**
     * Deduplicate tracked items across course blocks and pick each course's next accessible activity.
     *
     * @param array $courses Learner course records.
     * @param int $now Current Unix timestamp.
     * @return array
     */
    private static function student_summary(array $courses, int $now): array {
        global $USER;
        [$blocksbycourse, $completions] = self::course_blocks($courses);
        if (!$blocksbycourse) {
            return [];
        }
        $primary = [];
        $extras = [];
        $coursepos = 0;
        foreach ($courses as $course) {
            $courseid = (int)$course->id;
            if (empty($blocksbycourse[$courseid]) || !$completions[$courseid]->is_tracked_user($USER->id)) {
                continue;
            }
            $coursecontext = \context_course::instance($courseid);
            $accessibleblocks = self::filter_course_blocks(
                $blocksbycourse[$courseid],
                $courseid,
                $coursecontext,
                'block/completion_progress:showbar'
            );
            if (!$accessibleblocks) {
                continue;
            }
            $base = (new provider($course))->for_user($USER);
            $modinfo = get_fast_modinfo($course, $USER->id);
            $tracked = [];
            foreach ($accessibleblocks as $blockindex => $birec) {
                $progress = (clone $base)->for_block_instance($birec);
                if (!$progress->has_visible_activities()) {
                    continue;
                }
                $blockconfig = $progress->get_block_config();
                $orderbytime = ($blockconfig->orderby ?? defaults::ORDERBY) === provider::ORDERBY_TIME;
                $states = $progress->get_completions();
                foreach (array_values($progress->get_visible_activities()) as $itemindex => $activity) {
                    $cmid = (int)$activity->id;
                    $cm = $modinfo->get_cm($cmid);
                    $section = $cm->get_section_info();
                    $state = $states[$cmid] ?? COMPLETION_INCOMPLETE;
                    $submitted = $state === 'submitted';
                    $complete = !$submitted && in_array((int)$state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
                    $accessible = !$complete && !empty($activity->available) && $cm->visible && $cm->uservisible &&
                        $section->uservisible && ($cm->url instanceof \moodle_url);
                    $expected = (int)$activity->expected;
                    $sortkey = [
                        $submitted ? 1 : 0,
                        ($orderbytime && $expected > 0) ? 0 : 1,
                        $expected > 0 ? $expected : PHP_INT_MAX,
                        $blockindex,
                        $itemindex,
                    ];
                    if (!isset($tracked[$cmid]) || $sortkey < $tracked[$cmid]['sortkey']) {
                        $existing = $tracked[$cmid] ?? [];
                        $tracked[$cmid] = [
                            'cmid' => $cmid,
                            'name' => html_to_text($cm->get_formatted_name(), 0, false),
                            'url' => $cm->url instanceof \moodle_url ? $cm->url->out(false) : '',
                            'complete' => ($existing['complete'] ?? false) || $complete,
                            'submitted' => $submitted,
                            'accessible' => $accessible,
                            'expected' => $expected,
                            'timed' => $orderbytime && $expected > 0,
                            'sortkey' => $sortkey,
                        ];
                    }
                }
            }
            if (!$tracked) {
                continue;
            }
            $total = count($tracked);
            $done = count(array_filter($tracked, static fn(array $item): bool => $item['complete']));
            $pending = array_values(array_filter($tracked, static fn(array $item): bool => $item['accessible']));
            usort($pending, static fn(array $a, array $b): int => $a['sortkey'] <=> $b['sortkey']);
            $coursename = self::course_name($course, $coursecontext);
            if ($pending) {
                $next = array_shift($pending);
                $primary[] = [
                    'courseid' => $courseid,
                    'done' => $done,
                    'total' => $total,
                    'name' => $next['name'],
                    'url' => $next['url'],
                    'hasurl' => true,
                    'course' => $coursename,
                    'detail' => self::activity_detail($next, $now),
                    'status' => get_string('completionprogresscount', 'local_hnddashboard', ['done' => $done, 'total' => $total]),
                    'relevance' => [
                        0,
                        $next['submitted'] ? 1 : 0,
                        $next['timed'] ? 0 : 1,
                        $next['expected'] > 0 ? $next['expected'] : PHP_INT_MAX,
                        $coursepos,
                    ],
                ];
                foreach ($pending as $extra) {
                    $extras[] = [
                        'courseid' => $courseid,
                        'name' => $extra['name'],
                        'url' => $extra['url'],
                        'hasurl' => true,
                        'course' => $coursename,
                        'detail' => self::activity_detail($extra, $now),
                        'status' => '',
                    ];
                }
            } else if ($done === $total) {
                $primary[] = [
                    'courseid' => $courseid,
                    'done' => $done,
                    'total' => $total,
                    'name' => $total === 1
                        ? get_string('completionprogresscompleteone', 'local_hnddashboard')
                        : get_string('completionprogresscomplete', 'local_hnddashboard', $total),
                    'url' => '',
                    'hasurl' => false,
                    'course' => $coursename,
                    'detail' => '',
                    'status' => '',
                    'relevance' => [2, 0, 1, PHP_INT_MAX, $coursepos],
                ];
            } else {
                $primary[] = [
                    'courseid' => $courseid,
                    'done' => $done,
                    'total' => $total,
                    'name' => get_string('completionprogresslocked', 'local_hnddashboard'),
                    'url' => '',
                    'hasurl' => false,
                    'course' => $coursename,
                    'detail' => '',
                    'status' => get_string('completionprogresscount', 'local_hnddashboard', ['done' => $done, 'total' => $total]),
                    'relevance' => [1, 0, 1, PHP_INT_MAX, $coursepos],
                ];
            }
            $coursepos++;
        }
        if (!$primary) {
            return [];
        }
        usort($primary, static fn(array $a, array $b): int => $a['relevance'] <=> $b['relevance']);
        foreach ($primary as &$row) {
            unset($row['relevance']);
        }
        unset($row);
        return self::pack($primary, $extras, false);
    }

    /**
     * Return authorized block overview destinations for the signed-in teacher.
     *
     * @param array $courses Teacher course records.
     * @return array
     */
    private static function teacher_summary(array $courses): array {
        global $USER;
        [$blocksbycourse] = self::course_blocks($courses);
        if (!$blocksbycourse) {
            return [];
        }
        $rows = [];
        foreach ($courses as $course) {
            $courseid = (int)$course->id;
            if (empty($blocksbycourse[$courseid])) {
                continue;
            }
            $coursecontext = \context_course::instance($courseid);
            if (!has_capability('block/completion_progress:overview', $coursecontext)) {
                continue;
            }
            // Match separate-group report boundaries: omit if the teacher has no group in separate groups mode.
            if (
                (int)$course->groupmode === SEPARATEGROUPS &&
                    !has_capability('moodle/site:accessallgroups', $coursecontext) &&
                    !groups_get_all_groups($courseid, $USER->id)
            ) {
                continue;
            }
            $accessibleblocks = self::filter_course_blocks(
                $blocksbycourse[$courseid],
                $courseid,
                $coursecontext,
                'block/completion_progress:overview'
            );
            if (!$accessibleblocks) {
                continue;
            }
            $base = new provider($course);
            $coursename = self::course_name($course, $coursecontext);
            $coursecmids = [];
            $courserows = [];
            foreach ($accessibleblocks as $birec) {
                $progress = (clone $base)->for_block_instance($birec);
                if (!$progress->has_activities()) {
                    continue;
                }
                $activities = $progress->get_activities();
                foreach ($activities as $activity) {
                    $coursecmids[(int)$activity->id] = true;
                }
                $title = trim((string)($progress->get_block_config()->progressTitle ?? ''));
                $name = $title !== ''
                    ? html_to_text(format_string($title, true, ['context' => $coursecontext]), 0, false)
                    : get_string('completionprogressoverview', 'local_hnddashboard');
                $courserows[] = [
                    'courseid' => $courseid,
                    'blockcount' => count($activities),
                    'name' => $name,
                    'url' => (new \core\url('/blocks/completion_progress/overview.php', [
                        'instanceid' => $birec->id,
                        'courseid' => $courseid,
                    ]))->out(false),
                    'hasurl' => true,
                    'course' => $coursename,
                    'detail' => count($activities) === 1
                        ? get_string('completionprogressactivity', 'local_hnddashboard')
                        : get_string('completionprogressactivities', 'local_hnddashboard', count($activities)),
                    'status' => '',
                ];
            }
            if (!$courserows) {
                continue;
            }
            $uniquecount = count($coursecmids);
            foreach ($courserows as &$row) {
                $row['courseunique'] = $uniquecount;
                if (count($courserows) > 1) {
                    $row['status'] = get_string('completionprogresscoursetotal', 'local_hnddashboard', $uniquecount);
                }
            }
            unset($row);
            array_push($rows, ...$courserows);
        }
        return $rows ? self::pack($rows, [], true) : [];
    }

    /**
     * Load visible Completion Progress block instances for the displayed courses in two batched queries.
     *
     * @param array $courses Course records keyed by course ID.
     * @return array
     */
    private static function course_blocks(array $courses): array {
        global $DB;
        $contextmap = [];
        $completions = [];
        foreach ($courses as $course) {
            $info = new \completion_info($course);
            if ($info->is_enabled()) {
                $ctx = \context_course::instance($course->id);
                $contextmap[(int)$ctx->id] = (int)$course->id;
                $completions[(int)$course->id] = $info;
            }
        }
        if (!$contextmap) {
            return [[], []];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($contextmap), SQL_PARAMS_NAMED, 'cpctx');
        $params['blockname'] = 'completion_progress';
        $instances = $DB->get_records_select(
            'block_instances',
            "blockname = :blockname AND parentcontextid $in",
            $params,
            'defaultregion ASC, defaultweight ASC, id ASC',
            'id, parentcontextid, pagetypepattern, defaultregion, defaultweight, configdata'
        );
        if (!$instances) {
            return [[], []];
        }
        [$bin, $bparams] = $DB->get_in_or_equal(array_keys($instances), SQL_PARAMS_NAMED, 'cpbi');
        $bparams['pagetype'] = 'course-view-%';
        $positions = $DB->get_records_select(
            'block_positions',
            "blockinstanceid $bin AND " . $DB->sql_like('pagetype', ':pagetype', false),
            $bparams,
            'id ASC',
            'id, blockinstanceid, contextid, visible, region, weight'
        );
        $posbyblock = [];
        foreach ($positions as $pos) {
            $posbyblock[(int)$pos->blockinstanceid][] = $pos;
        }
        $bycourse = [];
        $sortmeta = [];
        foreach ($instances as $instance) {
            if ($instance->pagetypepattern !== '*' && !str_starts_with($instance->pagetypepattern, 'course-')) {
                continue;
            }
            $matching = array_values(array_filter(
                $posbyblock[(int)$instance->id] ?? [],
                static fn(\stdClass $pos): bool => (int)$pos->contextid === (int)$instance->parentcontextid
            ));
            $visible = 1;
            $region = $instance->defaultregion;
            $weight = (int)$instance->defaultweight;
            if ($matching) {
                $visible = 0;
                foreach ($matching as $pos) {
                    if ((int)$pos->visible !== 0) {
                        $visible = 1;
                        $region = $pos->region;
                        $weight = (int)$pos->weight;
                        break;
                    }
                }
            }
            if (!$visible) {
                continue;
            }
            $courseid = $contextmap[(int)$instance->parentcontextid];
            $bycourse[$courseid][] = $instance;
            $sortmeta[(int)$instance->id] = [$region, $weight, (int)$instance->id];
        }
        foreach ($bycourse as $courseid => &$list) {
            usort($list, static fn($a, $b): int => $sortmeta[(int)$a->id] <=> $sortmeta[(int)$b->id]);
        }
        unset($list);
        return [$bycourse, $completions];
    }

    /**
     * Filter a course's block instances to those permitted for the signed-in user.
     *
     * @param array $blocks Block instance records for one course.
     * @param int $courseid Course ID.
     * @param \context_course $coursecontext Course context.
     * @param string $capability Required block capability.
     * @return array
     */
    private static function filter_course_blocks(
        array $blocks,
        int $courseid,
        \context_course $coursecontext,
        string $capability
    ): array {
        $permitted = [];
        foreach ($blocks as $birec) {
            $blockcontext = \context_block::instance((int)$birec->id, IGNORE_MISSING);
            if (!$blockcontext || !has_capability($capability, $blockcontext)) {
                continue;
            }
            $config = !empty($birec->configdata)
                ? unserialize_object(base64_decode($birec->configdata))
                : new \stdClass();
            if (!self::matches_group($config->group ?? null, $courseid, $coursecontext)) {
                continue;
            }
            $permitted[] = $birec;
        }
        return $permitted;
    }

    /**
     * Match block_completion_progress group or grouping restriction rules.
     *
     * @param string|null $group Configured group or grouping restriction string.
     * @param int $courseid Course ID.
     * @param \context_course $coursecontext Course context.
     * @return bool
     */
    private static function matches_group(?string $group, int $courseid, \context_course $coursecontext): bool {
        global $USER;
        if (
            $group === null || $group === '' || $group === '0' ||
                has_capability('moodle/site:accessallgroups', $coursecontext)
        ) {
            return true;
        }
        if (str_starts_with($group, 'group-')) {
            $groupid = (int)substr($group, 6);
            return $groupid > 0 && groups_is_member($groupid, $USER->id);
        }
        if (str_starts_with($group, 'grouping-')) {
            $groupingid = (int)substr($group, 9);
            return $groupingid > 0 && !empty(groups_get_user_groups($courseid, $USER->id)[$groupingid]);
        }
        return false;
    }

    /**
     * Format optional status or target-date detail for an accessible tracked item.
     *
     * @param array $item Tracked item data array.
     * @param int $now Current Unix timestamp.
     * @return string
     */
    private static function activity_detail(array $item, int $now): string {
        if (!empty($item['submitted'])) {
            return get_string('completionprogresssubmitted', 'local_hnddashboard');
        }
        if (!empty($item['expected'])) {
            return get_string(
                'completionprogresstarget',
                'local_hnddashboard',
                dashboard::format_date((int)$item['expected'], $now, false)
            );
        }
        return '';
    }

    /**
     * Package the first rows and the remaining ones.
     *
     * @param array $primary Primary course rows.
     * @param array $extras Additional accessible items for expansion.
     * @param bool $teacher True when packaging teacher overview rows.
     * @return array
     */
    private static function pack(array $primary, array $extras, bool $teacher): array {
        $items = array_slice($primary, 0, self::VISIBLE_LIMIT);
        $more = array_merge(array_slice($primary, self::VISIBLE_LIMIT), $extras);
        return [
            'title' => get_string('block_completion_progress', 'local_hnddashboard'),
            'items' => $items,
            'moreitems' => $more,
        ];
    }

    /**
     * Plain text course name.
     *
     * @param \stdClass $course Course record.
     * @param \context_course $context Course context.
     * @return string
     */
    private static function course_name(\stdClass $course, \context_course $context): string {
        return html_to_text(format_string($course->fullname, true, ['context' => $context]), 0, false);
    }
}
