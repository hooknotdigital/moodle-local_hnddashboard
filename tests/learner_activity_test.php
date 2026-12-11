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
 * Tests for the number of active learners in each course.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\learner_activity;
use local_hnddashboard\local\period;

#[\PHPUnit\Framework\Attributes\CoversClass(learner_activity::class)]
/**
 * Verify the period, the enrolment and group limits and the hidden last access setting.
 *
 * @covers \local_hnddashboard\local\learner_activity
 */
final class learner_activity_test extends \advanced_testcase {
    public function test_counts_respect_the_period_enrolments_groups_and_hidden_fields(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $this->mock_clock_with_frozen($now);
        set_config('showcourses', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Unit 1', 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $empty = $gen->create_course(['fullname' => 'Unit 2']);
        $editor = $gen->create_user();
        $tutor = $gen->create_user();
        foreach ([$course, $empty] as $taught) {
            $gen->enrol_user($editor->id, $taught->id, 'editingteacher');
        }
        $gen->enrol_user($tutor->id, $course->id, 'teacher');
        $west = $gen->create_group(['courseid' => $course->id]);
        // Days since each learner opened the course. Null means never.
        $learners = [];
        foreach ([0, 3, 10, 20, null] as $ago) {
            $learners[] = $learner = $gen->create_user();
            $gen->enrol_user($learner->id, $course->id, 'student');
            if ($ago !== null) {
                $DB->insert_record('user_lastaccess', ['userid' => $learner->id, 'courseid' => $course->id,
                    'timeaccess' => $now - $ago * DAYSECS]);
            }
        }
        $suspended = $gen->create_user();
        $gen->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        groups_add_member($west->id, $learners[1]->id);
        $count = static fn(string $key): array => learner_activity::counts(
            [$course->id => get_course($course->id), $empty->id => get_course($empty->id)],
            new period($key, $now, new \DateTimeZone('UTC'))
        );

        $this->setUser($editor);
        foreach (['day' => 1, 'week' => 2, 'fortnight' => 3, 'month' => 4] as $key => $active) {
            $this->assertSame([(int)$course->id => ['active' => $active, 'total' => 5]], $count($key), $key);
        }
        $rows = array_column(dashboard::for_user('teacher')['courses'], null, 'name');
        $this->assertSame([40, '2 of 5 active'], [$rows['Unit 1']['percent'], $rows['Unit 1']['progress']]);
        $this->assertFalse($rows['Unit 2']['tracked']);

        // A tutor without a group sees nobody, and then only the learners in their own group.
        $this->setUser($tutor);
        $this->assertSame([], $count('week'));
        groups_add_member($west->id, $tutor->id);
        $this->setUser($tutor);
        $this->assertSame([(int)$course->id => ['active' => 1, 'total' => 1]], $count('week'));

        // Sites can hide the last access time from people who may not see hidden fields.
        set_config('hiddenuserfields', 'lastaccess');
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $system = \context_system::instance()->id;
        assign_capability('moodle/course:viewhiddenuserfields', CAP_PROHIBIT, $teacherrole, $system, true);
        $this->setUser($tutor);
        $this->assertSame([], $count('week'));
    }
}
