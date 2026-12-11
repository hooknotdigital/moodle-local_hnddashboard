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
 * Read-only adapter for core Moodle BigBlueButton activities (mod_bigbluebuttonbn).
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core\url;
use mod_bigbluebuttonbn\instance;
use mod_bigbluebuttonbn\local\config;

/**
 * Read permitted upcoming and live BigBlueButton sessions without remote server calls.
 */
final class bigbluebutton {
    /** Minimum tested core mod_bigbluebuttonbn build (Moodle 4.5 LTS). */
    public const VERSION = 2024100700;

    /** Latest tested core mod_bigbluebuttonbn build (Moodle 5.3.1). */
    public const TESTED_VERSION = 2026100500;

    /** Default window assumed for an open-ended scheduled room without a closing time. */
    private const OPENWINDOW = 2 * HOURSECS;

    /** Longest time a room counts as a class after it opens. One that stays open all term is not always the next thing to do. */
    private const LONGEST = DAYSECS;

    /**
     * Declare provider build, schema, and API dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::TESTED_VERSION,
            'tables' => [
                'bigbluebuttonbn' => ['id', 'course', 'name', 'type', 'openingtime', 'closingtime'],
            ],
            'classes' => [
                instance::class => [
                    'get_all_instances_in_course', 'get_cm', 'is_type_recordings_only', 'set_group_id',
                    'can_join', 'get_instance_var', 'user_can_force_join', 'user_must_wait_to_join',
                    'get_instance_id',
                ],
                config::class => ['get', 'server_credentials_invalid'],
            ],
        ];
    }

    /**
     * Return whether core BigBlueButton is installed, enabled, and meets adapter requirements.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return integrations::supports('mod_bigbluebuttonbn', self::VERSION);
    }

    /**
     * Return whether Moodle has non-default BigBlueButton service credentials configured.
     *
     * @return bool
     */
    public static function has_service_config(): bool {
        if (!self::enabled()) {
            return false;
        }
        $serverurl = trim((string)config::get('server_url'));
        $secret = trim((string)config::get('shared_secret'));
        return $serverurl !== '' && $secret !== '' && !config::server_credentials_invalid();
    }

    /**
     * Return whether BigBlueButton can be surfaced on dashboards.
     *
     * @return bool
     */
    public static function configured(): bool {
        return self::has_service_config();
    }

    /**
     * Return live and upcoming scheduled BigBlueButton sessions.
     *
     * @param array $courses Course records keyed by course ID.
     * @param int $now Current Unix timestamp.
     * @param int|null $until Latest start time to include, or null for seven days ahead.
     * @return array
     */
    public static function meetings(array $courses, int $now, ?int $until = null): array {
        global $USER;
        if (!$courses || !self::configured()) {
            return [];
        }
        $until ??= $now + WEEKSECS;
        $recent = array_slice($courses, 0, 8, true);
        $rows = [];
        foreach ($recent as $course) {
            if (!get_fast_modinfo($course)->get_instances_of('bigbluebuttonbn')) {
                continue;
            }
            foreach (instance::get_all_instances_in_course((int)$course->id) as $instance) {
                $cm = $instance->get_cm();
                if (!$cm->visible || !$cm->uservisible || $instance->is_type_recordings_only()) {
                    continue;
                }
                $groupid = 0;
                if (
                    (int)groups_get_activity_groupmode($cm) === SEPARATEGROUPS
                        && !has_capability('moodle/site:accessallgroups', $cm->context)
                ) {
                    $groups = groups_get_all_groups($course->id, $USER->id, $cm->groupingid, 'g.id');
                    if (!$groups) {
                        continue;
                    }
                    $groupid = (int)array_key_first($groups);
                }
                $instance->set_group_id($groupid);
                if (!$instance->can_join()) {
                    continue;
                }
                $start = (int)$instance->get_instance_var('openingtime');
                $closing = (int)$instance->get_instance_var('closingtime');
                if ($start <= 0 || ($closing > 0 && $closing < $start)) {
                    continue;
                }
                $end = $closing > 0 ? min($closing, $start + self::LONGEST) : $start + self::OPENWINDOW;
                if ($end <= $now || $start > $until) {
                    continue;
                }
                $open = $start <= $now;
                $waiting = $open && !$instance->user_can_force_join() && $instance->user_must_wait_to_join();
                $live = $open && !$waiting;
                if ($waiting) {
                    $status = get_string('bbbwaitmoderator', 'local_hnddashboard');
                } else if ($live) {
                    $status = get_string('zoomlive', 'local_hnddashboard');
                } else {
                    $status = get_string('zoomscheduled', 'local_hnddashboard');
                }
                $rows[] = [
                    'id' => (int)$instance->get_instance_id(),
                    'cmid' => (int)$cm->id,
                    'courseid' => (int)$course->id,
                    'provider' => 'bigbluebutton',
                    'providerrank' => 1,
                    'source' => get_string('liveclassbbb', 'local_hnddashboard'),
                    'name' => html_to_text($cm->get_formatted_name(), 0, false),
                    'course' => html_to_text(format_string($course->fullname, true, [
                        'context' => \context_course::instance($course->id),
                    ]), 0, false),
                    'start' => $start,
                    'end' => $end,
                    'time' => dashboard::format_date($start, $now),
                    'live' => $live,
                    'waiting' => $waiting,
                    'status' => $status,
                    'url' => (new url('/mod/bigbluebuttonbn/view.php', ['id' => $cm->id]))->out(false),
                ];
            }
        }
        usort($rows, static fn($a, $b) => [$a['live'] ? 0 : 1, $a['start'], $a['id']]
            <=> [$b['live'] ? 0 : 1, $b['start'], $b['id']]);
        return array_slice($rows, 0, 6);
    }
}
