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
 * Optional Zoom meeting connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\attendance;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;
use local_hnddashboard\local\zoom;

#[\PHPUnit\Framework\Attributes\CoversClass(zoom::class)]
/**
 * Tests use the real external schema when the verified release is installed.
 *
 * @covers \local_hnddashboard\local\zoom
 */
final class zoom_test extends \advanced_testcase {
    /**
     * Populate fake Zoom credentials and enable Zoom-related dashboard switches for tests.
     */
    private function configure_zoom(): void {
        set_config('clientid', 'phpunit-client', 'zoom');
        set_config('clientsecret', 'phpunit-secret', 'zoom');
        set_config('accountid', 'phpunit-account', 'zoom');
        set_config('firstabletojoin', 15, 'zoom');
        set_config('showzoom', 1, 'local_hnddashboard');
        set_config('showpriority', 1, 'local_hnddashboard');
        set_config('showactions', 1, 'local_hnddashboard');
    }

    public function test_unconfigured_provider_is_skipped_and_reported_to_admin(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_zoom', zoom::VERSION)) {
            $this->markTestSkipped('Optional Zoom build ' . zoom::VERSION . '.');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $now = time();
        $this->mock_clock_with_frozen($now);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Unconfigured class',
            'start_time' => $now + HOURSECS, 'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        set_config('clientid', '', 'zoom');
        set_config('clientsecret', '', 'zoom');
        set_config('accountid', '', 'zoom');
        set_config('showzoom', 1, 'local_hnddashboard');
        set_config('showintegrations', 1, 'local_hnddashboard');

        $inventory = array_column(dashboard::for_user('admin')['integrations'], null, 'name');
        $entry = $inventory[get_string('mod_zoom', 'local_hnddashboard')];
        $this->assertSame(get_string('sourcesetup', 'local_hnddashboard'), $entry['status']);
        $this->assertStringContainsString('section=modsettingzoom', $entry['url']);

        $this->setUser($student);
        $data = dashboard::for_user('student');
        $this->assertEmpty($data['meetings'] ?? []);
        $this->assertArrayNotHasKey('priority', $data);
        $this->assertSame([], $data['actions']);

        $this->configure_zoom();
        set_config('utmost', 1, 'zoom');
        set_config('licensesnumber', 0, 'zoom');
        $this->assertFalse(zoom::configured());
        set_config('licensesnumber', 5, 'zoom');
        $this->assertTrue(zoom::configured());
    }

    public function test_visibility_states_expiry_recurring_priority_and_switch_isolation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_zoom', zoom::VERSION)) {
            $this->markTestSkipped('Optional Zoom build ' . zoom::VERSION . '.');
        }
        $this->configure_zoom();
        set_config('enableavailability', 1);
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $othercourse = $gen->create_course();
        $west = $gen->create_group(['courseid' => $course->id]);
        $east = $gen->create_group(['courseid' => $course->id]);
        $alice = $gen->create_user(['timezone' => 'Asia/Kolkata']);
        $bob = $gen->create_user();
        $gen->enrol_user($alice->id, $course->id, 'student');
        $gen->enrol_user($bob->id, $course->id, 'student');
        $gen->enrol_user($alice->id, $othercourse->id, 'editingteacher');
        groups_add_member($west->id, $alice->id);
        groups_add_member($east->id, $bob->id);

        $westonly = json_encode(\core_availability\tree::get_root_json([
            \availability_group\condition::get_json($west->id),
        ], \core_availability\tree::OP_AND, true));

        $gen->create_module('assign', [
            'course' => $course->id, 'name' => 'Written report', 'duedate' => $now + 2 * DAYSECS,
        ]);
        $live = $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Live briefing', 'start_time' => $now - 300,
            'duration' => HOURSECS, 'exists_on_zoom' => 1, 'availability' => $westonly,
            'join_url' => 'https://example.invalid/secret-join', 'password' => '999999',
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Join window class', 'start_time' => $now + 600,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        $recurring = $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Weekly studio', 'start_time' => $now - 7 * DAYSECS,
            'duration' => HOURSECS, 'recurring' => 1, 'recurrence_type' => 2, 'exists_on_zoom' => 1,
        ]);
        $DB->insert_record('event', [
            'name' => 'Weekly studio', 'description' => 'Weekly studio', 'format' => FORMAT_PLAIN,
            'modulename' => 'zoom', 'instance' => $recurring->id,
            'courseid' => $course->id, 'eventtype' => 'zoom', 'type' => CALENDAR_EVENT_TYPE_ACTION,
            'timestart' => $now + 3 * DAYSECS, 'timeduration' => HOURSECS, 'visible' => 1,
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Drop-in room', 'start_time' => 0,
            'duration' => 0, 'recurring' => 1, 'recurrence_type' => 0, 'exists_on_zoom' => 1,
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Cancelled room', 'start_time' => $now + 1200,
            'duration' => HOURSECS, 'exists_on_zoom' => 0,
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Draft meeting', 'start_time' => $now + 1200,
            'duration' => HOURSECS, 'exists_on_zoom' => 1, 'visible' => 0,
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Ended class', 'start_time' => $now - 7200,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Next month class', 'start_time' => $now + 14 * DAYSECS,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        $gen->create_module('zoom', [
            'course' => $othercourse->id, 'name' => 'Teacher seminar', 'start_time' => $now + 1800,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);

        $this->setUser($alice);
        $studentdata = dashboard::for_user('student');
        $this->assertTrue($studentdata['priority']['iszoom']);
        $this->assertSame('Live briefing', $studentdata['priority']['name']);
        $this->assertSame(get_string('zoomlive', 'local_hnddashboard'), $studentdata['priority']['status']);
        $this->assertStringEndsWith('/mod/zoom/view.php?id=' . $live->cmid, $studentdata['priority']['url']);
        $this->assertArrayNotHasKey('join_url', $studentdata['priority']);
        $this->assertArrayNotHasKey('password', $studentdata['priority']);
        $this->assertSame(['Join window class', 'Weekly studio'], array_column($studentdata['meetings'], 'name'));
        $this->assertSame(get_string('zoomopen', 'local_hnddashboard'), $studentdata['meetings'][0]['status']);
        $this->assertSame(get_string('zoomscheduled', 'local_hnddashboard'), $studentdata['meetings'][1]['status']);
        $this->assertSame(['Written report is due'], array_column($studentdata['actions'], 'name'));

        $teacherdata = dashboard::for_user('teacher');
        $this->assertSame('Teacher seminar', $teacherdata['priority']['name']);
        $this->assertEmpty($teacherdata['meetings'] ?? []);

        $this->setUser($bob);
        $bobdata = dashboard::for_user('student');
        $this->assertSame('Join window class', $bobdata['priority']['name']);
        $this->assertSame(['Weekly studio'], array_column($bobdata['meetings'], 'name'));

        // Turning off Zoom removes both the card and any Zoom calendar fallback.
        set_config('showzoom', 0, 'local_hnddashboard');
        $this->setUser($alice);
        $disabled = dashboard::for_user('student');
        $this->assertEmpty($disabled['meetings'] ?? []);
        $this->assertSame('Written report is due', $disabled['priority']['name']);
        $this->assertEmpty($disabled['priority']['iszoom'] ?? false);
        $this->assertSame([], $disabled['actions']);

        // Once the live class expires, priority falls back to the earlier Moodle action while later Zoom stays in its card.
        set_config('showzoom', 1, 'local_hnddashboard');
        $this->mock_clock_with_frozen($now + 2 * HOURSECS);
        $after = dashboard::for_user('student');
        $this->assertSame('Written report is due', $after['priority']['name']);
        $this->assertEmpty($after['priority']['iszoom'] ?? false);
        $this->assertSame(['Weekly studio'], array_column($after['meetings'], 'name'));

        // Once all meetings expire or move past the seven-day window, the Zoom card omits itself.
        $this->mock_clock_with_frozen($now + 4 * DAYSECS);
        $done = dashboard::for_user('student');
        $this->assertEmpty($done['meetings'] ?? []);
        $this->assertArrayNotHasKey('priority', $done);
    }

    public function test_a_cancelled_class_is_no_longer_reported_as_moved(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_zoom', zoom::VERSION)) {
            $this->markTestSkipped('Optional Zoom build ' . zoom::VERSION . '.');
        }
        $this->configure_zoom();
        set_config('showupdates', 1, 'local_hnddashboard');
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        get_log_manager(true);
        $this->preventResetByRollback();
        $now = time();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $class = $gen->create_module('zoom', ['course' => $course->id, 'name' => 'Moved class',
            'start_time' => $now + DAYSECS, 'duration' => HOURSECS, 'exists_on_zoom' => 1]);
        get_log_manager()->dispose();
        $DB->set_field('logstore_standard_log', 'timecreated', $now - 2 * HOURSECS);
        $eventid = $DB->get_field('event', 'id', ['modulename' => 'zoom', 'instance' => $class->id], MUST_EXIST);
        $start = $now + 2 * DAYSECS;
        \calendar_event::load($eventid)->update((object)['id' => $eventid, 'timestart' => $start, 'timesort' => $start], false);
        get_log_manager()->dispose();

        $this->setUser($learner);
        $updates = static fn(): array => array_column(dashboard::for_user('student')['updates']['items'] ?? [], 'name');
        $this->assertSame(['Moved class'], $updates());
        $DB->set_field('zoom', 'exists_on_zoom', 0, ['id' => $class->id]);
        $this->assertSame([], $updates());
    }

    public function test_teacher_attendance_register_shortcut_requires_single_permitted_match(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (
            !integrations::supports('mod_zoom', zoom::VERSION) ||
                !integrations::supports('mod_attendance', attendance::VERSION)
        ) {
            $this->markTestSkipped('Optional Zoom and Attendance fixtures.');
        }
        $this->configure_zoom();
        set_config('showattendance', 1, 'local_hnddashboard');
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['startdate' => $now - 7 * DAYSECS, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $west = $gen->create_group(['courseid' => $course->id]);
        $east = $gen->create_group(['courseid' => $course->id]);
        $groupteacher = $gen->create_user();
        $editingteacher = $gen->create_user();
        $student = $gen->create_user();
        $gen->enrol_user($groupteacher->id, $course->id, 'teacher');
        $gen->enrol_user($editingteacher->id, $course->id, 'editingteacher');
        $gen->enrol_user($student->id, $course->id, 'student');
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $teacherrole, \context_course::instance($course->id)->id);
        groups_add_member($west->id, $groupteacher->id);
        groups_add_member($west->id, $student->id);

        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Field briefing', 'start_time' => $now + 1800,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        $register = $gen->create_module('attendance', ['course' => $course->id, 'grade' => 0]);
        $westsess = $DB->insert_record('attendance_sessions', [
            'attendanceid' => $register->id, 'groupid' => $west->id, 'sessdate' => $now + 1800,
            'duration' => HOURSECS, 'description' => 'West check-in', 'descriptionformat' => FORMAT_PLAIN,
        ]);
        $DB->insert_record('attendance_sessions', [
            'attendanceid' => $register->id, 'groupid' => $east->id, 'sessdate' => $now + 1800,
            'duration' => HOURSECS, 'description' => 'East check-in', 'descriptionformat' => FORMAT_PLAIN,
        ]);

        // Restricted teacher sees only West -> unambiguous match.
        $this->setUser($groupteacher);
        $teacherview = dashboard::for_user('teacher');
        $this->assertStringContainsString('sessionid=' . $westsess, $teacherview['priority']['registerurl']);
        $this->assertSame(get_string('takeattendance', 'local_hnddashboard'), $teacherview['priority']['registerlabel']);

        // Editing teacher sees both West and East at the same time -> ambiguous -> shortcut omitted.
        $this->setUser($editingteacher);
        $editingview = dashboard::for_user('teacher');
        $this->assertArrayNotHasKey('registerurl', $editingview['priority']);

        // Learners never receive a teacher register shortcut.
        $this->setUser($student);
        $this->assertArrayNotHasKey('registerurl', dashboard::for_user('student')['priority']);

        // Disabling Attendance removes the register shortcut while keeping the Zoom meeting.
        $this->setUser($groupteacher);
        set_config('showattendance', 0, 'local_hnddashboard');
        $noatt = dashboard::for_user('teacher');
        $this->assertSame('Field briefing', $noatt['priority']['name']);
        $this->assertArrayNotHasKey('registerurl', $noatt['priority']);
    }
}
