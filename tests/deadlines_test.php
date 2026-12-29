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
 * Deadline tests.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\deadlines;

#[\PHPUnit\Framework\Attributes\CoversClass(deadlines::class)]
/**
 * Verify that each learner sees the date that applies to them: their group's, their own, or an extension.
 *
 * @covers \local_hnddashboard\local\deadlines
 */
final class deadlines_test extends \advanced_testcase {
    /** @var int Frozen current time. */
    private int $now;

    /** @var \stdClass Course with one learner. */
    private \stdClass $course;

    /** @var \stdClass The learner. */
    private \stdClass $learner;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showactions', 1, 'local_hnddashboard');
        set_config('showpriority', 0, 'local_hnddashboard');
        $this->now = time();
        $this->mock_clock_with_frozen($this->now);
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['startdate' => $this->now - 60 * DAYSECS]);
        $this->learner = $gen->create_user();
        $gen->enrol_user($this->learner->id, $this->course->id, 'student');
    }

    /**
     * Create an assignment due a number of days from now.
     *
     * @param string $name Assignment name.
     * @param int $days Days from now, negative for the past.
     * @return \assign
     */
    private function assignment(string $name, int $days): \assign {
        $record = $this->getDataGenerator()->create_module('assign', [
            'course' => $this->course->id, 'name' => $name, 'duedate' => $this->now + $days * DAYSECS,
            'assignsubmission_onlinetext_enabled' => 1, 'submissiondrafts' => 0,
        ]);
        $cm = get_fast_modinfo($this->course)->get_cm($record->cmid);
        return new \assign($cm->context, $cm, $this->course);
    }

    /**
     * Hand in work for the learner. Moodle hides a grading deadline while there is nothing to grade.
     *
     * @param \stdClass $module Assignment as the generator returns it.
     */
    private function hand_in(\stdClass $module): void {
        $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $module->cmid, 'userid' => $this->learner->id, 'onlinetext' => 'Done',
        ]);
    }

    /**
     * Give a group or a person another due date.
     *
     * @param \assign $assign Assignment.
     * @param array $fields Who it is for, and the sort order of a group.
     * @param int $days Days from now.
     */
    private function override(\assign $assign, array $fields, int $days): void {
        global $DB;
        $override = (object)($fields + [
            'assignid' => $assign->get_instance()->id, 'duedate' => $this->now + $days * DAYSECS,
            'groupid' => null, 'userid' => null, 'sortorder' => null,
        ]);
        $override->id = $DB->insert_record('assign_overrides', $override);
        assign_update_events($assign, $override);
    }

    /**
     * Days until each date on the learner's page, keyed by assignment.
     *
     * @return int[]
     */
    private function days(): array {
        $this->setUser($this->learner);
        $agenda = dashboard::for_user('student')['agenda'];
        $this->setAdminUser();
        $days = [];
        foreach (array_merge($agenda['rows'], $agenda['more']) as $row) {
            // Moodle adds its own words to the assignment name, which differ for a group date, a personal one and an extension.
            $name = preg_replace('/ (is due|- ).*$/', '', $row['name']);
            $days[$name] = (int)round(($row['sort'] - $this->now) / DAYSECS);
        }
        return $days;
    }

    public function test_a_group_date_replaces_the_original_one_wherever_it_falls(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $other = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        groups_add_member($group->id, $this->learner->id);
        $this->override($this->assignment('Later for the group', 2), ['groupid' => $group->id, 'sortorder' => 1], 20);
        $this->override($this->assignment('Earlier for the group', 3), ['groupid' => $group->id, 'sortorder' => 1], -2);
        $this->override($this->assignment('Later for another group', 4), ['groupid' => $other->id, 'sortorder' => 1], 20);
        $both = $this->assignment('Group and personal', 5);
        $this->override($both, ['groupid' => $group->id, 'sortorder' => 1], 1);
        $this->override($both, ['userid' => $this->learner->id], 6);
        $this->assertSame([
            'Earlier for the group' => -2,
            'Later for another group' => 4,
            'Group and personal' => 6,
        ], $this->days());
    }

    public function test_an_extension_is_the_date_that_counts(): void {
        global $DB;
        $extend = fn(\assign $assign, int $days) =>
            $assign->save_user_extension($this->learner->id, $this->now + $days * DAYSECS);
        $extend($this->assignment('Extended', -3), 2);
        $extend($this->assignment('Extended out of view', 1), 20);
        $extend($this->assignment('Extension used up', -10), -1);
        $again = $this->assignment('Extended again', 1);
        $extend($again, 2);
        $extend($again, 4);
        // A restored course has the extension without the calendar entry that Moodle made for it.
        $restored = $this->assignment('Restored', -2);
        $extend($restored, 3);
        $DB->delete_records('event', ['eventtype' => 'extension', 'instance' => $restored->get_instance()->id]);
        $this->assertSame([
            'Extension used up' => -1,
            'Extended' => 2,
            'Restored' => 3,
            'Extended again' => 4,
        ], $this->days());
    }

    public function test_one_broken_entry_does_not_empty_the_list(): void {
        global $DB;
        $this->assignment('Field report', 2);
        $broken = $DB->get_record('event', ['modulename' => 'assign', 'eventtype' => 'due'], '*', MUST_EXIST);
        unset($broken->id);
        $broken->instance = 987654;
        $broken->timesort = $broken->timestart = $this->now + DAYSECS;
        $DB->insert_record('event', $broken);
        $this->assertSame(['Field report' => 2], $this->days());
    }

    public function test_dates_for_learners_do_not_crowd_out_a_grading_deadline(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $gen->create_module('quiz', [
            'course' => $this->course->id, 'name' => 'Weekly quiz', 'timeclose' => $this->now + DAYSECS,
        ]);
        $this->hand_in($gen->create_module('assign', [
            'course' => $this->course->id, 'name' => 'Essay', 'duedate' => $this->now + 2 * DAYSECS,
            'gradingduedate' => $this->now + 5 * DAYSECS, 'assignsubmission_onlinetext_enabled' => 1, 'submissiondrafts' => 0,
        ]));
        foreach (['quiz' => 'close', 'assign' => 'due'] as $modulename => $eventtype) {
            $event = $DB->get_record('event', ['modulename' => $modulename, 'eventtype' => $eventtype], '*', MUST_EXIST);
            unset($event->id);
            $DB->insert_records('event', array_fill(0, 50, $event));
        }
        // An activity completion date is also for the people who hand in work.
        $event->eventtype = 'expectcompletionon';
        $DB->insert_records('event', array_fill(0, 50, $event));
        $list = function (\stdClass $user): array {
            $this->setUser($user);
            return array_column(
                deadlines::between([$this->course->id => $this->course], $this->now, $this->now + WEEKSECS),
                'sorttime'
            );
        };
        $this->assertSame([$this->now + 5 * DAYSECS], $list($teacher));
        // The learner still gets those dates.
        $this->assertSame(array_fill(0, deadlines::LIMIT, $this->now + DAYSECS), $list($this->learner));
    }

    public function test_a_role_or_permission_on_one_activity_keeps_its_date(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $roles = $DB->get_records_menu('role', [], '', 'shortname, id');
        $quiz = fn(string $name, int $days): \context_module => \context_module::instance($gen->create_module('quiz', [
            'course' => $this->course->id, 'name' => $name, 'timeclose' => $this->now + $days * DAYSECS,
        ])->cmid);
        $list = function (int $days = 7) use ($teacher): array {
            $this->setUser($teacher);
            $rows = deadlines::between([$this->course->id => $this->course], $this->now, $this->now + $days * DAYSECS);
            $this->setAdminUser();
            return array_map(fn(array $row): int => (int)round(($row['sorttime'] - $this->now) / DAYSECS), $rows);
        };
        $quiz('For the learners', 1);
        $this->assignment('Also for the learners', 1);
        $this->assertSame([], $list());
        assign_capability('mod/quiz:attempt', CAP_ALLOW, $roles['editingteacher'], $quiz('By permission', 2)->id);
        role_assign($roles['student'], $teacher->id, $quiz('By role', 3)->id);
        $essay = $this->assignment('Essay by permission', 4);
        assign_capability('mod/assign:submit', CAP_ALLOW, $roles['editingteacher'], $essay->get_context()->id);
        $this->assertSame([2, 3, 4], $list());
        // A permission for something else changes nothing.
        assign_capability('mod/quiz:preview', CAP_ALLOW, $roles['editingteacher'], $quiz('Still for the learners', 5)->id);
        $this->assertSame([2, 3, 4], $list());
    }

    public function test_more_quizzes_for_learners_cost_a_teacher_no_more_queries(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $this->hand_in($gen->create_module('assign', [
            'course' => $this->course->id, 'name' => 'Essay', 'gradingduedate' => $this->now + 5 * DAYSECS,
            'assignsubmission_onlinetext_enabled' => 1, 'submissiondrafts' => 0,
        ]));
        $add = function (int $count) use ($gen): void {
            for ($i = 0; $i < $count; $i++) {
                $gen->create_module('quiz', ['course' => $this->course->id, 'timeclose' => $this->now + DAYSECS]);
            }
        };
        $reads = function () use ($DB, $teacher): int {
            $this->setUser($teacher);
            $list = fn(): array =>
                deadlines::between([$this->course->id => $this->course], $this->now, $this->now + WEEKSECS);
            $list();
            $before = $DB->perf_get_reads();
            $this->assertCount(1, $list());
            $reads = $DB->perf_get_reads() - $before;
            $this->setAdminUser();
            return $reads;
        };
        $add(1);
        $few = $reads();
        $add(20);
        $many = $reads();
        $this->assertLessThanOrEqual($few, $many, "1 quiz: $few reads, 21 quizzes: $many reads");
    }

    public function test_a_full_list_links_to_the_calendar(): void {
        for ($i = 1; $i <= 7; $i++) {
            $this->assignment("Task $i", 2);
        }
        $this->setUser($this->learner);
        $this->assertSame('', dashboard::for_user('student')['agenda']['calendarurl']);
        $this->setAdminUser();
        $this->assignment('Task 8', 3);
        $this->assignment('Task 9', 3);
        $this->setUser($this->learner);
        $agenda = dashboard::for_user('student')['agenda'];
        $this->assertCount(8, array_merge($agenda['rows'], $agenda['more']));
        $this->assertStringContainsString('/calendar/view.php?view=upcoming', $agenda['calendarurl']);
    }
}
