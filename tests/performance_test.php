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
use local_hnddashboard\local\period;
use local_hnddashboard\local\recent_updates;
use local_hnddashboard\local\role_chart;
use local_hnddashboard\local\site_activity;

#[\PHPUnit\Framework\Attributes\CoversClass(dashboard::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(recent_updates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(role_chart::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(site_activity::class)]
/**
 * Enforce query ceilings so exceeding the eight-course window never introduces O(N) connector scans.
 *
 * @covers \local_hnddashboard\local\dashboard
 * @covers \local_hnddashboard\local\recent_updates
 * @covers \local_hnddashboard\local\role_chart
 * @covers \local_hnddashboard\local\site_activity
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

    /**
     * Count the database reads of one call.
     *
     * @param callable $call Code to measure.
     * @return int
     */
    private static function reads(callable $call): int {
        global $DB;
        $before = $DB->perf_get_reads();
        $call();
        return $DB->perf_get_reads() - $before;
    }

    /**
     * Turn on the log and write each entry straight away.
     */
    private function start_log(): void {
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
    }

    public function test_the_sign_in_chart_reads_the_log_once_whatever_its_size(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->start_log();
        $gen = $this->getDataGenerator();
        $now = time();
        $period = new period('week', $now, \core_date::get_server_timezone_object());
        $signin = static function (int $people) use ($DB, $gen, $now, $period): void {
            for ($i = 0; $i < $people; $i++) {
                $userid = $gen->create_user()->id;
                foreach ($period->days() as $date) {
                    $DB->insert_record('logstore_standard_log', ['eventname' => '\\core\\event\\user_loggedin',
                        'component' => 'core', 'action' => 'loggedin', 'target' => 'user', 'crud' => 'r', 'edulevel' => 0,
                        'contextid' => \context_system::instance()->id, 'contextlevel' => CONTEXT_SYSTEM,
                        'contextinstanceid' => 0, 'userid' => $userid, 'courseid' => 0,
                        'timecreated' => min($now, $date->getTimestamp() + MINSECS)]);
                }
            }
        };
        $cache = \cache::make('local_hnddashboard', 'signins');
        $measure = function (int $people) use ($cache, $period): array {
            $this->assertSame($people, site_activity::summary($period)['totals']['count']);
            $cache->purge();
            $cold = self::reads(static fn() => site_activity::summary($period));
            return [$cold, self::reads(static fn() => site_activity::summary($period))];
        };
        $signin(2);
        [$fewcold, $fewwarm] = $measure(2);
        $signin(20);
        $cache->purge();
        [$manycold, $manywarm] = $measure(22);
        $summary = "2 people: $fewcold reads, then $fewwarm. 22 people: $manycold reads, then $manywarm";
        $this->assertSame([0, 0], [$fewwarm, $manywarm], $summary);
        $this->assertSame($fewcold, $manycold, $summary);
        // The guest account and the log. A day without sign-ins adds one short check.
        $this->assertLessThanOrEqual(2, $manycold, $summary);
    }

    public function test_the_completion_and_grading_charts_do_not_read_more_for_more_work(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        $gen = $this->getDataGenerator();
        $now = time();
        [$student8, $student16, $teacher] = [$gen->create_user(), $gen->create_user(), $gen->create_user()];
        $this->seed_courses(8, $student8, $teacher, $now);
        $this->seed_courses(16, $student16, $teacher, $now);
        $measure = function (\stdClass $student, int $completed) use ($now): int {
            $this->setUser($student);
            // A page starts without courses in memory. Moodle keeps ten, and those of the other learner would fill them.
            get_fast_modinfo(0, 0, true);
            $courses = enrol_get_my_courses('*');
            // Completions are saved with the current time, which can be a little later than the start of the test.
            $period = new period('week', $now + MINSECS, \core_date::get_user_timezone_object());
            $chart = static fn(): array => role_chart::completions($courses, $period);
            $this->assertSame($completed, $chart()['total']);
            // New enrolments make Moodle load the permissions again during the first call and forget the first course.
            $chart();
            $reads = self::reads($chart);
            $this->setAdminUser();
            return $reads;
        };
        $eight = $measure($student8, 8);
        $sixteen = $measure($student16, 8);
        foreach (enrol_get_users_courses($student8->id, true, '*') as $course) {
            $completion = new \completion_info($course);
            for ($i = 0; $i < 5; $i++) {
                $page = $gen->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
                $cm = get_fast_modinfo($course)->get_cm($page->cmid);
                $completion->update_state($cm, COMPLETION_COMPLETE, $student8->id);
            }
        }
        $more = $measure($student8, 48);
        $summary = "8 courses: $eight reads, 16 courses: $sixteen, 8 courses with 48 completed activities: $more";
        $this->assertLessThanOrEqual($eight, $sixteen, $summary);
        $this->assertLessThanOrEqual($eight, $more, $summary);
        // One query for the completions, and at most one for each of eight courses.
        $this->assertLessThanOrEqual(9, $eight, $summary);
        // The grading chart uses the numbers of the grading card.
        $this->assertSame(0, self::reads(static fn() => role_chart::grading([['name' => 'Essay', 'count' => 3]])));
    }

    public function test_what_has_changed_reads_the_log_once_however_many_dates_moved(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->start_log();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $base = time();
        for ($i = 1; $i <= 6; $i++) {
            $gen->create_module('assign', ['course' => $course->id, 'name' => "Task $i", 'duedate' => $base + 5 * DAYSECS]);
        }
        $DB->set_field('logstore_standard_log', 'timecreated', $base - 30 * DAYSECS);
        $DB->set_field('event', 'timemodified', $base - 30 * DAYSECS, []);
        $eventids = $DB->get_fieldset_select('event', 'id', "modulename = 'assign' AND eventtype = 'due'");
        $this->assertCount(6, $eventids);
        $move = static function (array $ids) use ($base): void {
            $time = $base + 8 * DAYSECS;
            foreach ($ids as $id) {
                \calendar_event::load($id)->update((object)['id' => $id, 'timestart' => $time, 'timesort' => $time], false);
            }
        };
        $measure = function (int $changed) use ($base, $course, $learner): array {
            $this->setUser($learner);
            $period = new period('week', $base + 5 * MINSECS, \core_date::get_user_timezone_object());
            $config = get_config('local_hnddashboard');
            $card = static fn(): array => recent_updates::card([$course->id => $course], 'student', $period, $config, false);
            $this->assertCount($changed, $card()['items']);
            \cache::make('local_hnddashboard', 'eventdates')->purge();
            $cold = self::reads($card);
            $warm = self::reads($card);
            $this->setAdminUser();
            return [$cold, $warm];
        };
        $move(array_slice($eventids, 0, 1));
        [$onecold, $onewarm] = $measure(1);
        $move(array_slice($eventids, 1));
        [$sixcold, $sixwarm] = $measure(6);
        $summary = "1 date: $onecold reads, then $onewarm. 6 dates: $sixcold reads, then $sixwarm";
        $this->assertSame(1, $onecold - $onewarm, $summary);
        $this->assertSame(1, $sixcold - $sixwarm, $summary);
        $this->assertLessThanOrEqual($onewarm, $sixwarm, $summary);
    }
}
