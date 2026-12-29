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
 * Workspace isolation regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\cards;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\layout;
use local_hnddashboard\local\period;
use local_hnddashboard\local\site_activity;

#[\PHPUnit\Framework\Attributes\CoversClass(dashboard::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(site_activity::class)]
/**
 * Role resolution and group-boundary regression tests.
 *
 * @covers \local_hnddashboard\local\dashboard
 * @covers \local_hnddashboard\local\site_activity
 */
final class dashboard_test extends \advanced_testcase {
    /**
     * Page data as the template receives it, in the standard layout.
     *
     * @param array $data Data from dashboard::for_user().
     * @return array
     */
    private static function arranged(array $data): array {
        return cards::arrange($data, new layout($data['view'], get_config('local_hnddashboard')), false);
    }

    /**
     * Allocate a marker to a learner, where this version of Moodle keeps it.
     *
     * @param int $assignid Assignment ID.
     * @param int $learnerid Learner's user ID.
     * @param int $markerid Marker's user ID.
     */
    private static function allocate(int $assignid, int $learnerid, int $markerid): void {
        global $DB;
        if ($DB->get_manager()->table_exists('assign_allocated_marker')) {
            $DB->insert_record('assign_allocated_marker', (object)[
                'assignment' => $assignid, 'student' => $learnerid, 'marker' => $markerid,
            ]);
            return;
        }
        $key = ['assignment' => $assignid, 'userid' => $learnerid];
        if (!$DB->record_exists('assign_user_flags', $key)) {
            $DB->insert_record('assign_user_flags', (object)$key);
        }
        $DB->set_field('assign_user_flags', 'allocatedmarker', $markerid, $key);
    }

    public function test_administrators_preview_every_page_before_switching_on(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/local/hnddashboard/index.php');
        $PAGE->set_context(\context_system::instance());
        set_config('enabled', 0, 'local_hnddashboard');
        $this->assertSame(['admin', 'teacher', 'student'], dashboard::views());
        $this->assertSame('admin', dashboard::for_user('')['view']);
        foreach (['teacher', 'student'] as $view) {
            $data = dashboard::for_user($view);
            $this->assertCount(3, $data['views']);
            $html = $PAGE->get_renderer('core')->render_from_template('local_hnddashboard/dashboard', self::arranged($data));
            $this->assertStringContainsString(get_string('previewempty', 'local_hnddashboard'), $html);
        }
        // With a course of their own there is something to see.
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user(get_admin()->id, $course->id, 'student');
        $this->assertFalse(dashboard::for_user('student')['previewempty']);
        // Once it is on, the pages follow the courses.
        set_config('enabled', 1, 'local_hnddashboard');
        $this->assertSame(['admin', 'student'], dashboard::views());
    }

    public function test_the_chosen_period_is_a_button_of_the_theme(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/local/hnddashboard/index.php');
        $PAGE->set_context(\context_system::instance());
        $this->setUser($this->getDataGenerator()->create_user());
        $html = $PAGE->get_renderer('core')->render_from_template(
            'local_hnddashboard/dashboard',
            self::arranged(dashboard::for_user(''))
        );
        $this->assertStringContainsString('class="btn btn-primary" name="period" value="week" aria-pressed="true"', $html);
        $this->assertSame(1, substr_count($html, 'class="btn btn-primary" name="period"'));
    }

    public function test_each_workspace_only_lists_its_own_courses(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $learn = $gen->create_course(['fullname' => 'Learning course']);
        $teach = $gen->create_course(['fullname' => 'Teaching course']);
        $gen->enrol_user($user->id, $learn->id, 'student');
        $gen->enrol_user($user->id, $teach->id, 'editingteacher');
        $this->setUser($user);
        set_config('showcourses', 1, 'local_hnddashboard');

        $data = dashboard::for_user('');
        $this->assertSame('teacher', $data['view']);
        $this->assertSame(['Teaching course'], array_column($data['courses'], 'name'));
        $this->assertSame(['Learning course'], array_column(dashboard::for_user('student')['courses'], 'name'));
        $this->expectException(\moodle_exception::class);
        dashboard::for_user('admin');
    }

    public function test_separate_group_assignment_without_shared_groups_is_omitted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $user = $gen->create_user();
        $student = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'teacher');
        $gen->enrol_user($student->id, $course->id, 'student');
        $context = \context_course::instance($course->id);
        $role = $GLOBALS['DB']->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $role->id, $context->id);
        $assign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Restricted grading',
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);
        $group = $gen->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $student->id);
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $assign->cmid,
            'userid' => $student->id,
            'status' => 'submitted',
            'onlinetext' => 'Group submission.',
        ]);
        set_config('showgrading', 1, 'local_hnddashboard');
        $this->setUser($user);
        set_config('showgradingchart', 1, 'local_hnddashboard');
        $empty = dashboard::for_user('teacher');
        $this->assertSame([], $empty['assignments']);
        $this->assertArrayNotHasKey('gradingchart', $empty);

        $this->setAdminUser();
        groups_add_member($group->id, $user->id);
        $this->setUser($user);
        $rows = dashboard::for_user('teacher')['assignments'];
        $this->assertSame(['Restricted grading'], array_column($rows, 'name'));
        $this->assertSame(get_string('awaitinggrading', 'local_hnddashboard', 1), $rows[0]['status']);
        $chart = dashboard::for_user('teacher')['gradingchart'];
        $this->assertTrue($chart['rows'][0]['known']);
        $this->assertSame(1, $chart['rows'][0]['count']);
        $this->setAdminUser();
        $marked = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Allocated marking',
            'markingworkflow' => 1, 'markingallocation' => 1, 'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0]);
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $marked->cmid,
            'userid' => $student->id,
            'status' => 'submitted',
            'onlinetext' => 'For one marker.',
        ]);
        // The learner has another marker or none, so this marker has nothing to do.
        $this->setUser($user);
        $this->assertSame(['Restricted grading'], array_column(dashboard::for_user('teacher')['assignments'], 'name'));

        $this->setAdminUser();
        self::allocate((int)$marked->id, (int)$student->id, (int)$user->id);
        $this->setUser($user);
        $data = dashboard::for_user('teacher');
        $allocated = array_column($data['gradingchart']['rows'], null, 'name')['Allocated marking'];
        $this->assertSame(1, $allocated['count']);
        $this->assertTrue($allocated['known']);
        $this->assertSame('1 new', array_column($data['assignments'], 'newlabel', 'name')['Allocated marking']);
        set_config('showgradingchart', 0, 'local_hnddashboard');
        $data = dashboard::for_user('teacher');
        $this->assertArrayNotHasKey('gradingchart', $data);
        $this->assertCount(2, $data['assignments']);
        set_config('showgradingchart', 1, 'local_hnddashboard');
        set_config('showgrading', 0, 'local_hnddashboard');
        $this->assertArrayNotHasKey('gradingchart', dashboard::for_user('teacher'));
    }

    public function test_grading_queue_filters_zeros_sorts_highest_first_and_hides_empty_charts(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/local/hnddashboard/index.php');
        $PAGE->set_context(\context_system::instance());
        $renderer = $PAGE->get_renderer('core');
        set_config('showgrading', 1, 'local_hnddashboard');
        set_config('showgradingchart', 1, 'local_hnddashboard');
        set_config('showcourses', 0, 'local_hnddashboard');

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Field Grading Lab']);
        $teacher = $gen->create_user();
        $s1 = $gen->create_user();
        $s2 = $gen->create_user();
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $gen->enrol_user($s1->id, $course->id, 'student');
        $gen->enrol_user($s2->id, $course->id, 'student');

        $zeroassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Zero awaiting',
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);
        $oneassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'One awaiting',
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);
        $twoassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Two awaiting',
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        // Case 1: none waiting -> empty list, "Nothing to grade", no bars.
        $this->setUser($teacher);
        $none = dashboard::for_user('teacher');
        $this->assertSame([], $none['assignments']);
        $this->assertArrayNotHasKey('gradingchart', $none);
        $nonehtml = $renderer->render_from_template('local_hnddashboard/dashboard', self::arranged($none));
        $this->assertStringContainsString(get_string('nograding', 'local_hnddashboard'), $nonehtml);
        $this->assertStringNotContainsString('hnd-track', $nonehtml);

        // Case 2: no reliable count only (marking allocation) -> listed while work waits, with a link and no bars.
        $this->setAdminUser();
        $allocated = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Allocated queue',
            'markingworkflow' => 1,
            'markingallocation' => 1,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);
        $this->setUser($teacher);
        $this->assertSame([], dashboard::for_user('teacher')['assignments']);
        $this->setAdminUser();
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $allocated->cmid,
            'userid' => $s1->id,
            'status' => 'submitted',
            'onlinetext' => 'For any marker.',
        ]);
        $this->setUser($teacher);
        $uncounted = dashboard::for_user('teacher');
        $this->assertSame(['Allocated queue'], array_column($uncounted['assignments'], 'name'));
        $this->assertNull($uncounted['assignments'][0]['count']);
        $this->assertSame(get_string('opengrading', 'local_hnddashboard'), $uncounted['assignments'][0]['status']);
        $this->assertArrayNotHasKey('gradingchart', $uncounted);
        $uncountedhtml = $renderer->render_from_template('local_hnddashboard/dashboard', self::arranged($uncounted));
        $this->assertStringContainsString('Allocated queue', $uncountedhtml);
        $this->assertStringContainsString(get_string('opengrading', 'local_hnddashboard'), $uncountedhtml);
        $this->assertStringNotContainsString(get_string('nograding', 'local_hnddashboard'), $uncountedhtml);
        $this->assertStringNotContainsString('hnd-track', $uncountedhtml);

        // Case 3: some waiting -> 0 excluded, highest count first, allocated after known counts, bars shown.
        $this->setAdminUser();
        $assigngen = $gen->get_plugin_generator('mod_assign');
        $assigngen->create_submission([
            'cmid' => $oneassign->cmid,
            'userid' => $s1->id,
            'status' => 'submitted',
            'onlinetext' => 'First.',
        ]);
        foreach ([$s1, $s2] as $student) {
            $assigngen->create_submission([
                'cmid' => $twoassign->cmid,
                'userid' => $student->id,
                'status' => 'submitted',
                'onlinetext' => 'Submitted.',
            ]);
        }
        $this->setUser($teacher);
        $some = dashboard::for_user('teacher');
        $this->assertSame(
            ['Two awaiting', 'One awaiting', 'Allocated queue'],
            array_column($some['assignments'], 'name')
        );
        $this->assertSame([2, 1, null], array_column($some['assignments'], 'count'));
        $this->assertNotContains('Zero awaiting', array_column($some['assignments'], 'name'));
        $this->assertTrue($some['gradingchart']['rows'][0]['known']);
        $this->assertTrue($some['gradingchart']['rows'][1]['known']);
        $this->assertFalse($some['gradingchart']['rows'][2]['known']);
        $this->assertSame(['2 new', '1 new', ''], array_column($some['assignments'], 'newlabel'));
        $somehtml = $renderer->render_from_template('local_hnddashboard/dashboard', self::arranged($some));
        $this->assertSame(2, substr_count($somehtml, 'hnd-track'));
        $this->assertStringContainsString('2 awaiting grading', $somehtml);
        $this->assertNotEmpty($zeroassign->id);
    }

    public function test_dates_close_to_today_are_short(): void {
        $this->resetAfterTest();
        $now = time();
        $near = $now + 2 * DAYSECS;
        $far = $now + 30 * DAYSECS;
        $this->assertSame(userdate($near, get_string('strftimerecent', 'langconfig')), dashboard::format_date($near, $now));
        $this->assertSame(userdate($far), dashboard::format_date($far, $now));
        $this->assertSame(
            userdate($near, get_string('strftimedateshort', 'langconfig')),
            dashboard::format_date($near, $now, false)
        );
        $this->assertSame(
            userdate($far, get_string('strftimedate', 'langconfig')),
            dashboard::format_date($far, $now, false)
        );
    }

    public function test_greeting_follows_the_effective_user_timezone_at_each_boundary(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['timezone' => 'Asia/Kolkata', 'firstname' => 'Jaya']);
        $this->setUser($user);
        set_config('showgreeting', 1, 'local_hnddashboard');
        $zone = new \DateTimeZone('Asia/Kolkata');
        foreach (
            ['04:59' => 'welcome', '05:00' => 'morning', '11:59' => 'morning', '12:00' => 'afternoon',
                '16:59' => 'afternoon', '17:00' => 'evening', '23:59' => 'evening', '00:00' => 'welcome'] as $time => $key
        ) {
            $this->mock_clock_with_frozen((new \DateTimeImmutable("2026-11-29 $time", $zone))->getTimestamp());
            $this->assertSame(get_string($key, 'local_hnddashboard', 'Jaya'), dashboard::for_user('')['heading'], $time);
        }
    }

    public function test_suspended_future_and_expired_enrolments_are_excluded(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $now = time();
        foreach (
            [[0, 0, ENROL_USER_SUSPENDED], [$now + DAYSECS, 0, ENROL_USER_ACTIVE],
                [0, $now - DAYSECS, ENROL_USER_ACTIVE]] as [$start, $end, $status]
        ) {
            $course = $gen->create_course();
            $gen->enrol_user($user->id, $course->id, 'editingteacher', 'manual', $start, $end, $status);
        }
        $this->setUser($user);
        $data = dashboard::for_user('');
        $this->assertSame('student', $data['view']);
        $this->assertEmpty($data['courses'] ?? []);
        $this->assertFalse($data['switch']);
    }

    public function test_disabled_log_reader_returns_unavailable(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled_stores', '', 'tool_log');
        get_log_manager(true);
        $result = site_activity::summary(new period('week', time(), \core_date::get_server_timezone_object()));
        $this->assertArrayNotHasKey('available', $result);
        $this->assertArrayNotHasKey('totals', $result);
    }

    public function test_login_counts_on_a_dst_day_deduplicate_people_and_exclude_outside_day(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/local/hnddashboard/index.php');
        $PAGE->set_context(\context_system::instance());
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $second = $gen->create_course();
        $dual = $gen->create_user();
        $teacher = $gen->create_user();
        $learner = $gen->create_user();
        $gen->enrol_user($dual->id, $course->id, 'editingteacher');
        $gen->enrol_user($dual->id, $second->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'teacher');
        $gen->enrol_user($learner->id, $course->id, 'student');
        set_config('timezone', 'America/New_York');
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        get_log_manager(true);
        $midnight = new \DateTimeImmutable('2026-11-01 00:00:00', new \DateTimeZone('America/New_York'));
        $start = $midnight->getTimestamp();
        $now = $midnight->modify('+1 day')->getTimestamp() - 1;
        $this->assertSame(25 * HOURSECS, $now + 1 - $start);
        foreach (
            [[$dual, $start], [$dual, $start + 30], [$teacher, $now], [$learner, $start - 1],
                [$learner, $now + 1]] as [$user, $timestamp]
        ) {
            $DB->insert_record('logstore_standard_log', ['eventname' => '\\core\\event\\user_loggedin',
                'component' => 'core', 'action' => 'loggedin', 'target' => 'user', 'crud' => 'r', 'edulevel' => 0,
                'contextid' => \context_system::instance()->id, 'contextlevel' => CONTEXT_SYSTEM,
                'contextinstanceid' => 0, 'userid' => $user->id, 'courseid' => 0, 'timecreated' => $timestamp]);
        }
        $week = new period('week', $now, \core_date::get_server_timezone_object());
        $summary = site_activity::summary($week);
        $this->assertCount(7, $summary['days']);
        $this->assertSame(2, $summary['days'][6]['count']);
        $this->assertSame(1, $summary['days'][5]['count']);
        $this->assertSame(['count' => 3, 'students' => 2, 'teachers' => 2], $summary['totals']);
        $this->assertSame(
            [1, 2, 1],
            array_values(array_intersect_key($summary['days'][6], array_flip(['students', 'teachers', 'both'])))
        );
        $this->assertSame(1, $summary['days'][5]['students']);
        $this->assertSame(0, $summary['days'][5]['teachers']);
        $this->assertFalse($summary['days'][0]['covered']);
        $this->assertNull($summary['days'][0]['count']);
        // Short dates, so the table of the numbers fits its card, and headings with a capital.
        $short = userdate($start, '%d %b', 'America/New_York');
        $this->assertSame($short, $summary['days'][6]['date']);
        $html = $PAGE->get_renderer('core')->render_from_template('local_hnddashboard/signin_chart', $summary);
        $this->assertStringContainsString('<th scope="col">Day</th>', $html);
        $this->assertStringContainsString('<th scope="row">' . $short . '</th>', $html);
        // The dot stays with the words before it when the caption takes two lines.
        $this->assertStringContainsString(get_string('trend', 'local_hnddashboard') . '&nbsp;· ', $html);

        // A retained event other than a login supplies evidence for a genuine zero.
        $DB->insert_record('logstore_standard_log', ['eventname' => '\\core\\event\\course_viewed',
            'component' => 'core', 'action' => 'viewed', 'target' => 'course', 'crud' => 'r', 'edulevel' => 0,
            'contextid' => \context_course::instance($course->id)->id, 'contextlevel' => CONTEXT_COURSE,
            'contextinstanceid' => $course->id, 'courseid' => $course->id, 'userid' => $dual->id,
            'timecreated' => $midnight->modify('-6 days')->getTimestamp()]);
        $DB->set_field('user', 'suspended', 1, ['id' => $dual->id]);
        // The figures are kept for a few minutes, so the log is not read again on every visit.
        $this->assertSame($summary, site_activity::summary($week));
        \cache::make('local_hnddashboard', 'signins')->purge();
        $updated = site_activity::summary($week);
        $this->assertTrue($updated['days'][0]['covered']);
        $this->assertSame(0, $updated['days'][0]['count']);
        $this->assertSame(2, $updated['days'][6]['count']);
        $this->assertSame(['count' => 3, 'students' => 1, 'teachers' => 1], $updated['totals']);

        // A single day keeps the totals and drops the chart.
        $today = site_activity::summary(new period('day', $now, $week->zone));
        $this->assertSame(['count' => 2, 'students' => 0, 'teachers' => 1], $today['totals']);
        $this->assertFalse($today['trend']);
        $this->assertCount(28, site_activity::summary(new period('month', $now, $week->zone))['days']);
    }

    public function test_all_courses_remain_reachable_when_native_course_list_is_off(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        for ($i = 1; $i <= 9; $i++) {
            $course = $gen->create_course(['fullname' => "Unit $i"]);
            $gen->enrol_user($user->id, $course->id, 'student');
        }
        $this->setUser($user);
        set_config('showcourses', 1, 'local_hnddashboard');
        set_config('enablemycourses', 0);
        $first = dashboard::for_user('', -1);
        $last = dashboard::for_user('', PHP_INT_MAX);
        $this->assertCount(8, $first['courses']);
        $this->assertCount(1, $last['courses']);
        $this->assertNotContains($last['courses'][0]['name'], array_column($first['courses'], 'name'));
        $this->assertArrayNotHasKey('allcoursesurl', $first);
        $this->assertArrayHasKey('nextcourses', $first);
        $this->assertArrayHasKey('previouscourses', $last);
        set_config('enablemycourses', 1);
        $this->assertStringEndsWith('/my/courses.php', dashboard::for_user('')['allcoursesurl']);
    }

    public function test_certificate_issues_follow_the_recipient_visibility_and_revocation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\local_hnddashboard\local\integrations::supports('mod_customcert')) {
            $this->markTestSkipped('Optional Custom certificate adapter unavailable.');
        }
        $gen = $this->getDataGenerator();
        $alice = $gen->create_user();
        $bob = $gen->create_user();
        $course = $gen->create_course();
        foreach ([$alice, $bob] as $user) {
            $gen->enrol_user($user->id, $course->id, 'student');
        }
        $visible = $gen->create_module('customcert', ['course' => $course->id, 'name' => 'Own award']);
        $hidden = $gen->create_module('customcert', ['course' => $course->id, 'name' => 'Hidden award', 'visible' => 0]);
        $unused = $gen->create_module('customcert', ['course' => $course->id, 'name' => 'Unissued award']);
        if (class_exists(\mod_customcert\service\certificate_issue_service::class)) {
            $service = \mod_customcert\service\certificate_issue_service::create();
            $issueid = $service->issue_certificate($visible->id, $alice->id);
            $service->issue_certificate($hidden->id, $alice->id);
            $service->issue_certificate($unused->id, $bob->id);
        } else {
            $issueid = \mod_customcert\certificate::issue_certificate($visible->id, $alice->id);
            \mod_customcert\certificate::issue_certificate($hidden->id, $alice->id);
            \mod_customcert\certificate::issue_certificate($unused->id, $bob->id);
        }
        set_config('showcertificates', 1, 'local_hnddashboard');
        $this->setUser($alice);
        $this->assertSame(['Own award'], array_column(dashboard::for_user('')['certificates'], 'name'));
        $this->assertSame(3, $DB->count_records('customcert_issues'));
        $this->setAdminUser();
        if (class_exists(\mod_customcert\service\issue_repository::class)) {
            (new \mod_customcert\service\issue_repository())->delete($issueid);
        } else {
            $DB->delete_records('customcert_issues', ['id' => $issueid]);
        }
        $this->setUser($alice);
        $this->assertEmpty(dashboard::for_user('')['certificates']);
        $this->assertSame(2, $DB->count_records('customcert_issues'));
    }

    public function test_custom_role_requires_an_explicit_workspace_capability(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $user = $gen->create_user();
        $course = $gen->create_course();
        $role = create_role('Field tutor', 'fieldtutor', '', '');
        $context = \context_course::instance($course->id);
        assign_capability('moodle/course:view', CAP_ALLOW, $role, $context->id);
        assign_capability('local/hnddashboard:teach', CAP_ALLOW, $role, $context->id);
        $gen->enrol_user($user->id, $course->id, $role);
        $this->setUser($user);
        $this->assertSame('teacher', dashboard::for_user('')['view']);
        $this->expectException(\moodle_exception::class);
        dashboard::for_user('student');
    }

    public function test_started_courses_never_read_as_not_started(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('showcourses', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        for ($i = 0; $i < 250; $i++) {
            $page = $gen->create_module('label', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL]);
        }
        $row = function () use ($learner): array {
            $this->setUser($learner);
            $row = dashboard::for_user('student')['courses'][0];
            return [$row['percent'], $row['progress']];
        };
        $this->assertSame([0, 'Not started'], $row());
        (new \completion_info($course))->update_state(get_fast_modinfo($course)->get_cm($page->cmid), COMPLETION_COMPLETE);
        $this->assertSame([1, '1%'], $row());
    }

    public function test_the_longest_grading_queues_are_found_without_counting_every_assignment(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showgrading', 1, 'local_hnddashboard');
        set_config('showcourses', 0, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $learners = [];
        for ($i = 0; $i < 3; $i++) {
            $learners[] = $learner = $gen->create_user();
            $gen->enrol_user($learner->id, $course->id, 'student');
        }
        $left = $gen->create_user();
        $submit = static function (string $name, array $users) use ($DB, $gen, $course): void {
            $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => $name]);
            foreach ($users as $user) {
                $DB->insert_record('assign_submission', ['assignment' => $assign->id, 'userid' => $user->id,
                    'status' => 'submitted', 'latest' => 1, 'attemptnumber' => 0, 'timecreated' => time(),
                    'timemodified' => time(), 'groupid' => 0]);
            }
        };
        // This one looks longest until the learner who has left the course is taken out.
        $submit('With a former learner', [$learners[0], $left]);
        for ($i = 1; $i <= 12; $i++) {
            $submit("One $i", [$learners[0]]);
        }
        $submit('Three', $learners);
        $submit('Two', array_slice($learners, 1));
        $measure = function () use ($DB, $teacher): array {
            $this->setUser($teacher);
            dashboard::for_user('teacher');
            $before = $DB->perf_get_reads();
            $rows = dashboard::for_user('teacher')['assignments'];
            $reads = $DB->perf_get_reads() - $before;
            $this->setAdminUser();
            return [$rows, $reads];
        };
        [$rows, $reads] = $measure();
        $this->assertSame([3, 2, 1, 1, 1, 1, 1, 1], array_column($rows, 'count'));
        $this->assertSame(['Three', 'Two'], array_slice(array_column($rows, 'name'), 0, 2));
        for ($i = 13; $i <= 40; $i++) {
            $submit("One $i", [$learners[0]]);
        }
        $this->assertLessThanOrEqual($reads + 2, $measure()[1]);
    }

    /**
     * Create an assignment with marking allocation and one submission that was handed in an hour ago.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $learner Learner who hands in the work.
     * @param array $settings Assignment settings, with a name.
     * @return \assign
     */
    private function allocated_assignment(\stdClass $course, \stdClass $learner, array $settings): \assign {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $gen = $this->getDataGenerator();
        $record = $gen->create_module('assign', $settings + [
            'course' => $course->id, 'markingworkflow' => 1, 'markingallocation' => 1, 'markercount' => 1,
            'assignsubmission_onlinetext_enabled' => 1, 'submissiondrafts' => 0,
        ]);
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $record->cmid, 'userid' => $learner->id, 'status' => 'submitted', 'onlinetext' => 'Finished work.',
        ]);
        $DB->set_field('assign_submission', 'timemodified', time() - HOURSECS, ['assignment' => $record->id]);
        $cm = get_fast_modinfo($course)->get_cm($record->cmid);
        return new \assign($cm->context, $cm, $course);
    }

    /**
     * Allocate markers the way quick grading does, which leaves an empty grade that is newer than the submission.
     *
     * @param \assign $assign Assignment.
     * @param \stdClass $learner Learner whose work is allocated.
     * @param \stdClass[] $markers Markers in order.
     */
    private function allocate_in_the_module(\assign $assign, \stdClass $learner, array $markers): void {
        $markerids = array_map(static fn(\stdClass $marker): int => (int)$marker->id, $markers);
        $grade = $assign->get_user_grade($learner->id, true);
        if (method_exists($assign, 'update_marker_allocations')) {
            $allocations = [];
            foreach ($markerids as $i => $markerid) {
                $allocations[$i + 1] = [$markerid, 1];
            }
            $assign->update_marker_allocations($learner->id, $allocations);
        } else {
            $assign->update_grade($grade);
            if (method_exists($assign, 'update_allocated_markers')) {
                $assign->update_allocated_markers($learner->id, $markerids);
            } else {
                $flags = $assign->get_user_flags($learner->id, true);
                $flags->allocatedmarker = $markerids[0];
                $assign->update_user_flags($flags);
            }
        }
        $grade = $assign->get_user_grade($learner->id, false);
        $this->assertEquals(-1, $grade->grade);
        $this->assertGreaterThan(time() - HOURSECS, $grade->timemodified);
    }

    /**
     * Numbers in the grading queue of one person, keyed by assignment name.
     *
     * @param \stdClass $user Marker or teacher.
     * @return array
     */
    private function queue(\stdClass $user): array {
        $this->setUser($user);
        $rows = dashboard::for_user('teacher')['assignments'];
        $this->setAdminUser();
        $queue = array_column($rows, 'count', 'name');
        ksort($queue);
        return $queue;
    }

    public function test_work_waits_for_its_marker_after_the_marker_is_allocated(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showgrading', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$learner, $marker, $other, $teacher] = array_map(static fn(): \stdClass => $gen->create_user(), range(1, 4));
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($marker->id, $course->id, 'teacher');
        $gen->enrol_user($other->id, $course->id, 'teacher');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $points = $this->allocated_assignment($course, $learner, ['name' => 'With points']);
        $feedback = $this->allocated_assignment($course, $learner, ['name' => 'Feedback only', 'grade' => 0]);
        // Whoever allocates the markers sees the work before anyone has it.
        $this->assertSame([], $this->queue($marker));
        $this->assertSame(['Feedback only' => null, 'With points' => null], $this->queue($teacher));

        $this->allocate_in_the_module($points, $learner, [$marker]);
        $this->allocate_in_the_module($feedback, $learner, [$marker]);
        $this->assertSame(['Feedback only' => 1, 'With points' => 1], $this->queue($marker));
        $this->assertSame(['Feedback only' => null, 'With points' => null], $this->queue($teacher));
        $this->assertSame([], $this->queue($other));

        // A grade finishes the first one, and feedback from a person finishes the one without a grade.
        foreach ([[$points, 80], [$feedback, -1]] as [$assign, $value]) {
            $grade = $assign->get_user_grade($learner->id, false);
            $grade->grade = $value;
            $grade->grader = $marker->id;
            $assign->update_grade($grade);
        }
        $this->assertSame([], $this->queue($marker));
        $this->assertSame([], $this->queue($teacher));
    }

    public function test_work_released_without_a_grade_no_longer_waits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showgrading', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$learner, $marker] = [$gen->create_user(), $gen->create_user()];
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($marker->id, $course->id, 'teacher');
        $assign = $this->allocated_assignment($course, $learner, ['name' => 'Essay']);
        $this->allocate_in_the_module($assign, $learner, [$marker]);
        $this->assertSame(['Essay' => 1], $this->queue($marker));
        $flags = $assign->get_user_flags($learner->id, true);
        $flags->workflowstate = ASSIGN_MARKING_WORKFLOW_STATE_RELEASED;
        $assign->update_user_flags($flags);
        $this->assertSame([], $this->queue($marker));
    }

    public function test_a_marker_who_has_finished_is_not_told_that_work_waits(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!$DB->get_manager()->table_exists('assign_mark')) {
            $this->markTestSkipped('Moodle 5.2 and later let several markers mark one submission.');
        }
        set_config('showgrading', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$learner, $first, $second, $teacher, $later] = array_map(static fn(): \stdClass => $gen->create_user(), range(1, 5));
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($later->id, $course->id, 'student');
        $gen->enrol_user($first->id, $course->id, 'teacher');
        $gen->enrol_user($second->id, $course->id, 'teacher');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = $this->allocated_assignment($course, $learner, [
            'name' => 'Marked twice', 'markercount' => 2, 'multimarkmethod' => ASSIGN_MULTIMARKING_METHOD_MANUAL,
        ]);
        $this->allocate_in_the_module($assign, $learner, [$first, $second]);
        // Several markers get a link to the list and no number.
        $waiting = ['Marked twice' => null];
        foreach ([$first, $second, $teacher] as $user) {
            $this->assertSame($waiting, $this->queue($user));
        }

        $mark = static function (\stdClass $marker, string $state) use ($assign, $learner): void {
            $grade = $assign->get_user_grade($learner->id, false);
            $grade->grader = $marker->id;
            $assign->update_mark($grade, 70, $state);
        };
        if (method_exists($assign, 'has_unfinished_marks')) {
            // From Moodle 5.3 a mark can be saved before the marker has finished.
            $mark($first, ASSIGN_MARKING_WORKFLOW_STATE_INMARKING);
            $this->assertSame($waiting, $this->queue($first));
        }
        $mark($first, ASSIGN_MARKING_WORKFLOW_STATE_READYFORREVIEW);
        $this->assertSame([], $this->queue($first));
        $this->assertSame($waiting, $this->queue($second));
        $this->assertSame($waiting, $this->queue($teacher));

        // When both have marked, the teacher still has to enter the grade.
        $mark($second, ASSIGN_MARKING_WORKFLOW_STATE_READYFORREVIEW);
        $this->assertSame([], $this->queue($second));
        $this->assertSame($waiting, $this->queue($teacher));

        // Work that was handed in again has to be marked again.
        $DB->set_field(
            'assign_submission',
            'timemodified',
            time() + MINSECS,
            ['assignment' => $assign->get_instance()->id, 'userid' => $learner->id]
        );
        $this->assertSame($waiting, $this->queue($first));

        // The number of new submissions also leaves out the work that this marker has finished.
        $DB->set_field(
            'assign_submission',
            'timemodified',
            time() - HOURSECS,
            ['assignment' => $assign->get_instance()->id, 'userid' => $learner->id]
        );
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $assign->get_course_module()->id, 'userid' => $later->id,
            'status' => 'submitted', 'onlinetext' => 'Later work.',
        ]);
        $this->allocate_in_the_module($assign, $later, [$first, $second]);
        $this->setUser($first);
        $row = dashboard::for_user('teacher')['assignments'][0];
        $this->assertSame(get_string('newcount', 'local_hnddashboard', 1), $row['newlabel']);
    }
}
