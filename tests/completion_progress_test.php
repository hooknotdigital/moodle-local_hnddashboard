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
 * Optional Completion Progress connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use block_completion_progress\completion_progress as provider;
use local_hnddashboard\local\completion_progress;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;

#[\PHPUnit\Framework\Attributes\CoversClass(completion_progress::class)]
/**
 * Tests use the real block schema and availability rules when the verified build is installed.
 *
 * @covers \local_hnddashboard\local\completion_progress
 */
final class completion_progress_test extends \advanced_testcase {
    /**
     * Create a Completion Progress block instance on the course page.
     *
     * @param int $courseid Course ID.
     * @param string $title Block title.
     * @param array $config Optional block config overrides.
     * @return \stdClass
     */
    private function create_cp_block(int $courseid, string $title, array $config = []): \stdClass {
        $context = \context_course::instance($courseid);
        $block = $this->getDataGenerator()->create_block('completion_progress', [
            'parentcontextid' => $context->id,
            'pagetypepattern' => 'course-view-*',
            'showinsubcontexts' => 0,
            'defaultweight' => 5,
            'timecreated' => time(),
            'timemodified' => time(),
            'defaultregion' => 'side-post',
            'configdata' => base64_encode(serialize((object)($config + [
                'orderby' => provider::ORDERBY_TIME,
                'longbars' => 'squeeze',
                'progressBarIcons' => 0,
                'showpercentage' => 0,
                'progressTitle' => $title,
                'activitiesincluded' => 'activitycompletion',
                'group' => '0',
            ]))),
        ]);
        \context_block::instance($block->id);
        return $block;
    }

    public function test_student_progress_deduplicates_blocks_and_preserves_access_and_core_progress(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('block_completion_progress', completion_progress::VERSION)) {
            $this->markTestSkipped('Optional Completion Progress build ' . completion_progress::VERSION . '.');
        }
        set_config('enablecompletion', 1);
        set_config('showcourses', 1, 'local_hnddashboard');
        set_config('showcompletionprogress', 1, 'local_hnddashboard');

        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Field Science 101', 'enablecompletion' => 1]);
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $east = $gen->create_group(['courseid' => $course->id, 'name' => 'East']);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        groups_add_member($west->id, $student->id);

        // Before adding any Completion Progress blocks, core progress is preserved and CP is absent.
        $donepage = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'Done intro',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $dueassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Next due report',
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => $now + 2 * DAYSECS,
        ]);
        $laterpage = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'Follow-up reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => $now + 5 * DAYSECS,
        ]);
        $hiddenpage = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'Hidden instructor page',
            'visible' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $restriction = \core_availability\tree::get_root_json([
            \availability_date\condition::get_json('>=', $now + 30 * DAYSECS),
        ], \core_availability\tree::OP_AND, false);
        $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Embargoed task',
            'availability' => json_encode($restriction),
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => $now + DAYSECS,
        ]);
        // Shown-but-locked restriction (showc=true -> availableinfo non-empty) must also never become next accessible.
        $hinted = \core_availability\tree::get_root_json([
            \availability_date\condition::get_json('>=', $now + 30 * DAYSECS),
        ], \core_availability\tree::OP_AND, true);
        $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Hinted locked task',
            'availability' => json_encode($hinted),
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => $now + DAYSECS,
        ]);
        // Label has no URL and should never become the next clickable activity.
        $gen->create_module('label', [
            'course' => $course->id,
            'name' => 'Static section banner',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $submittedassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Submitted draft report',
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL,
            'completionexpected' => $now + 3 * DAYSECS,
        ]);
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $submittedassign->cmid,
            'userid' => $student->id,
            'status' => 'submitted',
            'onlinetext' => 'Submitted answer.',
        ]);

        $completion = new \completion_info($course);
        $completion->update_state(get_fast_modinfo($course)->get_cm($donepage->cmid), COMPLETION_COMPLETE, $student->id);

        $this->setUser($student);
        $coreonly = dashboard::for_user('student');
        $this->assertTrue($coreonly['courses'][0]['tracked']);
        $this->assertGreaterThan(0, $coreonly['courses'][0]['percent']);
        $this->assertArrayNotHasKey('completionprogress', $coreonly);

        // Configure two overlapping blocks, one East-only block, and one hidden block on course view.
        $this->setAdminUser();
        $this->create_cp_block($course->id, 'Selected checkpoints', [
            'activitiesincluded' => 'selectedactivities',
            'selectactivities' => ['page-' . $donepage->id, 'assign-' . $dueassign->id],
        ]);
        $this->create_cp_block($course->id, 'All tracked items', [
            'activitiesincluded' => 'activitycompletion',
        ]);
        $eastonly = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'East private brief',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->create_cp_block($course->id, 'East tracker', [
            'activitiesincluded' => 'selectedactivities',
            'selectactivities' => ['page-' . $eastonly->id],
            'group' => 'group-' . $east->id,
        ]);
        $hiddenblock = $this->create_cp_block($course->id, 'Hidden tracker');
        $DB->insert_record('block_positions', [
            'blockinstanceid' => $hiddenblock->id,
            'contextid' => \context_course::instance($course->id)->id,
            'pagetype' => 'course-view-topics',
            'subpage' => '',
            'visible' => 0,
            'region' => 'side-post',
            'weight' => 9,
        ]);

        // Add three more completed/pending courses to exercise the 3-row limit and in-place expansion.
        $extracourses = [];
        for ($i = 1; $i <= 3; $i++) {
            $ec = $gen->create_course(['fullname' => "Extra course $i", 'enablecompletion' => 1]);
            $gen->enrol_user($student->id, $ec->id, 'student');
            $ep = $gen->create_module('page', [
                'course' => $ec->id,
                'name' => "Extra task $i",
                'completion' => COMPLETION_TRACKING_MANUAL,
            ]);
            if ($i < 3) {
                $eccompletion = new \completion_info($ec);
                $eccompletion->update_state(get_fast_modinfo($ec)->get_cm($ep->cmid), COMPLETION_COMPLETE, $student->id);
            }
            $this->create_cp_block($ec->id, "Extra block $i", ['activitiesincluded' => 'activitycompletion']);
            $extracourses[] = $ec;
        }

        $this->setUser($student);
        $data = dashboard::for_user('student');
        $cp = $data['completionprogress'];
        $this->assertNotEmpty($cp);
        // Primary rows show top 3 (most relevant incomplete courses first, capped at 3).
        $this->assertCount(3, $cp['items']);
        $this->assertNotEmpty($cp['moreitems']);

        // Deduplicated count in Field Science 101: Done intro, Next due report, Follow-up reading, Embargoed task,
        // Static section banner, Submitted draft report, East private brief (selected by All tracked items) = 7 unique items
        // across Block 1 & Block 2 (Done intro and Next due report were NOT double-counted as 9!).
        $primary = $cp['items'][0];
        $this->assertSame('Next due report', $primary['name']);
        $this->assertSame(1, $primary['done']);
        $this->assertSame(7, $primary['total']);
        // The course list names the same activity, and not a later one of the same course.
        $next = array_column($data['courses'], 'nextname', 'name');
        $this->assertSame('Next due report', $next['Field Science 101']);

        // Verify embargoed, hinted-locked, and hidden tasks are never surfaced and SubmittedAssign trails Follow-up reading.
        $allnames = array_merge(array_column($cp['items'], 'name'), array_column($cp['moreitems'], 'name'));
        $this->assertNotContains('Hidden instructor page', $allnames);
        $this->assertNotContains('Embargoed task', $allnames);
        $this->assertNotContains('Hinted locked task', $allnames);
        $this->assertNotContains('Static section banner', $allnames);
        $this->assertContains('Follow-up reading', $allnames);
        $this->assertContains('Submitted draft report', $allnames);
        // Primary items appear once (no duplicate of Next due report inside moreitems).
        $this->assertSame(1, array_count_values($allnames)['Next due report']);

        // Turning off showcompletionprogress hides Completion Progress while leaving core progress intact.
        set_config('showcompletionprogress', 0, 'local_hnddashboard');
        $off = dashboard::for_user('student');
        $this->assertTrue($off['courses'][0]['tracked']);
        $this->assertArrayNotHasKey('completionprogress', $off);

        // Disabling the block plugin itself omits Completion Progress cleanly and keeps core progress working.
        set_config('showcompletionprogress', 1, 'local_hnddashboard');
        $this->setAdminUser();
        \core\plugininfo\block::enable_plugin('completion_progress', 0);
        try {
            $this->setUser($student);
            $disabled = dashboard::for_user('student');
            $this->assertTrue($disabled['courses'][0]['tracked']);
            $this->assertArrayNotHasKey('completionprogress', $disabled);
        } finally {
            $this->setAdminUser();
            \core\plugininfo\block::enable_plugin('completion_progress', 1);
        }

        // Valid zero completed state when every tracked activity in a dedicated single-block course is finished.
        $this->setUser($student);
        $completedrows = array_values(array_filter(
            array_merge($cp['items'], $cp['moreitems']),
            static fn(array $row): bool => $row['course'] === 'Extra course 1'
        ));
        $this->assertCount(1, $completedrows);
        $this->assertFalse($completedrows[0]['hasurl']);
        $this->assertSame(get_string('completionprogresscompleteone', 'local_hnddashboard'), $completedrows[0]['name']);
    }

    public function test_teacher_overview_boundaries_and_unique_course_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('block_completion_progress', completion_progress::VERSION)) {
            $this->markTestSkipped('Optional Completion Progress build ' . completion_progress::VERSION . '.');
        }
        set_config('enablecompletion', 1);
        set_config('showcourses', 1, 'local_hnddashboard');
        set_config('showcompletionprogress', 1, 'local_hnddashboard');

        $gen = $this->getDataGenerator();
        $course = $gen->create_course([
            'fullname' => 'Fieldwork Teams',
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
            'enablecompletion' => 1,
        ]);
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $east = $gen->create_group(['courseid' => $course->id, 'name' => 'East']);
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $course->id, 'teacher');
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        assign_capability(
            'moodle/site:accessallgroups',
            CAP_PROHIBIT,
            $teacherrole->id,
            \context_course::instance($course->id)->id
        );

        $p1 = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'Shared gear check',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $p2 = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'West survey',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $p3 = $gen->create_module('page', [
            'course' => $course->id,
            'name' => 'East survey',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);

        $this->create_cp_block($course->id, 'West checkpoints', [
            'activitiesincluded' => 'selectedactivities',
            'selectactivities' => ['page-' . $p1->id, 'page-' . $p2->id],
            'group' => 'group-' . $west->id,
        ]);
        $this->create_cp_block($course->id, 'Whole-course tracker', [
            'activitiesincluded' => 'selectedactivities',
            'selectactivities' => ['page-' . $p1->id],
            'group' => '0',
        ]);
        $this->create_cp_block($course->id, 'East checkpoints', [
            'activitiesincluded' => 'selectedactivities',
            'selectactivities' => ['page-' . $p3->id],
            'group' => 'group-' . $east->id,
        ]);

        // Without any group membership in SEPARATEGROUPS, teacher overviews are omitted.
        $this->setUser($teacher);
        $this->assertArrayNotHasKey('completionprogress', dashboard::for_user('teacher'));

        // Adding teacher to West reveals West + Whole-course blocks with deduplicated course count = 2, never East.
        groups_add_member($west->id, $teacher->id);
        $data = dashboard::for_user('teacher');
        $items = $data['completionprogress']['items'];
        $names = array_column($items, 'name');
        $this->assertSame(['West checkpoints', 'Whole-course tracker'], $names);
        $this->assertNotContains('East checkpoints', $names);
        $this->assertSame(2, $items[0]['courseunique']);
        $this->assertStringContainsString('/blocks/completion_progress/overview.php', $items[0]['url']);

        // Hiding My courses hides Completion Progress as well.
        set_config('showcourses', 0, 'local_hnddashboard');
        $nocourses = dashboard::for_user('teacher');
        $this->assertArrayNotHasKey('completionprogress', $nocourses);
    }
}
