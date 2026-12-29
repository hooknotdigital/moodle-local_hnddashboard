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
 * Read-only adapter for the optional Questionnaire activity (mod_questionnaire).
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use mod_questionnaire\local\db\response_record;
use mod_questionnaire\questionnaire as mod_questionnaire;

/**
 * Read open learner questionnaires and permitted aggregate teacher response counts.
 */
final class questionnaire {
    /** Minimum tested mod_questionnaire 5.3.2 build. */
    public const VERSION = 2026113102;

    /** Maximum activities surfaced in one dashboard card. */
    private const CARD_LIMIT = 5;

    /**
     * Declare provider build, schema, and API dependencies used by this adapter.
     *
     * @return array
     */
    public static function requirements(): array {
        return [
            'minversion' => self::VERSION,
            'testedversion' => self::VERSION,
            'minmoodle' => '5.0',
            'tables' => [
                'questionnaire' => ['id', 'course', 'name', 'qtype', 'respview', 'opendate', 'closedate', 'resume', 'sid'],
                'questionnaire_survey' => ['id', 'courseid', 'realm'],
                'questionnaire_response' => ['id', 'questionnaireid', 'complete', 'userid'],
            ],
            'classes' => [
                mod_questionnaire::class => [
                    'from_cm', 'is_active', 'survey', 'questions', 'user_has_saved_response',
                    'is_survey_owner', 'id', 'qtype', 'respview', 'count_submissions',
                    'survey_is_public_master', 'surveyid',
                ],
                response_record::class => ['get_latest_complete_for_user'],
                \mod_questionnaire\local\survey\survey::class => ['is_template'],
            ],
        ];
    }

    /**
     * Check verified release support.
     *
     * @return bool
     */
    public static function configured(): bool {
        return integrations::supports('mod_questionnaire', self::VERSION);
    }

    /**
     * Return open learner questionnaires or aggregate teacher response counts across eight recent courses.
     *
     * @param array $courses Course records keyed by course ID.
     * @param string $view Active workspace key.
     * @param int $now Current Unix timestamp.
     * @return array
     */
    public static function summary(array $courses, string $view, int $now): array {
        global $DB;
        if (!$courses || !self::configured()) {
            return [];
        }
        $modules = self::visible_modules(array_slice($courses, 0, 8, true));
        if (!$modules) {
            return [];
        }
        $records = $DB->get_records_list(
            'questionnaire',
            'id',
            array_keys($modules),
            '',
            'id, course, name, qtype, respview, opendate, closedate, resume, sid'
        );
        if (!$records) {
            return [];
        }
        $sids = array_values(array_unique(array_filter(array_map(
            static fn(\stdClass $r): int => (int)$r->sid,
            $records
        ))));
        if (!$sids) {
            return [];
        }
        $surveys = $DB->get_records_list('questionnaire_survey', 'id', $sids, '', 'id, courseid, realm');
        if (!$surveys) {
            return [];
        }
        $items = $view === 'teacher'
            ? self::teacher_summary($modules, $records, $surveys, $now)
            : self::student_summary($modules, $records, $surveys, $now);
        if (!$items) {
            return [];
        }
        return [
            'title' => get_string($view === 'teacher' ? 'questionnaireresponsescard' : 'questionnaires', 'local_hnddashboard'),
            'items' => array_slice($items, 0, self::CARD_LIMIT),
            'total' => count($items),
            'responses' => array_sum(array_column($items, 'count')),
        ];
    }

    /**
     * Collect visible, accessible Questionnaire course modules keyed by instance id.
     *
     * @param array $courses Course records keyed by course ID.
     * @return array
     */
    private static function visible_modules(array $courses): array {
        $modules = [];
        foreach ($courses as $course) {
            foreach (get_fast_modinfo($course)->get_instances_of('questionnaire') as $cm) {
                if ($cm->visible && $cm->uservisible) {
                    $modules[(int)$cm->instance] = [$course, $cm];
                }
            }
        }
        return $modules;
    }

    /**
     * Build learner rows for currently open, eligible, incomplete or repeatable questionnaires.
     *
     * @param array $modules Visible course modules keyed by instance ID.
     * @param array $records Questionnaire records keyed by instance ID.
     * @param array $surveys Survey records keyed by survey ID.
     * @param int $now Current Unix timestamp.
     * @return array
     */
    private static function student_summary(array $modules, array $records, array $surveys, int $now): array {
        global $USER;
        $userid = (int)$USER->id;
        $rows = [];
        $index = 0;
        foreach ($modules as $instanceid => [$course, $cm]) {
            $record = $records[$instanceid] ?? null;
            $survey = $record ? ($surveys[(int)$record->sid] ?? null) : null;
            if (!$record || !$survey || $survey->realm === 'template' || !self::is_within_window($record, $now)) {
                continue;
            }
            if (
                !has_capability('mod/questionnaire:view', $cm->context) ||
                    !has_capability('mod/questionnaire:submit', $cm->context)
            ) {
                continue;
            }
            if (
                (int)groups_get_activity_groupmode($cm, $course) === SEPARATEGROUPS &&
                    !has_capability('moodle/site:accessallgroups', $cm->context) &&
                    !groups_get_activity_allowed_groups($cm)
            ) {
                continue;
            }
            $q = mod_questionnaire::from_cm($cm);
            if (!$q->is_active() || $q->survey()->is_template() || empty($q->questions())) {
                continue;
            }
            if (!self::user_time_for_new_attempt($q, $userid, $now)) {
                continue;
            }
            $closedate = (int)$record->closedate;
            $coursename = self::course_name($course);
            $rows[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => $coursename,
                'subdetail' => self::closing_label($closedate, $now),
                'status' => get_string(
                    $q->user_has_saved_response($userid) ? 'questionnaireresume' : 'questionnaireopen',
                    'local_hnddashboard'
                ),
                'url' => (new \core\url('/mod/questionnaire/view.php', ['id' => $cm->id]))->out(false),
                'closes' => $closedate,
                '_hasclose' => $closedate > 0 ? 0 : 1,
                '_close' => $closedate,
                '_order' => $index++,
            ];
        }
        usort($rows, static fn($a, $b) => [$a['_hasclose'], $a['_close'], $a['_order']]
            <=> [$b['_hasclose'], $b['_close'], $b['_order']]);
        return array_map(static fn($row) => array_diff_key($row, ['_hasclose' => 1, '_close' => 1, '_order' => 1]), $rows);
    }

    /**
     * Build teacher rows with aggregate response counts honoring anonymity, groups, ownership and respview.
     *
     * @param array $modules Visible course modules keyed by instance ID.
     * @param array $records Questionnaire records keyed by instance ID.
     * @param array $surveys Survey records keyed by survey ID.
     * @param int $now Current Unix timestamp.
     * @return array
     */
    private static function teacher_summary(array $modules, array $records, array $surveys, int $now): array {
        global $USER;
        $userid = (int)$USER->id;
        $rows = [];
        $index = 0;
        foreach ($modules as $instanceid => [$course, $cm]) {
            $record = $records[$instanceid] ?? null;
            $survey = $record ? ($surveys[(int)$record->sid] ?? null) : null;
            if (!$record || !$survey || $survey->realm === 'template') {
                continue;
            }
            $anytime = has_capability('mod/questionnaire:readallresponseanytime', $cm->context);
            if (!$anytime && !has_capability('mod/questionnaire:readallresponses', $cm->context)) {
                continue;
            }
            $allowedgroups = null;
            if (
                (int)groups_get_activity_groupmode($cm, $course) === SEPARATEGROUPS &&
                    !has_capability('moodle/site:accessallgroups', $cm->context)
            ) {
                $groups = groups_get_activity_allowed_groups($cm);
                if (!$groups) {
                    continue;
                }
                $allowedgroups = array_map('intval', array_keys($groups));
            }
            $q = mod_questionnaire::from_cm($cm);
            if (
                !$q->is_active() || $q->survey()->is_template() ||
                    empty($q->questions()) || !$q->is_survey_owner()
            ) {
                continue;
            }
            if (!$anytime && !self::release_permits_view($q, $record, $userid, $now)) {
                continue;
            }
            $count = self::count_permitted_responses($q, $allowedgroups);
            if ($count > 0) {
                $params = ['instance' => $q->id()];
                if ($allowedgroups !== null) {
                    $params['group'] = self::first_report_group($q, $allowedgroups);
                }
                $url = (new \core\url('/mod/questionnaire/report.php', $params))->out(false);
            } else {
                $url = (new \core\url('/mod/questionnaire/view.php', ['id' => $cm->id]))->out(false);
            }
            $coursename = self::course_name($course);
            $closedate = (int)$record->closedate;
            $rows[] = [
                'name' => html_to_text($cm->get_formatted_name(), 0, false),
                'course' => $coursename,
                'subdetail' => self::closing_label($closedate, $now),
                'status' => get_string(
                    $count === 1 ? 'questionnaireresponse' : 'questionnaireresponses',
                    'local_hnddashboard',
                    $count
                ),
                'url' => $url,
                'count' => $count,
                '_hascount' => $count > 0 ? 0 : 1,
                '_count' => $count,
                '_order' => $index++,
            ];
        }
        usort($rows, static fn($a, $b) => [$a['_hascount'], -$a['_count'], $a['_order']]
            <=> [$b['_hascount'], -$b['_count'], $b['_order']]);
        return array_map(static fn($row) => array_diff_key($row, ['_hascount' => 1, '_count' => 1, '_order' => 1]), $rows);
    }

    /**
     * Check whether $now sits within open/close timestamps for learner display.
     *
     * @param \stdClass $record Questionnaire record.
     * @param int $now Current Unix timestamp.
     * @return bool
     */
    private static function is_within_window(\stdClass $record, int $now): bool {
        $opendate = (int)$record->opendate;
        if ($opendate > 0 && $opendate > $now) {
            return false;
        }
        $closedate = (int)$record->closedate;
        return !($closedate > 0 && $closedate < $now);
    }

    /**
     * Mirror mod_questionnaire::capabilities::user_time_for_new_attempt() using injected $now.
     *
     * @param mod_questionnaire $q Questionnaire instance.
     * @param int $userid Learner user ID.
     * @param int $now Current Unix timestamp.
     * @return bool
     */
    private static function user_time_for_new_attempt(mod_questionnaire $q, int $userid, int $now): bool {
        $attempt = response_record::get_latest_complete_for_user($q->id(), $userid);
        if ($attempt === null) {
            return true;
        }
        $last = (int)$attempt->get('submitted');
        if ($last > $now) {
            return false;
        }
        return match ($q->qtype()) {
            mod_questionnaire::QTYPE_UNLIMITED => true,
            mod_questionnaire::QTYPE_ONCE => false,
            mod_questionnaire::QTYPE_DAILY => (date('Y', $last) < date('Y', $now))
                || (date('Yz', $last) < date('Yz', $now)),
            mod_questionnaire::QTYPE_WEEKLY => (date('Y', $last) < date('Y', $now))
                || (date('YW', $last) < date('YW', $now)),
            mod_questionnaire::QTYPE_MONTHLY => (date('Y', $last) < date('Y', $now))
                || (date('Yn', $last) < date('Yn', $now)),
            default => false,
        };
    }

    /**
     * Enforce respview release mode when readallresponseanytime is not granted.
     *
     * @param mod_questionnaire $q Questionnaire instance.
     * @param \stdClass $record Questionnaire record.
     * @param int $userid Teacher user ID.
     * @param int $now Current Unix timestamp.
     * @return bool
     */
    private static function release_permits_view(mod_questionnaire $q, \stdClass $record, int $userid, int $now): bool {
        $closedate = (int)$record->closedate;
        return match ($q->respview()) {
            mod_questionnaire::RESPVIEW_ALWAYS => true,
            mod_questionnaire::RESPVIEW_WHENCLOSED => $closedate > 0 && $closedate < $now,
            mod_questionnaire::RESPVIEW_WHENANSWERED => $q->count_submissions($userid) > 0,
            default => false,
        };
    }

    /**
     * Count distinct completed submissions within the permitted group and public-master scope.
     *
     * @param mod_questionnaire $q Questionnaire instance.
     * @param array|null $allowedgroups Allowed group IDs, or null when unrestricted.
     * @return int
     */
    private static function count_permitted_responses(mod_questionnaire $q, ?array $allowedgroups): int {
        global $DB;
        if ($allowedgroups === null) {
            return $q->count_submissions();
        }
        [$in, $params] = $DB->get_in_or_equal($allowedgroups, SQL_PARAMS_NAMED, 'qgrp');
        $params['status'] = 'y';
        $groupfilter = "EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = r.userid AND gm.groupid $in)";
        if ($q->survey_is_public_master()) {
            $params['sid'] = $q->surveyid();
            $sql = "SELECT COUNT(r.id)
                      FROM {questionnaire_response} r
                      JOIN {questionnaire} q ON q.id = r.questionnaireid
                     WHERE q.sid = :sid AND r.complete = :status AND $groupfilter";
        } else {
            $params['qid'] = $q->id();
            $sql = "SELECT COUNT(r.id)
                      FROM {questionnaire_response} r
                     WHERE r.questionnaireid = :qid AND r.complete = :status AND $groupfilter";
        }
        return (int)$DB->count_records_sql($sql, $params);
    }

    /**
     * Select an allowed group containing responses for report.php when restricted to separate groups.
     *
     * @param mod_questionnaire $q Questionnaire instance.
     * @param array $allowedgroups Allowed group IDs.
     * @return int
     */
    private static function first_report_group(mod_questionnaire $q, array $allowedgroups): int {
        global $DB;
        if (count($allowedgroups) === 1) {
            return $allowedgroups[0];
        }
        [$in, $params] = $DB->get_in_or_equal($allowedgroups, SQL_PARAMS_NAMED, 'qrg');
        $params['status'] = 'y';
        if ($q->survey_is_public_master()) {
            $params['sid'] = $q->surveyid();
            $sql = "SELECT MIN(gm.groupid)
                      FROM {questionnaire_response} r
                      JOIN {questionnaire} q ON q.id = r.questionnaireid
                      JOIN {groups_members} gm ON gm.userid = r.userid
                     WHERE q.sid = :sid AND r.complete = :status AND gm.groupid $in";
        } else {
            $params['qid'] = $q->id();
            $sql = "SELECT MIN(gm.groupid)
                      FROM {questionnaire_response} r
                      JOIN {groups_members} gm ON gm.userid = r.userid
                     WHERE r.questionnaireid = :qid AND r.complete = :status AND gm.groupid $in";
        }
        $matched = (int)$DB->get_field_sql($sql, $params);
        return $matched > 0 ? $matched : $allowedgroups[0];
    }

    /**
     * Say when a questionnaire closes or closed.
     *
     * @param int $closedate Questionnaire close timestamp, or 0 if unset.
     * @param int $now Current Unix timestamp.
     * @return string
     */
    private static function closing_label(int $closedate, int $now): string {
        if ($closedate <= 0) {
            return '';
        }
        $key = $closedate < $now ? 'questionnaireclosedshort' : 'questionnaireclosesshort';
        return get_string($key, 'local_hnddashboard', dashboard::format_date($closedate, $now));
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
