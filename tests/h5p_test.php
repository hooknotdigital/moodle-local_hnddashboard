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
 * Core H5P activity (mod_h5pactivity) connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\h5p;
use mod_h5pactivity\local\manager;

#[\PHPUnit\Framework\Attributes\CoversClass(h5p::class)]
/**
 * Verify tracking, review mode, grade release, hidden grades, and separate-group metrics.
 *
 * @covers \local_hnddashboard\local\h5p
 */
final class h5p_test extends \advanced_testcase {
    /**
     * Insert an H5P attempt record for a user at the mocked clock timestamp.
     *
     * @param \stdClass $activity H5P activity instance record.
     * @param int $userid User ID.
     * @param int $completion Completion flag (1 for completed, 0 for in progress).
     */
    private function record_attempt(\stdClass $activity, int $userid, int $completion = 1): void {
        global $DB;
        $attempt = $DB->count_records('h5pactivity_attempts', [
            'h5pactivityid' => $activity->id,
            'userid' => $userid,
        ]) + 1;
        $now = \core\di::get(\core\clock::class)->time();
        $DB->insert_record('h5pactivity_attempts', (object)[
            'h5pactivityid' => $activity->id,
            'userid' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
            'attempt' => $attempt,
            'rawscore' => 3,
            'maxscore' => 5,
            'scaled' => 0.6,
            'duration' => 45,
            'completion' => $completion,
            'success' => $completion,
        ]);
    }

    public function test_learner_permitted_attempts_reviewmode_and_grade_release(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!h5p::configured()) {
            $this->markTestSkipped('Core mod_h5pactivity is disabled.');
        }
        set_config('showh5p', 1, 'local_hnddashboard');
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Interactive Ecology', 'showgrades' => 1]);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');

        $graded = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Released H5P exercise',
            'grade' => 100,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWCOMPLETION,
        ]);
        $hiddengrade = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Hidden grade H5P exercise',
            'grade' => 100,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWCOMPLETION,
        ]);
        $noreviewungraded = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Locked review H5P',
            'grade' => 0,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWNONE,
        ]);
        $noreviewreleased = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Locked review released grade',
            'grade' => 100,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWNONE,
        ]);
        $unattempted = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Fresh H5P task',
            'grade' => 0,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWCOMPLETION,
        ]);
        $inprogress = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Partial H5P task',
            'grade' => 0,
            'enabletracking' => 1,
            'reviewmode' => manager::REVIEWCOMPLETION,
        ]);
        // Untracked, ungraded H5P and hidden/embargoed activities must not appear.
        $untracked = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Untracked preview',
            'grade' => 0,
            'enabletracking' => 0,
        ]);
        $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Hidden draft H5P',
            'visible' => 0,
            'enabletracking' => 1,
        ]);

        $this->record_attempt($graded, (int)$student->id, 1);
        manager::create_from_instance($graded)->get_grader()->update_grades((int)$student->id);

        $this->record_attempt($hiddengrade, (int)$student->id, 1);
        manager::create_from_instance($hiddengrade)->get_grader()->update_grades((int)$student->id);
        $gradeitem = \grade_item::fetch([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'h5pactivity',
            'iteminstance' => $hiddengrade->id,
        ]);
        $gradeitem->set_hidden(1);

        $this->record_attempt($noreviewungraded, (int)$student->id, 1);
        $this->record_attempt($noreviewreleased, (int)$student->id, 1);
        manager::create_from_instance($noreviewreleased)->get_grader()->update_grades((int)$student->id);
        $this->record_attempt($inprogress, (int)$student->id, 0);
        $this->record_attempt($untracked, (int)$student->id, 1);

        $this->setUser($student);
        $data = dashboard::for_user('student');
        $rows = array_column($data['h5p']['items'], null, 'name');

        $this->assertArrayHasKey('Released H5P exercise', $rows);
        $this->assertStringContainsString('60.00 / 100.00', $rows['Released H5P exercise']['status']);
        $this->assertStringContainsString('/mod/h5pactivity/report.php', $rows['Released H5P exercise']['url']);

        // Hidden grade item shows permitted completed attempt count without exposing the hidden score.
        $this->assertArrayHasKey('Hidden grade H5P exercise', $rows);
        $this->assertNull($rows['Hidden grade H5P exercise']['releasedgrade']);
        $this->assertSame(get_string('h5pcompletedattempt', 'local_hnddashboard', 1), $rows['Hidden grade H5P exercise']['status']);
        $this->assertStringNotContainsString('60.00', $rows['Hidden grade H5P exercise']['status']);

        // REVIEWNONE with released grade shows grade via view.php (not report.php) and reveals 0 raw attempt counts.
        $this->assertArrayHasKey('Locked review released grade', $rows);
        $this->assertSame(0, $rows['Locked review released grade']['totalattempts']);
        $this->assertStringContainsString('/mod/h5pactivity/view.php', $rows['Locked review released grade']['url']);

        // Unattempted and in-progress states.
        $this->assertSame(get_string('h5pnotattempted', 'local_hnddashboard'), $rows['Fresh H5P task']['status']);
        $this->assertSame(get_string('h5pinprogressattempt', 'local_hnddashboard', 1), $rows['Partial H5P task']['status']);

        // Excluded entries.
        $this->assertArrayNotHasKey('Locked review H5P', $rows);
        $this->assertArrayNotHasKey('Untracked preview', $rows);
        $this->assertArrayNotHasKey('Hidden draft H5P', $rows);

        // A grade that was moved into a hidden category, or into one inside it, does not carry the hidden mark itself.
        $this->setAdminUser();
        $outer = $gen->create_grade_category(['courseid' => $course->id, 'fullname' => 'Internal']);
        $inner = $gen->create_grade_category(['courseid' => $course->id, 'fullname' => 'Deeper']);
        \grade_category::fetch(['id' => $inner->id])->set_parent($outer->id);
        \grade_category::fetch(['id' => $outer->id])->set_hidden(1);
        $moved = \grade_item::fetch(['itemmodule' => 'h5pactivity', 'iteminstance' => $graded->id, 'courseid' => $course->id]);
        $home = $moved->categoryid;
        foreach ([$outer->id, $inner->id] as $categoryid) {
            $moved->set_parent($categoryid);
            $this->assertEquals(0, $moved->hidden);
            $this->setUser($student);
            $rows = array_column(dashboard::for_user('student')['h5p']['items'], null, 'name');
            $this->assertNull($rows['Released H5P exercise']['releasedgrade']);
            $this->assertStringNotContainsString('60.00', $rows['Released H5P exercise']['status']);
            $this->setAdminUser();
        }
        $moved->set_parent($home);

        // Course showgrades=0 hides released grades even if the individual grade item is visible.
        $GLOBALS['DB']->set_field('course', 'showgrades', 0, ['id' => $course->id]);
        $this->setUser($student);
        $nogrades = array_column(dashboard::for_user('student')['h5p']['items'], null, 'name');
        $this->assertNull($nogrades['Released H5P exercise']['releasedgrade']);
        $this->assertArrayNotHasKey('Locked review released grade', $nogrades);

        // Disabling showh5p or disabling mod_h5pactivity omits the card cleanly.
        set_config('showh5p', 0, 'local_hnddashboard');
        $this->assertArrayNotHasKey('h5p', dashboard::for_user('student'));

        set_config('showh5p', 1, 'local_hnddashboard');
        $this->setAdminUser();
        \core\plugininfo\mod::enable_plugin('h5pactivity', 0);
        try {
            $this->setUser($student);
            $this->assertArrayNotHasKey('h5p', dashboard::for_user('student'));
        } finally {
            $this->setAdminUser();
            \core\plugininfo\mod::enable_plugin('h5pactivity', 1);
        }
    }

    public function test_teacher_attempt_counts_unique_learners_and_group_isolation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!h5p::configured()) {
            $this->markTestSkipped('Core mod_h5pactivity is disabled.');
        }
        set_config('showh5p', 1, 'local_hnddashboard');

        $gen = $this->getDataGenerator();
        $course = $gen->create_course([
            'fullname' => 'Fieldwork Interactive',
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $east = $gen->create_group(['courseid' => $course->id, 'name' => 'East']);
        $westlearner1 = $gen->create_user();
        $westlearner2 = $gen->create_user();
        $suspendedlearner = $gen->create_user();
        $eastlearner = $gen->create_user();
        $teacher = $gen->create_user();
        $editingteacher = $gen->create_user();
        foreach ([$westlearner1, $westlearner2, $eastlearner] as $u) {
            $gen->enrol_user($u->id, $course->id, 'student');
        }
        $gen->enrol_user($suspendedlearner->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $gen->enrol_user($teacher->id, $course->id, 'teacher');
        $gen->enrol_user($editingteacher->id, $course->id, 'editingteacher');
        groups_add_member($west->id, $westlearner1->id);
        groups_add_member($west->id, $westlearner2->id);
        groups_add_member($west->id, $suspendedlearner->id);
        groups_add_member($east->id, $eastlearner->id);
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        assign_capability(
            'moodle/site:accessallgroups',
            CAP_PROHIBIT,
            $teacherrole->id,
            \context_course::instance($course->id)->id
        );

        $tracked = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Species trainer',
            'enabletracking' => 1,
            'grade' => 0,
        ]);
        $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Untracked embed',
            'enabletracking' => 0,
            'grade' => 0,
        ]);

        // West learner 1 completes 2 attempts (+ 1 incomplete);
        // suspended learner and East learner attempts are excluded for West teacher.
        $this->record_attempt($tracked, (int)$westlearner1->id, 1);
        $this->record_attempt($tracked, (int)$westlearner1->id, 1);
        $this->record_attempt($tracked, (int)$westlearner1->id, 0);
        $this->record_attempt($tracked, (int)$suspendedlearner->id, 1);
        for ($i = 0; $i < 3; $i++) {
            $this->record_attempt($tracked, (int)$eastlearner->id, 1);
        }

        // Without any group membership in SEPARATEGROUPS, teacher summary is omitted.
        $this->setUser($teacher);
        $this->assertArrayNotHasKey('h5p', dashboard::for_user('teacher'));

        // Adding teacher to West exposes only West counts: 2 completed attempts by 1 of 2 unique learners.
        groups_add_member($west->id, $teacher->id);
        $westdata = dashboard::for_user('teacher')['h5p']['items'];
        $this->assertCount(1, $westdata);
        $this->assertSame('Species trainer', $westdata[0]['name']);
        $this->assertSame(2, $westdata[0]['completedattempts']);
        $this->assertSame(1, $westdata[0]['uniquelearners']);
        $this->assertSame(2, $westdata[0]['eligiblelearners']);
        $this->assertStringContainsString('/mod/h5pactivity/report.php', $westdata[0]['url']);

        // Editing teacher with accessallgroups sees both West and East: 5 completed attempts across 2 of 3 learners.
        $this->setUser($editingteacher);
        $alldata = dashboard::for_user('teacher')['h5p']['items'];
        $this->assertSame(5, $alldata[0]['completedattempts']);
        $this->assertSame(2, $alldata[0]['uniquelearners']);
        $this->assertSame(3, $alldata[0]['eligiblelearners']);
    }
}
