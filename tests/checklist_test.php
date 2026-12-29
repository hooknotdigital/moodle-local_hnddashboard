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
 * Optional Checklist connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\checklist;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;
use local_hnddashboard\local\layout;
use local_hnddashboard\local\zoom;

#[\PHPUnit\Framework\Attributes\CoversClass(checklist::class)]
/**
 * Tests use the real external schema when the verified release is installed.
 *
 * @covers \local_hnddashboard\local\checklist
 */
final class checklist_test extends \advanced_testcase {
    /**
     * Insert a checklist item row directly for fixture setup.
     *
     * @param int $checklistid Checklist instance ID.
     * @param string $text Item display text.
     * @param array $fields Optional column overrides.
     * @return int
     */
    private function insert_item(int $checklistid, string $text, array $fields = []): int {
        global $DB;
        static $pos = 1;
        return $DB->insert_record('checklist_item', $fields + [
            'checklist' => $checklistid,
            'userid' => 0,
            'displaytext' => $text,
            'position' => $pos++,
            'indent' => 0,
            'itemoptional' => 0,
            'duetime' => 0,
            'eventid' => 0,
            'colour' => 'black',
            'moduleid' => 0,
            'hidden' => 0,
            'groupingid' => 0,
        ]);
    }

    public function test_learner_required_items_exclude_optional_private_hidden_and_other_groupings(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_checklist', checklist::VERSION)) {
            $this->markTestSkipped('Optional Checklist build ' . checklist::VERSION . '.');
        }
        set_config('showchecklist', 1, 'local_hnddashboard');
        set_config('showpriority', 1, 'local_hnddashboard');
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $west = $gen->create_group(['courseid' => $course->id]);
        $east = $gen->create_group(['courseid' => $course->id]);
        $westgrouping = $gen->create_grouping(['courseid' => $course->id]);
        groups_assign_grouping($westgrouping->id, $west->id);
        $alice = $gen->create_user();
        $bob = $gen->create_user();
        $gen->enrol_user($alice->id, $course->id, 'student');
        $gen->enrol_user($bob->id, $course->id, 'student');
        groups_add_member($west->id, $alice->id);
        groups_add_member($east->id, $bob->id);

        $studentlist = $gen->create_module('checklist', [
            'course' => $course->id, 'name' => 'Prep checklist', 'teacheredit' => 0,
        ]);
        $bothlist = $gen->create_module('checklist', [
            'course' => $course->id, 'name' => 'Signoff checklist', 'teacheredit' => 2,
        ]);
        $hiddenlist = $gen->create_module('checklist', [
            'course' => $course->id, 'name' => 'Draft checklist', 'visible' => 0,
        ]);

        $doneitem = $this->insert_item((int)$studentlist->id, 'Read safety rules');
        $dueitem = $this->insert_item((int)$studentlist->id, 'Upload lab log', ['duetime' => $now + 2 * DAYSECS]);
        $this->insert_item((int)$studentlist->id, 'Optional reading', ['itemoptional' => 1]);
        $this->insert_item((int)$studentlist->id, 'Section header', ['itemoptional' => 2]);
        $this->insert_item((int)$studentlist->id, 'Hidden manual', ['hidden' => 1]);
        $this->insert_item((int)$studentlist->id, 'Hidden module', ['hidden' => 2]);
        $this->insert_item((int)$studentlist->id, 'Alice private note', ['userid' => $alice->id]);
        $this->insert_item((int)$studentlist->id, 'Bob private note', ['userid' => $bob->id]);
        $westitem = $this->insert_item((int)$studentlist->id, 'West gear check', ['groupingid' => $westgrouping->id]);
        $this->insert_item((int)$hiddenlist->id, 'Unpublished item');

        $bothitem = $this->insert_item((int)$bothlist->id, 'Practical demo');
        $DB->insert_record('checklist_check', [
            'item' => $doneitem, 'userid' => $alice->id, 'usertimestamp' => $now - 60, 'teachermark' => 0, 'teachertimestamp' => 0,
        ]);
        // In teacheredit=2 mode, student tick alone does not satisfy required completion until teacher signs off.
        $DB->insert_record('checklist_check', [
            'item' => $bothitem, 'userid' => $alice->id, 'usertimestamp' => $now - 60, 'teachermark' => 0, 'teachertimestamp' => 0,
        ]);

        $this->setUser($alice);
        $alicedata = dashboard::for_user('student');
        $cards = array_column($alicedata['checklist']['items'], null, 'name');
        $this->assertSame(['Prep checklist', 'Signoff checklist'], array_keys($cards));
        $this->assertSame(2, $cards['Prep checklist']['remaining']);
        $this->assertSame(3, $cards['Prep checklist']['total']);
        $this->assertSame(1, $cards['Signoff checklist']['remaining']);
        $this->assertSame('Upload lab log', $alicedata['priority']['name']);
        $this->assertTrue($alicedata['priority']['ischecklist']);

        // Bob belongs to East, so the West grouping item is excluded from his required total.
        $this->setUser($bob);
        $bobcards = array_column(dashboard::for_user('student')['checklist']['items'], null, 'name');
        $this->assertSame(2, $bobcards['Prep checklist']['total']);

        // Completing Alice's remaining items produces the valid zero finished state.
        $this->setAdminUser();
        foreach ([$dueitem, $westitem] as $itemid) {
            $DB->insert_record('checklist_check', [
                'item' => $itemid, 'userid' => $alice->id, 'usertimestamp' => $now, 'teachermark' => 0, 'teachertimestamp' => 0,
            ]);
        }
        $DB->set_field('checklist_check', 'teachermark', 1, ['item' => $bothitem, 'userid' => $alice->id]);
        $this->setUser($alice);
        $finished = dashboard::for_user('student');
        $this->assertArrayNotHasKey('priority', $finished);
        $this->assertSame([0, 0], array_column($finished['checklist']['items'], 'remaining'));
        $this->assertSame(0, $finished['checklist']['open']);
    }

    public function test_after_class_priority_fallback_and_teacher_signoff_boundaries(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (
            !integrations::supports('mod_checklist', checklist::VERSION) ||
                !integrations::supports('mod_zoom', zoom::VERSION)
        ) {
            $this->markTestSkipped('Optional Checklist and Zoom fixtures.');
        }
        set_config('clientid', 'phpunit-client', 'zoom');
        set_config('clientsecret', 'phpunit-secret', 'zoom');
        set_config('accountid', 'phpunit-account', 'zoom');
        set_config('showzoom', 1, 'local_hnddashboard');
        set_config('showchecklist', 1, 'local_hnddashboard');
        set_config('showpriority', 1, 'local_hnddashboard');
        set_config('showactions', 1, 'local_hnddashboard');

        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $west = $gen->create_group(['courseid' => $course->id]);
        $east = $gen->create_group(['courseid' => $course->id]);
        $westgrouping = $gen->create_grouping(['courseid' => $course->id]);
        groups_assign_grouping($westgrouping->id, $west->id);
        $alice = $gen->create_user();
        $ivy = $gen->create_user();
        $suspended = $gen->create_user();
        $tutor = $gen->create_user();
        $gen->enrol_user($alice->id, $course->id, 'student');
        $gen->enrol_user($ivy->id, $course->id, 'student');
        $gen->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $gen->enrol_user($tutor->id, $course->id, 'teacher');
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $teacherrole, \context_course::instance($course->id)->id);
        groups_add_member($west->id, $alice->id);
        groups_add_member($west->id, $tutor->id);
        groups_add_member($east->id, $ivy->id);

        $gen->create_module('zoom', [
            'course' => $course->id, 'name' => 'Morning briefing', 'start_time' => $now - 300,
            'duration' => HOURSECS, 'exists_on_zoom' => 1,
        ]);
        $gen->create_module('assign', [
            'course' => $course->id, 'name' => 'Final essay', 'duedate' => $now + 3 * DAYSECS,
        ]);

        // Student-only checklist must not appear in teacher sign-offs.
        $studentonly = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Self check', 'teacheredit' => 0]);
        $this->insert_item((int)$studentonly->id, 'Self check item');

        // Teacher-marked checklist with a shared item and a West-grouping item.
        $teacherlist = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Field sign-off', 'teacheredit' => 1]);
        $shared = $this->insert_item((int)$teacherlist->id, 'Complete safety drill', ['duetime' => $now + DAYSECS]);
        $westonly = $this->insert_item((int)$teacherlist->id, 'West briefing check', ['groupingid' => $westgrouping->id]);
        $this->insert_item((int)$teacherlist->id, 'Optional sign-off', ['itemoptional' => 1]);

        // Both-mode checklist: only items ticked by students await teacher sign-off.
        $bothlist = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Dual sign-off', 'teacheredit' => 2]);
        $bothitem1 = $this->insert_item((int)$bothlist->id, 'Draft notes');
        $this->insert_item((int)$bothlist->id, 'Not yet ticked by student');
        $DB->insert_record('checklist_check', [
            'item' => $bothitem1,
            'userid' => $alice->id,
            'usertimestamp' => $now - 120,
            'teachermark' => 0,
            'teachertimestamp' => 0,
        ]);
        $DB->insert_record('checklist_check', [
            'item' => $bothitem1, 'userid' => $ivy->id, 'usertimestamp' => $now - 120, 'teachermark' => 0, 'teachertimestamp' => 0,
        ]);

        // Before class ends, Zoom holds priority; after class ends, Checklist takes priority;
        // once marked, Assignment takes priority.
        $this->setUser($alice);
        $this->assertSame('Morning briefing', dashboard::for_user('student')['priority']['name']);
        $this->mock_clock_with_frozen($now + 2 * HOURSECS);
        $after = dashboard::for_user('student');
        $this->assertSame('Complete safety drill', $after['priority']['name']);
        $this->assertTrue($after['priority']['ischecklist']);

        $this->setAdminUser();
        $DB->insert_record('checklist_check', [
            'item' => $shared, 'userid' => $alice->id, 'usertimestamp' => 0, 'teachermark' => 1, 'teachertimestamp' => $now,
        ]);
        $this->setUser($alice);
        $this->assertSame('Final essay is due', dashboard::for_user('student')['priority']['name']);

        // Restricted West tutor counts only Alice's pending items (not Ivy in East, not suspended).
        $this->setUser($tutor);
        $teachcards = array_column(dashboard::for_user('teacher')['checklist']['items'], null, 'name');
        $this->assertSame(['Field sign-off', 'Dual sign-off'], array_keys($teachcards));
        $this->assertSame(1, $teachcards['Field sign-off']['pending']);
        $this->assertSame(1, $teachcards['Dual sign-off']['pending']);
        $this->assertStringContainsString('/mod/checklist/report.php', $teachcards['Field sign-off']['url']);

        // Signing off Alice's remaining items yields the valid zero teacher state.
        $this->setAdminUser();
        $DB->insert_record('checklist_check', [
            'item' => $westonly, 'userid' => $alice->id, 'usertimestamp' => 0, 'teachermark' => 1, 'teachertimestamp' => $now,
        ]);
        $DB->set_field('checklist_check', 'teachermark', 1, ['item' => $bothitem1, 'userid' => $alice->id]);
        $this->setUser($tutor);
        $signed = array_column(dashboard::for_user('teacher')['checklist']['items'], null, 'name');
        $this->assertSame(0, $signed['Field sign-off']['pending']);

        // Removing the tutor from West hides separate-group checklists.
        $this->setAdminUser();
        groups_remove_member($west->id, $tutor->id);
        $this->setUser($tutor);
        $this->assertArrayNotHasKey('checklist', dashboard::for_user('teacher'));

        // Turning off showchecklist removes every trace from learner and teacher.
        set_config('showchecklist', 0, 'local_hnddashboard');
        $this->setUser($alice);
        $this->assertArrayNotHasKey('checklist', dashboard::for_user('student'));
    }

    public function test_old_dates_give_way_to_what_comes_next(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_checklist', checklist::VERSION)) {
            $this->markTestSkipped('Optional Checklist build ' . checklist::VERSION . '.');
        }
        set_config('showchecklist', 1, 'local_hnddashboard');
        set_config('showpriority', 1, 'local_hnddashboard');
        set_config('showactions', 1, 'local_hnddashboard');
        $now = (new \DateTimeImmutable('2026-12-09 15:00', \core_date::get_server_timezone_object()))->getTimestamp();
        $this->mock_clock_with_frozen($now);
        $today = usergetmidnight($now);
        $gen = $this->getDataGenerator();
        $learner = $gen->create_user();
        $priority = function (array $dates) use ($gen, $learner): array {
            $this->setAdminUser();
            $course = $gen->create_course();
            $gen->enrol_user($learner->id, $course->id, 'student');
            $list = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Kit', 'teacheredit' => 0]);
            foreach ($dates as $name => $due) {
                $this->insert_item((int)$list->id, $name, ['duetime' => $due]);
            }
            $this->setUser($learner);
            return checklist::summary([$course->id => $course], 'student', \core\di::get(\core\clock::class)->time())['priority'];
        };
        $old = ['Last term' => $today - 90 * DAYSECS];
        $late = ['Late' => $today - 3 * DAYSECS, 'Later than late' => $today - DAYSECS];
        $this->assertSame('Today', $priority($old + $late + ['Friday' => $today + 2 * DAYSECS, 'Today' => $today])['name']);
        $this->assertSame('Later than late', $priority($old + $late + ['Any time' => 0])['name']);
        $undated = $priority($old + ['Any time' => 0]);
        $this->assertSame(['Any time', 0], [$undated['name'], $undated['due']]);

        // Overdue checklist items stand back for an assignment that is still to come.
        $this->setAdminUser();
        $course = $gen->create_course();
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->create_module('assign', ['course' => $course->id, 'name' => 'Essay', 'duedate' => $now + 2 * DAYSECS]);
        $list = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Trip', 'teacheredit' => 0]);
        $this->insert_item((int)$list->id, 'Late form', ['duetime' => $today - DAYSECS]);
        $this->setUser($learner);
        $this->assertSame('Essay is due', dashboard::for_user('student')['priority']['name']);
        // An item due today leads until the day is over, and is not marked late.
        $this->insert_item((int)$list->id, 'Form for today', ['duetime' => $today]);
        $first = dashboard::for_user('student')['priority'];
        $this->assertSame(['Form for today', 'Today'], [$first['name'], $first['chip']]);
    }

    public function test_sign_offs_are_counted_before_the_list_is_shortened(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_checklist', checklist::VERSION)) {
            $this->markTestSkipped('Optional Checklist build ' . checklist::VERSION . '.');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$member, $other, $teacher] = [$gen->create_user(), $gen->create_user(), $gen->create_user()];
        $gen->enrol_user($member->id, $course->id, 'student');
        $gen->enrol_user($other->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $group = $gen->create_group(['courseid' => $course->id]);
        $grouping = $gen->create_grouping(['courseid' => $course->id]);
        groups_assign_grouping($grouping->id, $group->id);
        groups_add_member($group->id, $member->id);
        global $DB;
        for ($i = 1; $i <= 7; $i++) {
            $list = $gen->create_module('checklist', ['course' => $course->id, 'name' => "List $i", 'teacheredit' => 1]);
            $item = $this->insert_item((int)$list->id, 'Item', ['groupingid' => $i === 7 ? $grouping->id : 0]);
            // The first list is signed off for both learners.
            foreach ($i === 1 ? [$member, $other] : [] as $learner) {
                $DB->insert_record('checklist_check', ['item' => $item, 'userid' => $learner->id, 'usertimestamp' => 0,
                    'teachermark' => 1, 'teachertimestamp' => time()]);
            }
        }
        $this->setUser($teacher);
        $card = checklist::summary([$course->id => $course], 'teacher', time())['card'];
        $this->assertSame([7, 11], [$card['total'], $card['open']]);
        $this->assertSame(['List 2', 'List 3', 'List 4', 'List 5', 'List 6'], array_column($card['items'], 'name'));

        // A teacher who hides the sign-offs does not wait for them to be counted.
        set_config('showchecklist', 1, 'local_hnddashboard');
        $this->assertArrayHasKey('checklist', dashboard::for_user('teacher'));
        $reads = static function () use ($DB): int {
            dashboard::for_user('teacher');
            $before = $DB->perf_get_reads();
            dashboard::for_user('teacher');
            return $DB->perf_get_reads() - $before;
        };
        $shown = $reads();
        $layout = layout::for_view('teacher');
        $layout->change('hide', 'checklist');
        $layout->save();
        $this->assertArrayNotHasKey('checklist', dashboard::for_user('teacher'));
        $this->assertLessThan($shown, $reads());
    }

    public function test_sign_offs_of_a_large_course_are_counted_without_loading_them(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!integrations::supports('mod_checklist', checklist::VERSION)) {
            $this->markTestSkipped('Optional Checklist build ' . checklist::VERSION . '.');
        }
        if (!function_exists('memory_reset_peak_usage')) {
            $this->markTestSkipped('Needs PHP 8.2 to measure the memory of one call.');
        }
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $list = $gen->create_module('checklist', ['course' => $course->id, 'name' => 'Induction', 'teacheredit' => 1]);
        $itemids = array_map(fn(int $i): int => $this->insert_item((int)$list->id, "Item $i"), range(1, 20));
        $marks = [];
        for ($i = 0; $i < 200; $i++) {
            $learner = $gen->create_and_enrol($course, 'student');
            foreach ($itemids as $itemid) {
                $marks[] = ['item' => $itemid, 'userid' => $learner->id, 'usertimestamp' => 0,
                    'teachermark' => $itemid === end($itemids) ? 0 : 1, 'teachertimestamp' => 0];
            }
        }
        $DB->insert_records('checklist_check', $marks);
        unset($marks);
        $this->setUser($teacher);
        // The last item is still to be signed off for everyone.
        $this->assertSame(200, checklist::summary([$course->id => $course], 'teacher', time())['card']['open']);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        checklist::summary([$course->id => $course], 'teacher', time());
        // Loading the 4,000 marks takes more than a megabyte.
        $this->assertLessThan(500 * 1024, memory_get_peak_usage() - $before);
    }
}
