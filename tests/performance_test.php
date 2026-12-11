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
 * Bounded query-count budget regressions for small and scaled multi-course fixtures.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;

#[\PHPUnit\Framework\Attributes\CoversClass(dashboard::class)]
/**
 * Enforce query ceilings so exceeding the eight-course window never introduces O(N) connector scans.
 *
 * @covers \local_hnddashboard\local\dashboard
 */
final class performance_test extends \advanced_testcase {
    /**
     * Populate N courses with tracked core activities, assignments and quizzes.
     *
     * @param int $count Number of courses to create.
     * @param \stdClass $student Student user record.
     * @param \stdClass $teacher Teacher user record.
     * @param int $now Current Unix timestamp.
     */
    private function seed_courses(int $count, \stdClass $student, \stdClass $teacher, int $now): void {
        global $DB;
        $gen = $this->getDataGenerator();
        for ($i = 1; $i <= $count; $i++) {
            $course = $gen->create_course(['fullname' => "Budget Unit $i", 'enablecompletion' => 1]);
            $gen->enrol_user($student->id, $course->id, 'student');
            $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
            $page = $gen->create_module('page', [
                'course' => $course->id,
                'name' => "Guide $i",
                'completion' => COMPLETION_TRACKING_MANUAL,
            ]);
            $gen->create_module('assign', [
                'course' => $course->id,
                'name' => "Assignment $i",
                'duedate' => $now + ($i % 5 + 1) * DAYSECS,
                'completion' => COMPLETION_TRACKING_MANUAL,
            ]);
            $completion = new \completion_info($course);
            $completion->update_state(get_fast_modinfo($course)->get_cm($page->cmid), COMPLETION_COMPLETE, $student->id);
            $DB->insert_record('user_lastaccess', (object)[
                'userid' => $student->id,
                'courseid' => $course->id,
                'timeaccess' => $now - ($count - $i) * MINSECS,
            ]);
            $DB->insert_record('user_lastaccess', (object)[
                'userid' => $teacher->id,
                'courseid' => $course->id,
                'timeaccess' => $now - ($count - $i) * MINSECS,
            ]);
        }
    }

    /**
     * Measure warm query delta for a dashboard::for_user call.
     *
     * @param string $view Workspace key.
     * @return int
     */
    private function measure_queries(string $view): int {
        global $DB;
        // Prime user/course caches once before measuring warm load delta.
        dashboard::for_user($view);
        $before = $DB->perf_get_queries();
        dashboard::for_user($view);
        return $DB->perf_get_queries() - $before;
    }

    public function test_query_counts_stay_bounded_across_8_and_16_course_scales(): void {
        global $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        foreach (
            [
            'courses', 'actions', 'priority', 'updates', 'completionchart', 'grading', 'gradingchart',
            'attendance', 'certificates', 'zoom', 'bigbluebutton', 'checklist', 'completionprogress',
            'h5p', 'questionnaire', 'xp',
            ] as $toggle
        ) {
            set_config('show' . $toggle, 1, 'local_hnddashboard');
        }
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $student8 = $gen->create_user();
        $teacher8 = $gen->create_user();
        $this->seed_courses(8, $student8, $teacher8, $now);

        $student16 = $gen->create_user();
        $teacher16 = $gen->create_user();
        $this->seed_courses(16, $student16, $teacher16, $now);

        $student24 = $gen->create_user();
        $teacher24 = $gen->create_user();
        $this->seed_courses(24, $student24, $teacher24, $now);

        $SESSION = new \stdClass();
        $this->setUser($student8);
        $sq8 = $this->measure_queries('student');

        $SESSION = new \stdClass();
        $this->setUser($student16);
        $sq16 = $this->measure_queries('student');

        $SESSION = new \stdClass();
        $this->setUser($student24);
        $sq24 = $this->measure_queries('student');

        $SESSION = new \stdClass();
        $this->setUser($teacher8);
        $tq8 = $this->measure_queries('teacher');

        $SESSION = new \stdClass();
        $this->setUser($teacher16);
        $tq16 = $this->measure_queries('teacher');

        $SESSION = new \stdClass();
        $this->setUser($teacher24);
        $tq24 = $this->measure_queries('teacher');

        // Bounded scaling: once the 8-course slice and 12-item calendar batch saturate at 16 courses,
        // adding 8 more courses (16 -> 24) adds zero extra connector/calendar scans (delta <= 15).
        $summary = "sq8=$sq8 sq16=$sq16 sq24=$sq24 tq8=$tq8 tq16=$tq16 tq24=$tq24";
        $this->assertLessThanOrEqual(180, $sq8, $summary);
        $this->assertLessThanOrEqual(190, $sq16, $summary);
        $this->assertLessThanOrEqual(195, $sq24, $summary);
        $this->assertLessThanOrEqual(180, $tq8, $summary);
        $this->assertLessThanOrEqual(190, $tq16, $summary);
        $this->assertLessThanOrEqual(195, $tq24, $summary);
        $this->assertLessThanOrEqual(15, abs($sq24 - $sq16), $summary);
        $this->assertLessThanOrEqual(15, abs($tq24 - $tq16), $summary);
    }

    public function test_assignments_with_nothing_waiting_add_no_grading_queries(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showgrading', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $gen->create_module('assign', ['course' => $course->id]);
        $this->setUser($teacher);
        $one = $this->measure_queries('teacher');

        $this->setAdminUser();
        for ($i = 0; $i < 15; $i++) {
            $gen->create_module('assign', ['course' => $course->id]);
        }
        $this->setUser($teacher);
        $this->assertLessThanOrEqual($one + 2, $this->measure_queries('teacher'));
    }
}
