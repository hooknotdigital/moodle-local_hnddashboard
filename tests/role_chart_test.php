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
 * Role chart data regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\period;
use local_hnddashboard\local\role_chart;

#[\PHPUnit\Framework\Attributes\CoversClass(role_chart::class)]
/**
 * Verify chart provenance, availability and local-day boundaries.
 *
 * @covers \local_hnddashboard\local\role_chart
 */
final class role_chart_test extends \advanced_testcase {
    public function test_week_counts_only_own_visible_qualifying_records_across_dst(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('enableavailability', 1);
        set_config('showcompletionchart', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $zone = new \DateTimeZone('America/New_York');
        $user = $gen->create_user(['timezone' => $zone->getName()]);
        $peer = $gen->create_user();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $teaching = $gen->create_course(['enablecompletion' => 1]);
        $gen->enrol_user($user->id, $course->id, 'student');
        $gen->enrol_user($peer->id, $course->id, 'student');
        $gen->enrol_user($user->id, $teaching->id, 'editingteacher');
        $now = (new \DateTimeImmutable('2026-11-06 10:30', $zone))->getTimestamp();
        $this->mock_clock_with_frozen($now);
        $create = function ($state, $when, $userid, $courseid, $fields = []) use ($gen, $zone, $DB) {
            $activity = $gen->create_module('page', $fields + ['course' => $courseid, 'completion' => COMPLETION_TRACKING_MANUAL]);
            return $DB->insert_record('course_modules_completion', ['coursemoduleid' => $activity->cmid, 'userid' => $userid,
                'completionstate' => $state, 'timemodified' => (new \DateTimeImmutable($when, $zone))->getTimestamp()]);
        };
        $firstrecord = $create(COMPLETION_COMPLETE, '2026-10-31 00:00', $user->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-10-30 23:59', $user->id, $course->id);
        $create(COMPLETION_COMPLETE_PASS, '2026-11-01T01:30:00-04:00', $user->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-11-01T01:30:00-05:00', $user->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-11-06 10:30', $user->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-11-06 10:31', $user->id, $course->id);
        $create(COMPLETION_INCOMPLETE, '2026-11-03', $user->id, $course->id);
        $create(COMPLETION_COMPLETE_FAIL, '2026-11-03', $user->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-11-03', $peer->id, $course->id);
        $create(COMPLETION_COMPLETE, '2026-11-03', $user->id, $course->id, ['visible' => 0]);
        $restriction = \core_availability\tree::get_root_json([
            \availability_date\condition::get_json('>=', time() + 60 * DAYSECS),
        ], \core_availability\tree::OP_AND, true);
        $create(COMPLETION_COMPLETE, '2026-11-03', $user->id, $course->id, ['availability' => json_encode($restriction)]);
        $create(COMPLETION_COMPLETE, '2026-11-03', $user->id, $teaching->id);
        $this->setUser($user);
        $chart = dashboard::for_user('student')['completionchart'];
        $this->assertSame([1, 2, 0, 0, 0, 0, 1], array_column($chart['rows'], 'count'));
        $this->assertSame(100.0, (float)$chart['rows'][1]['size']);
        $this->assertSame([4, 'Last 7 days'], [$chart['total'], $chart['window']]);
        $this->assertArrayNotHasKey('completionchart', dashboard::for_user('teacher'));
        $DB->set_field('course_modules_completion', 'completionstate', COMPLETION_INCOMPLETE, ['id' => $firstrecord]);
        $this->assertSame(0, dashboard::for_user('student')['completionchart']['rows'][0]['count']);
        // One day is a number without bars, and four weeks are four bars.
        period::save('day');
        $day = dashboard::for_user('student')['completionchart'];
        $this->assertSame([1, false], [$day['total'], $day['bars']]);
        period::save('month');
        $month = dashboard::for_user('student')['completionchart'];
        $this->assertSame([0, 0, 1, 3], array_column($month['rows'], 'count'));
        $this->assertTrue($month['bars']);
        set_config('showcompletionchart', 0, 'local_hnddashboard');
        $this->assertArrayNotHasKey('completionchart', dashboard::for_user('student'));
    }

    public function test_source_only_marking_assignments_fall_back_to_the_native_queue_links(): void {
        $this->assertNull(role_chart::grading([]));
        $this->assertNull(role_chart::grading([['count' => 0]]));
        $this->assertNull(role_chart::grading([['count' => null]]));
        $mixed = role_chart::grading([
            ['name' => 'Pending work', 'course' => 'Unit 1', 'count' => 2],
            ['name' => 'Allocated', 'course' => 'Unit 1', 'count' => null],
        ]);
        $this->assertTrue($mixed['rows'][0]['known']);
        $this->assertFalse($mixed['rows'][1]['known']);
    }

    public function test_zero_unavailable_and_disabled_have_different_outputs(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('showcompletionchart', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $gen->enrol_user($user->id, $course->id, 'student');
        $this->setUser($user);
        $this->assertArrayHasKey('empty', dashboard::for_user('student')['completionchart']);
        $this->setAdminUser();
        $gen->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $this->setUser($user);
        $chart = dashboard::for_user('student')['completionchart'];
        $this->assertSame(array_fill(0, 7, 0), array_column($chart['rows'], 'count'));
        $this->assertFalse($chart['bars']);
        set_config('enablecompletion', 0);
        $this->assertArrayNotHasKey('rows', dashboard::for_user('student')['completionchart']);
    }
}
