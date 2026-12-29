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
 * Read-only adapter for issued Custom certificates.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Recent personal issues that still belong to accessible learning activities.
 */
final class certificates {
    /** Minimum supported mod_customcert build (Moodle 5.0 release 5.0.12). */
    public const VERSION = 2025041419;

    /** Tested mod_customcert build in the Moodle 5.3 lab (release 5.3.5). */
    public const TESTED_VERSION = 2026100505;

    /**
     * Declare provider build, schema, and API dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::TESTED_VERSION,
            'minmoodle' => '5.0',
            'tables' => [
                'customcert' => ['id', 'course', 'name'],
                'customcert_issues' => ['customcertid', 'userid', 'code', 'timecreated'],
            ],
            'classes' => [],
            'anyclasses' => [
                [
                    \mod_customcert\service\certificate_repository::class => ['get_certificates_for_user'],
                    \mod_customcert\certificate::class => ['get_certificates_for_user'],
                ],
            ],
        ];
    }

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_customcert', self::VERSION);
    }

    /**
     * Use the verified provider API only when its minimum supported release and dependencies are available.
     *
     * @param array $courses learning courses indexed by course id
     * @param int $userid current authenticated user
     * @param int|null $now Current Unix timestamp, or null to read the Moodle clock.
     * @return array visible issued certificates among the eight most recent issues
     */
    public static function recent(array $courses, int $userid, ?int $now = null): array {
        if (!$courses || !self::configured()) {
            return [];
        }
        $now ??= \core\di::get(\core\clock::class)->time();

        // Moodle 5.2+ moved get_certificates_for_user() to certificate_repository and deprecated the static helper.
        if (
            class_exists(\mod_customcert\service\certificate_repository::class)
                && method_exists(\mod_customcert\service\certificate_repository::class, 'get_certificates_for_user')
        ) {
            $provider = new \mod_customcert\service\certificate_repository();
            $issues = $provider->get_certificates_for_user($userid, 0, 8, 'ci.timecreated DESC, c.id DESC');
        } else {
            $issues = \mod_customcert\certificate::get_certificates_for_user(
                $userid,
                0,
                8,
                'ci.timecreated DESC, c.id DESC'
            );
        }
        $rows = [];
        foreach ($issues as $issue) {
            $cm = get_coursemodule_from_instance('customcert', $issue->id);
            if (!$cm || !isset($courses[$cm->course])) {
                continue;
            }
            $activity = get_fast_modinfo($courses[$cm->course], $userid)->get_cm($cm->id);
            if (!$activity->uservisible || !has_capability('mod/customcert:view', $activity->context, $userid)) {
                continue;
            }
            $rows[] = [
                'id' => (int)$issue->id,
                'name' => html_to_text($activity->get_formatted_name(), 0, false),
                'course' => html_to_text(format_string($issue->coursename, true, [
                    'context' => \context_course::instance($cm->course),
                ]), 0, false),
                'date' => dashboard::format_date((int)$issue->timecreated, $now, false),
                'timecreated' => (int)$issue->timecreated,
                'url' => (new \core\url('/mod/customcert/my_certificates.php', [
                    'certificateid' => $issue->id, 'downloadcert' => 1,
                ]))->out(false),
            ];
        }
        return $rows;
    }
}
