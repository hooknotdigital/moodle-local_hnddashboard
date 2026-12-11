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
 * Optional Attendance connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_hnddashboard\local\attendance::class)]
/**
 * Tests use the real external schema when the verified release is installed.
 *
 * @covers \local_hnddashboard\local\attendance
 */
final class attendance_test extends \advanced_testcase {
    public function test_marks_pending_registers_group_access_and_changes(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (
            !\local_hnddashboard\local\integrations::supports(
                'mod_attendance',
                \local_hnddashboard\local\attendance::VERSION
            )
        ) {
            $this->markTestSkipped('Optional Attendance build ' . \local_hnddashboard\local\attendance::VERSION . '.');
        }
        set_config('showattendance', 1, 'local_hnddashboard');
        $now = time();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['startdate' => $now - 30 * DAYSECS, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $alice = $gen->create_user();
        $bob = $gen->create_user();
        $tutor = $gen->create_user();
        $gen->enrol_user($alice->id, $course->id, 'student', 'manual', $now - 4 * DAYSECS);
        $gen->enrol_user($bob->id, $course->id, 'student');
        $gen->enrol_user($tutor->id, $course->id, 'teacher');
        $context = \context_course::instance($course->id);
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $teacherrole, $context->id);
        $west = $gen->create_group(['courseid' => $course->id]);
        $east = $gen->create_group(['courseid' => $course->id]);
        groups_add_member($west->id, $alice->id);
        groups_add_member($west->id, $tutor->id);
        groups_add_member($east->id, $bob->id);
        $register = $gen->create_module('attendance', ['course' => $course->id, 'grade' => 0]);
        $hidden = $gen->create_module('attendance', ['course' => $course->id, 'visible' => 0]);
        $this->setUser($alice);
        $this->assertEmpty(dashboard::for_user('')['attendance'] ?? []);
        $this->setAdminUser();
        $statusid = $DB->insert_record('attendance_statuses', ['attendanceid' => $register->id,
            'description' => 'Workshop completed', 'acronym' => 'WC']);
        foreach (
            [
            ['West marked', $west->id, -100, $register, true],
            ['West awaiting', $west->id, -90, $register, false],
            ['East only', $east->id, -90, $register, false],
            ['Common session', 0, -110, $register, false],
            ['Before enrolment', $west->id, -6 * DAYSECS, $register, false],
            ['Future', $west->id, DAYSECS, $register, false],
            ['Outside window', $west->id, -8 * DAYSECS, $register, false],
            ['Private activity', $west->id, -90, $hidden, false],
            ] as [$name, $group, $offset, $instance, $marked]
        ) {
            $id = $DB->insert_record('attendance_sessions', ['attendanceid' => $instance->id, 'groupid' => $group,
                'sessdate' => $now + $offset, 'duration' => 60, 'description' => $name, 'descriptionformat' => FORMAT_PLAIN,
                'lasttaken' => $marked ? $now : null]);
            $ids[$name] = $id;
            if ($marked) {
                $DB->insert_record('attendance_log', ['sessionid' => $id, 'studentid' => $alice->id, 'statusid' => $statusid]);
            }
        }
        $this->setUser($alice);
        $rows = dashboard::for_user('')['attendance']['sessions'];
        $this->assertSame(['West awaiting', 'West marked', 'Common session'], array_column($rows, 'name'));
        $this->assertSame(['Not marked', 'Workshop completed', 'Not marked'], array_column($rows, 'status'));
        $this->assertStringContainsString('studentid=' . $alice->id, $rows[0]['url']);
        $this->setUser($bob);
        $this->assertSame(['East only', 'Common session'], array_column(dashboard::for_user('')['attendance']['sessions'], 'name'));
        $this->setUser($tutor);
        $this->assertSame(
            ['West awaiting', 'Before enrolment'],
            array_column(dashboard::for_user('')['attendance']['sessions'], 'name')
        );
        // A register not taken yet stays visible on a short period, while learners see that period only.
        $this->assertContains('Before enrolment', array_column(
            \local_hnddashboard\local\attendance::card([$course->id => $course], 'teacher', $now, $now - HOURSECS)['sessions'],
            'name'
        ));
        $DB->set_field('attendance_sessions', 'lasttaken', $now, ['id' => $ids['West awaiting']]);
        $this->assertSame(['Before enrolment'], array_column(dashboard::for_user('')['attendance']['sessions'], 'name'));
        $this->setAdminUser();
        groups_remove_member($west->id, $tutor->id);
        $this->setUser($tutor);
        $this->assertEmpty(dashboard::for_user('')['attendance'] ?? []);
        $this->setAdminUser();
        $DB->set_field('attendance_statuses', 'visible', 0, ['id' => $statusid]);
        $this->setUser($alice);
        $rows = dashboard::for_user('')['attendance']['sessions'];
        $this->assertSame('Recorded', $rows[1]['status']);
        set_config('showattendance', 0, 'local_hnddashboard');
        $this->assertArrayNotHasKey('attendance', dashboard::for_user(''));
    }
}
