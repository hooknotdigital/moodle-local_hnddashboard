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
 * Core BigBlueButton (mod_bigbluebuttonbn) connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\attendance;
use local_hnddashboard\local\bigbluebutton;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;
use local_hnddashboard\local\zoom;
use mod_bigbluebuttonbn\instance;

#[\PHPUnit\Framework\Attributes\CoversClass(bigbluebutton::class)]
/**
 * Verify service config gate, access/group/wait rules, live-class merge, attendance links and settings.
 *
 * @covers \local_hnddashboard\local\bigbluebutton
 */
final class bigbluebutton_test extends \advanced_testcase {
    /**
     * Configure non-default test service credentials without touching remote networks.
     *
     * @param string $url BigBlueButton server URL.
     * @param string $secret BigBlueButton shared secret.
     */
    private function configure_bbb_service(
        string $url = 'http://127.0.0.1:9/bigbluebutton/',
        string $secret = 'unit-test-bbb-secret'
    ): void {
        set_config('bigbluebuttonbn_server_url', $url);
        set_config('bigbluebuttonbn_shared_secret', $secret);
    }

    /**
     * Create an eligible future or past BBB activity cleanly.
     *
     * @param array $record Activity fields passed to the data generator.
     * @return \stdClass
     */
    private function create_bbb(array $record): \stdClass {
        return $this->getDataGenerator()->create_module('bigbluebuttonbn', $record + [
            'moderators' => 'role:editingteacher,role:teacher',
        ]);
    }

    /**
     * Check that unconfigured or default-demo BBB credentials omit rooms and show setup inventory link.
     */
    public function test_unconfigured_and_invalid_credentials_and_admin_inventory(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!bigbluebutton::enabled()) {
            $this->markTestSkipped('Core mod_bigbluebuttonbn is disabled.');
        }

        set_config('showbigbluebutton', 1, 'local_hnddashboard');
        $this->configure_bbb_service('', '');
        $this->assertFalse(bigbluebutton::has_service_config());
        $this->assertFalse(bigbluebutton::configured());

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Acoustic Ecology']);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $future = time() + 2 * HOURSECS;
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Blocked unconfigured room',
            'type' => instance::TYPE_ALL,
            'openingtime' => $future,
            'closingtime' => $future + HOURSECS,
        ]);

        // Unconfigured empty credentials: omitted for users, setup state for admin.
        $bbbname = get_string('mod_bigbluebuttonbn', 'local_hnddashboard');
        $adminlist = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(get_string('sourcesetup', 'local_hnddashboard'), $adminlist[$bbbname]['status']);
        $this->assertStringContainsString('modsettingbigbluebuttonbn', $adminlist[$bbbname]['url']);

        $this->setUser($student);
        $this->assertSame([], bigbluebutton::meetings([$course->id => $course], $future - 1800));

        // Default Blindside demo endpoint is rejected by server_credentials_invalid().
        $this->setAdminUser();
        $this->configure_bbb_service('https://test-moodle.blindsidenetworks.com/bigbluebutton/', 'secret');
        $this->assertFalse(bigbluebutton::has_service_config());
        $this->setUser($student);
        $this->assertSame([], bigbluebutton::meetings([$course->id => $course], $future - 1800));

        // Valid service credentials unlock discovery and switch inventory away from setup.
        $this->setAdminUser();
        $this->configure_bbb_service();
        $this->assertTrue(bigbluebutton::has_service_config());
        $adminlist = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string(
                'sourceworkingtested',
                'local_hnddashboard',
                get_string('sourceinstances', 'local_hnddashboard', 1)
            ),
            $adminlist[$bbbname]['status']
        );
    }

    /**
     * Check exclusions, separate groups, open-ended 2h window, and wait-for-moderator rules.
     */
    public function test_exclusions_wait_for_moderator_and_separategroups(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!bigbluebutton::enabled()) {
            $this->markTestSkipped('Core mod_bigbluebuttonbn is disabled.');
        }

        $this->configure_bbb_service();
        set_config('showbigbluebutton', 1, 'local_hnddashboard');
        $future = time() + 4 * DAYSECS;
        $clock = $this->mock_clock_with_frozen($future);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Wetland Studies']);
        $groupcourse = $gen->create_course([
            'fullname' => 'Cohort Lab',
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $student = $gen->create_user();
        $teacher = $gen->create_user();
        $nogroupstudent = $gen->create_user();
        $nogroupteacher = $gen->create_user();

        $gen->enrol_user($student->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $gen->enrol_user($student->id, $groupcourse->id, 'student');
        $gen->enrol_user($nogroupstudent->id, $groupcourse->id, 'student');
        $gen->enrol_user($nogroupteacher->id, $groupcourse->id, 'teacher');
        $teacherroleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'moodle/site:accessallgroups',
            CAP_PROHIBIT,
            $teacherroleid,
            \context_course::instance($groupcourse->id)->id
        );

        $west = $gen->create_group(['courseid' => $groupcourse->id, 'name' => 'West']);
        groups_add_member($west->id, $student->id);

        // Exclusions.
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Recordings archive',
            'type' => instance::TYPE_RECORDING_ONLY,
            'openingtime' => $future + HOURSECS,
            'closingtime' => $future + 2 * HOURSECS,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Unscheduled room',
            'type' => instance::TYPE_ALL,
            'openingtime' => 0,
            'closingtime' => 0,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Ended room',
            'type' => instance::TYPE_ROOM_ONLY,
            'openingtime' => $future - 2 * HOURSECS,
            'closingtime' => $future - 60,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Expired open-ended room',
            'type' => instance::TYPE_ROOM_ONLY,
            'openingtime' => $future - 2 * HOURSECS - 60,
            'closingtime' => 0,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Hidden room',
            'type' => instance::TYPE_ALL,
            'visible' => 0,
            'openingtime' => $future + HOURSECS,
            'closingtime' => $future + 2 * HOURSECS,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Next fortnight seminar',
            'type' => instance::TYPE_ALL,
            'openingtime' => $future + 8 * DAYSECS,
            'closingtime' => $future + 8 * DAYSECS + HOURSECS,
        ]);

        // Inclusions: live without wait, live with wait, scheduled future, and separate-groups room.
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Open studio drop-in',
            'type' => instance::TYPE_ROOM_ONLY,
            'wait' => 0,
            'openingtime' => $future - 1800,
            'closingtime' => 0,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Moderated seminar',
            'type' => instance::TYPE_ALL,
            'wait' => 1,
            'openingtime' => $future - 900,
            'closingtime' => $future + 1800,
        ]);
        $this->create_bbb([
            'course' => $course->id,
            'name' => 'Upcoming lab check-in',
            'type' => instance::TYPE_ALL,
            'wait' => 1,
            'openingtime' => $future + 2 * DAYSECS,
            'closingtime' => $future + 2 * DAYSECS + HOURSECS,
        ]);
        $this->create_bbb([
            'course' => $groupcourse->id,
            'name' => 'Team huddle',
            'type' => instance::TYPE_ROOM_ONLY,
            'wait' => 0,
            'openingtime' => $future + DAYSECS,
            'closingtime' => $future + DAYSECS + HOURSECS,
        ]);

        $this->setUser($student);
        $studentmeetings = bigbluebutton::meetings([$course->id => $course, $groupcourse->id => $groupcourse], $future);
        $this->assertSame(
            ['Open studio drop-in', 'Moderated seminar', 'Team huddle', 'Upcoming lab check-in'],
            array_column($studentmeetings, 'name')
        );
        $this->assertTrue($studentmeetings[0]['live']);
        $this->assertSame('Live now', $studentmeetings[0]['status']);
        $this->assertFalse($studentmeetings[1]['live']);
        $this->assertTrue($studentmeetings[1]['waiting']);
        $this->assertSame('Wait for moderator', $studentmeetings[1]['status']);
        $this->assertFalse($studentmeetings[2]['live']);
        $this->assertSame('Scheduled', $studentmeetings[2]['status']);

        // Moderators can force join a wait=1 open room so they see "Live now".
        $this->setUser($teacher);
        $teachermeetings = bigbluebutton::meetings([$course->id => $course], $future);
        $this->assertSame(
            ['Open studio drop-in', 'Moderated seminar', 'Upcoming lab check-in'],
            array_column($teachermeetings, 'name')
        );
        $this->assertTrue($teachermeetings[1]['live']);
        $this->assertFalse($teachermeetings[1]['waiting']);
        $this->assertSame('Live now', $teachermeetings[1]['status']);

        // Users outside any group in SEPARATEGROUPS lose access.
        $this->setUser($nogroupstudent);
        $this->assertSame([], bigbluebutton::meetings([$groupcourse->id => $groupcourse], $future));
        $this->setUser($nogroupteacher);
        $this->assertSame([], bigbluebutton::meetings([$groupcourse->id => $groupcourse], $future));
        unset($clock);
    }

    /**
     * Check dashboard merge with priority, attendance shortcuts, timeline dedupe, settings and disable toggle.
     */
    public function test_dashboard_merge_priority_attendance_and_switches(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!bigbluebutton::enabled()) {
            $this->markTestSkipped('Core mod_bigbluebuttonbn is disabled.');
        }

        $this->configure_bbb_service();
        set_config('showpriority', 1, 'local_hnddashboard');
        set_config('showactions', 1, 'local_hnddashboard');
        set_config('showzoom', 1, 'local_hnddashboard');
        set_config('showbigbluebutton', 1, 'local_hnddashboard');
        set_config('showattendance', 1, 'local_hnddashboard');

        // Keep openingtime strictly after wall-clock time() so offline calendar lib never probes BBB server.
        $base = time() + 6 * HOURSECS;
        $now = $base + 300;
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Remote Sensing']);
        $student = $gen->create_user();
        $teacher = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');

        // Assign due in 3 days; live BBB room beats assign and upcoming BBB stays in card.
        $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Calibration exercise',
            'duedate' => $now + 3 * DAYSECS,
        ]);
        $livebbb = $this->create_bbb([
            'course' => $course->id,
            'name' => 'Sensor studio live',
            'type' => instance::TYPE_ALL,
            'wait' => 0,
            'openingtime' => $base,
            'closingtime' => $now + HOURSECS,
        ]);
        $upcomingstart = $now + 2 * DAYSECS;
        $upcomingbbb = $this->create_bbb([
            'course' => $course->id,
            'name' => 'Review studio BBB',
            'type' => instance::TYPE_ALL,
            'wait' => 0,
            'openingtime' => $upcomingstart,
            'closingtime' => $upcomingstart + HOURSECS,
        ]);

        // BBB alone works without Zoom and omits BBB calendar events from Upcoming Actions.
        $this->setUser($student);
        $solostudent = dashboard::for_user('student', $now);
        $this->assertTrue($solostudent['priority']['isbbb']);
        $this->assertSame('Sensor studio live', $solostudent['priority']['name']);
        $this->assertSame(['Review studio BBB'], array_column($solostudent['meetings'], 'name'));
        $this->assertSame(['Calibration exercise is due'], array_column($solostudent['actions'], 'name'));

        // Optional Attendance shortcut attaches cleanly when one unambiguous register exists.
        if (integrations::supports('mod_attendance', attendance::VERSION)) {
            $att = $gen->create_module('attendance', ['course' => $course->id, 'name' => 'Lab roll']);
            global $DB;
            $DB->insert_record('attendance_sessions', (object)[
                'attendanceid' => $att->id,
                'groupid' => 0,
                'sessdate' => $upcomingstart,
                'duration' => HOURSECS,
                'lasttaken' => 0,
                'description' => 'Review roll',
                'descriptionformat' => FORMAT_HTML,
                'timemodified' => $now,
            ]);
            $this->setUser($teacher);
            $teacherdata = dashboard::for_user('teacher', $now);
            $this->assertStringContainsString(
                '/mod/attendance/take.php',
                $teacherdata['meetings'][0]['registerurl']
            );
            $this->assertSame('Take attendance', $teacherdata['meetings'][0]['registerlabel']);

            // A second overlapping register makes matching ambiguous -> omitted.
            $DB->insert_record('attendance_sessions', (object)[
                'attendanceid' => $att->id,
                'groupid' => 0,
                'sessdate' => $upcomingstart + 300,
                'duration' => HOURSECS,
                'lasttaken' => 0,
                'description' => 'Second roll',
                'descriptionformat' => FORMAT_HTML,
                'timemodified' => $now,
            ]);
            $ambiguous = dashboard::for_user('teacher', $now);
            $this->assertArrayNotHasKey('registerurl', $ambiguous['meetings'][0]);
        }

        // Optional Zoom + BBB are listed together in date order, each with its source.
        if (integrations::supports('mod_zoom', zoom::VERSION)) {
            set_config('clientid', 'cid', 'zoom');
            set_config('clientsecret', 'csec', 'zoom');
            set_config('accountid', 'aid', 'zoom');
            set_config('utmost', 0, 'zoom');
            $gen->create_module('zoom', [
                'course' => $course->id,
                'name' => 'Zoom lab debrief',
                'start_time' => $now + DAYSECS,
                'duration' => HOURSECS,
                'recurring' => 0,
                'exists_on_zoom' => 1,
            ]);
            $this->setUser($student);
            $mixed = dashboard::for_user('student', $now);
            $this->assertSame(
                ['Zoom lab debrief', 'Review studio BBB'],
                array_column($mixed['meetings'], 'name')
            );
            $this->assertSame(
                ['Zoom', 'BigBlueButton'],
                array_column($mixed['meetings'], 'source')
            );
        }

        // Site toggle showbigbluebutton=0 hides BBB cleanly while keeping core actions.
        $this->setAdminUser();
        set_config('showbigbluebutton', 0, 'local_hnddashboard');
        $this->setUser($student);
        $hiddenbbb = dashboard::for_user('student', $now);
        foreach ($hiddenbbb['meetings'] ?? [] as $row) {
            $this->assertNotSame('bigbluebutton', $row['provider']);
        }
        if (!empty($hiddenbbb['priority'])) {
            $this->assertEmpty($hiddenbbb['priority']['isbbb'] ?? false);
        }

        // Disabling mod_bigbluebuttonbn hides rooms and marks admin inventory disabled.
        $this->setAdminUser();
        set_config('showbigbluebutton', 1, 'local_hnddashboard');
        \core\plugininfo\mod::enable_plugin('bigbluebuttonbn', 0);
        try {
            $this->setUser($student);
            $this->assertSame([], bigbluebutton::meetings([$course->id => $course], $now));
            $this->setAdminUser();
            $adminlist = array_column(integrations::inventory(), null, 'name');
            $this->assertSame(
                get_string('sourcedisabled', 'local_hnddashboard'),
                $adminlist[get_string('mod_bigbluebuttonbn', 'local_hnddashboard')]['status']
            );
        } finally {
            \core\plugininfo\mod::enable_plugin('bigbluebuttonbn', 1);
        }
        $this->assertNotEmpty($livebbb->id);
        $this->assertNotEmpty($upcomingbbb->id);
    }

    public function test_a_room_open_all_term_is_a_class_on_its_first_day_only(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!bigbluebutton::enabled()) {
            $this->markTestSkipped('Core mod_bigbluebuttonbn is disabled.');
        }
        $this->configure_bbb_service();
        set_config('showbigbluebutton', 1, 'local_hnddashboard');
        set_config('showpriority', 1, 'local_hnddashboard');
        $start = time() + DAYSECS;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $this->create_bbb(['course' => $course->id, 'name' => 'Term room', 'type' => instance::TYPE_ALL, 'wait' => 1,
            'openingtime' => $start, 'closingtime' => $start + 90 * DAYSECS]);
        $this->setUser($student);
        $names = static fn(int $now): array => array_column(bigbluebutton::meetings([$course->id => $course], $now), 'name');
        $this->assertSame(['Term room'], $names($start - HOURSECS));
        $this->assertSame(['Term room'], $names($start + HOURSECS));
        $this->assertSame([], $names($start + DAYSECS));

        // While the room waits for a moderator it says so, and is not called overdue.
        $this->mock_clock_with_frozen($start + HOURSECS);
        $first = dashboard::for_user('student')['priority'];
        $this->assertSame(['Wait for moderator', 'info'], [$first['chip'], $first['tone']]);
    }
}
