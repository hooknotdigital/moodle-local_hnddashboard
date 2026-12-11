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
 * Read-only adapter for the optional Level Up XP block (block_xp).
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use block_xp\di;
use block_xp\local\course_world;
use block_xp\local\xp\level_with_name;
use block_xp\local\xp\state;

/**
 * Read personal Level Up XP level and next-level distance in the configured course or site scope.
 */
final class xp {
    /** Minimum tested block_xp 21.1 build. */
    public const VERSION = 2026100302;

    /** Maximum course XP entries surfaced in one card. */
    private const CARD_LIMIT = 5;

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
                di::class => ['get'],
                course_world::class => ['get_access_permissions', 'get_store', 'get_levels_info', 'get_config'],
                state::class => ['get_level', 'get_total_xp_in_level', 'get_xp_in_level', 'get_xp'],
                \block_xp\local\xp\state_with_presence::class => ['is_present'],
                \block_xp\local\xp\level::class => ['get_level'],
                level_with_name::class => ['get_name'],
                \block_xp\local\xp\levels_info::class => ['get_count'],
                \block_xp\local\permission\access_permissions::class => ['can_access'],
                \block_xp\local\xp\state_store::class => ['get_state'],
                \block_xp\local\config\config::class => ['get'],
                \block_xp\local\block\course_world_instance_finder::class => ['get_instances_in_context'],
                \block_xp\local\factory\course_world_factory::class => ['get_world'],
                \block_xp\local\factory\world_navigator_factory::class => ['get_navigator_for_world'],
                \block_xp\local\navigation\navigator::class => ['get_url'],
                \block_xp\local\routing\url::class => ['get_compatible_url'],
            ],
        ];
    }

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('block_xp', self::VERSION);
    }

    /**
     * Return learner personal level rows across either site scope or up to eight recent courses.
     *
     * @param array $courses Learner course records.
     * @param string $view Active workspace key.
     * @return array
     */
    public static function summary(array $courses, string $view): array {
        if ($view !== 'student' || !self::configured()) {
            return [];
        }
        $scope = (int)di::get('config')->get('context');
        if ($scope === CONTEXT_SYSTEM) {
            return self::site_summary();
        }
        if (!$courses) {
            return [];
        }
        return self::course_summary(array_slice($courses, 0, 8, true));
    }

    /**
     * Read personal site-wide level when Level Up XP runs in system context.
     *
     * @return array
     */
    private static function site_summary(): array {
        global $USER;
        if (!self::has_visible_site_block()) {
            return [];
        }
        $world = di::get('course_world_factory')->get_world(SITEID);
        if (!$world->get_access_permissions()->can_access((int)$USER->id)) {
            return [];
        }
        $state = $world->get_store()->get_state((int)$USER->id);
        if (!$state->is_present()) {
            return [];
        }
        return [
            'title' => get_string('block_xp', 'local_hnddashboard'),
            'items' => [self::build_item($world, $state, null)],
        ];
    }

    /**
     * Read per-course personal levels independently without merging totals across courses.
     *
     * @param array $courses Learner course records.
     * @return array
     */
    private static function course_summary(array $courses): array {
        global $USER;
        $visible = self::visible_course_blocks($courses);
        if (!$visible) {
            return [];
        }
        $factory = di::get('course_world_factory');
        $items = [];
        foreach ($courses as $course) {
            $courseid = (int)$course->id;
            if (empty($visible[$courseid])) {
                continue;
            }
            $world = $factory->get_world($courseid);
            if (!$world->get_access_permissions()->can_access((int)$USER->id)) {
                continue;
            }
            $state = $world->get_store()->get_state((int)$USER->id);
            if (!$state->is_present()) {
                continue;
            }
            $items[] = self::build_item($world, $state, $course);
            if (count($items) === self::CARD_LIMIT) {
                break;
            }
        }
        if (!$items) {
            return [];
        }
        return [
            'title' => get_string('block_xp', 'local_hnddashboard'),
            'items' => $items,
        ];
    }

    /**
     * Confirm at least one visible site or default-dashboard Level Up XP block is accessible.
     *
     * @return bool
     */
    private static function has_visible_site_block(): bool {
        $candidates = di::get('course_world_block_instance_checker')
            ->get_instances_in_context('xp', \context_system::instance());
        if (!$candidates) {
            return false;
        }
        $instances = [];
        foreach ($candidates as $block) {
            if (!empty($block->context) && has_capability('moodle/block:view', $block->context) && !empty($block->instance)) {
                $instances[(int)$block->instance->id] = $block->instance;
            }
        }
        if (!$instances) {
            return false;
        }
        $posbyblock = self::block_positions_map(array_keys($instances));
        foreach ($instances as $instance) {
            if (self::instance_visible_in_context($instance, $posbyblock[(int)$instance->id] ?? [])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return course IDs that contain at least one visible permitted block_xp block.
     *
     * @param array $courses Learner course records.
     * @return array
     */
    private static function visible_course_blocks(array $courses): array {
        global $DB;
        $contextmap = [];
        foreach ($courses as $course) {
            $contextmap[(int)\context_course::instance($course->id)->id] = (int)$course->id;
        }
        if (!$contextmap) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($contextmap), SQL_PARAMS_NAMED, 'xpctx');
        $params['blockname'] = 'xp';
        $instances = $DB->get_records_select(
            'block_instances',
            "blockname = :blockname AND parentcontextid $in",
            $params,
            'id ASC',
            'id, parentcontextid, pagetypepattern'
        );
        if (!$instances) {
            return [];
        }
        $posbyblock = self::block_positions_map(array_keys($instances), 'course-view-%');
        $visible = [];
        foreach ($instances as $instance) {
            if ($instance->pagetypepattern !== '*' && !str_starts_with($instance->pagetypepattern, 'course-')) {
                continue;
            }
            $blockcontext = \context_block::instance((int)$instance->id, IGNORE_MISSING);
            if (!$blockcontext || !has_capability('moodle/block:view', $blockcontext)) {
                continue;
            }
            if (!self::instance_visible_in_context($instance, $posbyblock[(int)$instance->id] ?? [])) {
                continue;
            }
            $visible[$contextmap[(int)$instance->parentcontextid]] = true;
        }
        return $visible;
    }

    /**
     * Fetch block_positions rows keyed by blockinstanceid.
     *
     * @param array $instanceids Block instance IDs.
     * @param string|null $pagelike Optional SQL LIKE pattern for pagetype.
     * @return array
     */
    private static function block_positions_map(array $instanceids, ?string $pagelike = null): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED, 'xpbi');
        $select = "blockinstanceid $in";
        if ($pagelike !== null) {
            $params['pagetype'] = $pagelike;
            $select .= ' AND ' . $DB->sql_like('pagetype', ':pagetype', false);
        }
        $positions = $DB->get_records_select(
            'block_positions',
            $select,
            $params,
            'id ASC',
            'id, blockinstanceid, contextid, visible'
        );
        $byblock = [];
        foreach ($positions as $pos) {
            $byblock[(int)$pos->blockinstanceid][] = $pos;
        }
        return $byblock;
    }

    /**
     * Evaluate block_positions visibility within the block's parent context.
     *
     * @param \stdClass $instance Block instance record.
     * @param array $positions Position records for that block instance.
     * @return bool
     */
    private static function instance_visible_in_context(\stdClass $instance, array $positions): bool {
        $matching = array_values(array_filter(
            $positions,
            static fn(\stdClass $pos): bool => (int)$pos->contextid === (int)$instance->parentcontextid
        ));
        if (!$matching) {
            return true;
        }
        foreach ($matching as $pos) {
            if ((int)$pos->visible !== 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Format personal level, points to next level and safe navigation link for one world.
     *
     * @param course_world $world Level Up XP world instance.
     * @param state $state Learner XP state.
     * @param \stdClass|null $course Course record, or null in site scope.
     * @return array
     */
    private static function build_item(course_world $world, state $state, ?\stdClass $course): array {
        $level = $state->get_level();
        $levelnum = (int)$level->get_level();
        $maxlevel = (int)$world->get_levels_info()->get_count();
        $togo = $levelnum >= $maxlevel ? 0 : max(0, (int)$state->get_total_xp_in_level() - (int)$state->get_xp_in_level());
        $progress = $levelnum >= $maxlevel
            ? get_string('xptoplevel', 'local_hnddashboard')
            : get_string('xptonextlevel', 'local_hnddashboard', $togo);
        $levelname = $level instanceof level_with_name ? trim((string)$level->get_name()) : '';
        $detail = $levelname !== '' ? $levelname . ' · ' . $progress : $progress;
        $coursename = $course
            ? html_to_text(format_string($course->fullname, true, ['context' => \context_course::instance($course->id)]), 0, false)
            : '';
        $name = $course
            ? get_string('xpitem', 'local_hnddashboard', $coursename)
            : get_string('xpsiteitem', 'local_hnddashboard');
        return [
            'name' => $name,
            'course' => $coursename,
            'detail' => $detail,
            'status' => get_string('xplevel', 'local_hnddashboard', $levelnum),
            'url' => self::target_url($world, $course),
            'level' => $levelnum,
            'xp' => (int)$state->get_xp(),
            'xptonext' => $togo,
            'scope' => $course ? 'course' : 'site',
        ];
    }

    /**
     * Resolve the most helpful Level Up XP destination the learner is permitted to open.
     *
     * @param course_world $world Level Up XP world instance.
     * @param \stdClass|null $course Course record, or null in site scope.
     * @return string
     */
    private static function target_url(course_world $world, ?\stdClass $course): string {
        $config = $world->get_config();
        $navigator = di::get('world_navigator_factory')->get_navigator_for_world($world);
        if (!empty($config->get('enableinfos'))) {
            return $navigator->get_url('infos')->get_compatible_url()->out(false);
        }
        if (!empty($config->get('enableladder'))) {
            return $navigator->get_url('ladder')->get_compatible_url()->out(false);
        }
        if ($course) {
            return (new \core\url('/course/view.php', ['id' => $course->id]))->out(false);
        }
        return '';
    }
}
