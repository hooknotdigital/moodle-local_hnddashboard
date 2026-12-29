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
 * Since your last visit / Recent updates and privacy preference regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;
use local_hnddashboard\local\period;
use local_hnddashboard\local\recent_updates;
use local_hnddashboard\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(recent_updates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
/**
 * Verify session stability, workspace separation, visibility/source/group checks, dedupe and privacy export.
 *
 * @covers \local_hnddashboard\local\recent_updates
 * @covers \local_hnddashboard\privacy\provider
 */
final class recent_updates_test extends \advanced_testcase {
    /**
     * Save a direct gradebook grade/feedback row with an explicit modification timestamp cleanly.
     *
     * @param \stdClass $course Course record.
     * @param string $modname Activity module name.
     * @param int $instanceid Module instance ID.
     * @param int $userid Learner user ID.
     * @param float|null $grade Final grade value, or null.
     * @param string $feedback Feedback text.
     * @param int $timemodified Timestamp to store on the grade record.
     * @param int $itemhidden Grade item hidden flag.
     * @param int $gradehidden User grade hidden flag.
     */
    private function record_grade_update(
        \stdClass $course,
        string $modname,
        int $instanceid,
        int $userid,
        ?float $grade,
        string $feedback,
        int $timemodified,
        int $itemhidden = 0,
        int $gradehidden = 0
    ): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $gi = \grade_item::fetch([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => $modname,
            'iteminstance' => $instanceid,
        ]);
        if (!$gi) {
            $cm = get_coursemodule_from_instance($modname, $instanceid, $course->id, false, MUST_EXIST);
            $gi = new \grade_item([
                'courseid' => $course->id,
                'itemtype' => 'mod',
                'itemmodule' => $modname,
                'iteminstance' => $instanceid,
                'itemname' => $cm->name,
                'gradetype' => GRADE_TYPE_VALUE,
                'grademax' => 100,
                'grademin' => 0,
            ], false);
            $gi->insert();
        }
        if ((int)$gi->hidden !== $itemhidden) {
            $gi->hidden = $itemhidden;
            $gi->update();
        }
        $gi->update_final_grade($userid, $grade, 'gradebook', $feedback, FORMAT_HTML);
        $gg = $DB->get_record('grade_grades', ['itemid' => $gi->id, 'userid' => $userid], '*', MUST_EXIST);
        $DB->update_record('grade_grades', (object)[
            'id' => $gg->id,
            'hidden' => $gradehidden,
            'timemodified' => $timemodified,
        ]);
    }

    /**
     * Check first-visit fallback, same-session stability, next-login rollover, and Learning vs Teaching isolation.
     */
    public function test_session_stability_next_visit_and_workspace_isolation(): void {
        global $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showupdates', 1, 'local_hnddashboard');
        set_config('showh5p', 1, 'local_hnddashboard');

        $t0 = time() + DAYSECS;
        $clock = $this->mock_clock_with_frozen($t0);
        $gen = $this->getDataGenerator();
        $learncourse = $gen->create_course(['fullname' => 'Alpine Flora', 'showgrades' => 1]);
        $teachcourse = $gen->create_course(['fullname' => 'Field Seminar']);
        $dual = $gen->create_user();
        $student = $gen->create_user();
        $gen->enrol_user($dual->id, $learncourse->id, 'student');
        $gen->enrol_user($dual->id, $teachcourse->id, 'editingteacher');
        $gen->enrol_user($student->id, $teachcourse->id, 'student');

        $assign1 = $gen->create_module('assign', ['course' => $learncourse->id, 'name' => 'Transect notes', 'grade' => 100]);
        $assign2 = $gen->create_module('assign', ['course' => $learncourse->id, 'name' => 'Soil sample lab', 'grade' => 100]);
        $teachassign = $gen->create_module('assign', [
            'course' => $teachcourse->id,
            'name' => 'Seminar abstract',
            'submissiondrafts' => 0,
            'assignsubmission_onlinetext_enabled' => 1,
        ]);

        // Pre-existing feedback within 7 days plus a fresh submission in Teaching course.
        $this->record_grade_update(
            $learncourse,
            'assign',
            (int)$assign1->id,
            (int)$dual->id,
            84.0,
            'Detailed transect feedback.',
            $t0 - HOURSECS
        );
        $cm = get_coursemodule_from_instance('assign', $teachassign->id, $teachcourse->id, false, MUST_EXIST);
        $gen->get_plugin_generator('mod_assign')->create_submission([
            'cmid' => $cm->id,
            'userid' => $student->id,
            'status' => 'submitted',
            'onlinetext' => 'Abstract text.',
        ]);
        $GLOBALS['DB']->set_field('assign_submission', 'timemodified', $t0 - 1800, [
            'assignment' => $teachassign->id,
            'userid' => $student->id,
        ]);

        // The first visit lists the week without marking anything as new, and a refresh changes nothing.
        $SESSION = new \stdClass();
        $this->setUser($dual);
        $first = dashboard::for_user('student');
        $this->assertSame('Last 7 days', $first['updates']['window']);
        $this->assertFalse($first['updates']['items'][0]['isnew']);
        $this->assertSame(['Transect notes'], array_column($first['updates']['items'], 'name'));
        $this->assertSame('Feedback released', $first['updates']['items'][0]['label']);

        $clock->set_to($t0 + 60);
        $refreshed = dashboard::for_user('student');
        $this->assertFalse($refreshed['updates']['items'][0]['isnew']);
        $this->assertSame(['Transect notes'], array_column($refreshed['updates']['items'], 'name'));

        // New submissions are counted in the grading list instead of being listed twice.
        $firstteach = dashboard::for_user('teacher');
        $this->assertArrayNotHasKey('updates', $firstteach);
        $this->assertSame(['1 new'], array_column($firstteach['assignments'], 'newlabel'));

        // A later visit still lists the week, with nothing new in it.
        $SESSION = new \stdClass();
        $clock->set_to($t0 + 120);
        $second = dashboard::for_user('student');
        $this->assertSame([false], array_column($second['updates']['items'], 'isnew'));

        // A grade released after that visit is marked as new.
        $this->setAdminUser();
        $this->record_grade_update($learncourse, 'assign', (int)$assign2->id, (int)$dual->id, 91.0, '', $t0 + 180);
        $SESSION = new \stdClass();
        $clock->set_to($t0 + 240);
        $this->setUser($dual);
        $third = dashboard::for_user('student');
        $this->assertSame(['Soil sample lab', 'Transect notes'], array_column($third['updates']['items'], 'name'));
        $this->assertSame([true, false], array_column($third['updates']['items'], 'isnew'));
        $this->assertSame('Grade released', $third['updates']['items'][0]['label']);
        unset($clock);
    }

    /**
     * Verify hidden grades, course showgrades=0, unreleased workflow, source toggles and Privacy API export.
     */
    public function test_hidden_grades_workflow_source_toggles_and_privacy_provider(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showupdates', 1, 'local_hnddashboard');
        set_config('showh5p', 1, 'local_hnddashboard');

        $t0 = time() + DAYSECS;
        $clock = $this->mock_clock_with_frozen($t0);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Stream Hydrology', 'showgrades' => 1]);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');

        $visible = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Visible report', 'grade' => 100]);
        $hiddenitem = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Hidden item grade', 'grade' => 100]);
        $hiddengrade = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Hidden user grade', 'grade' => 100]);
        $workflow = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Moderated portfolio',
            'grade' => 100,
            'markingworkflow' => 1,
        ]);
        $h5p = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Stream check',
            'enabletracking' => 1,
            'grade' => 100,
        ]);

        $this->record_grade_update($course, 'assign', (int)$visible->id, (int)$student->id, 77.0, 'Clear work.', $t0 - 600);
        $this->record_grade_update(
            $course,
            'assign',
            (int)$hiddenitem->id,
            (int)$student->id,
            88.0,
            'Secret note.',
            $t0 - 500,
            1,
            0
        );
        $this->record_grade_update(
            $course,
            'assign',
            (int)$hiddengrade->id,
            (int)$student->id,
            89.0,
            'Secret grade.',
            $t0 - 400,
            0,
            1
        );
        $this->record_grade_update(
            $course,
            'assign',
            (int)$workflow->id,
            (int)$student->id,
            95.0,
            'Unpublished draft note.',
            $t0 - 300
        );
        $DB->insert_record('assign_user_flags', (object)[
            'assignment' => $workflow->id,
            'userid' => $student->id,
            'workflowstate' => 'inmarking',
        ]);
        $this->record_grade_update($course, 'h5pactivity', (int)$h5p->id, (int)$student->id, 80.0, '', $t0 - 200);

        $SESSION = new \stdClass();
        $this->setUser($student);
        $data = dashboard::for_user('student', 0, false);
        $this->assertSame(['Stream check', 'Visible report'], array_column($data['updates']['items'], 'name'));

        // Turning off showh5p hides H5P gradebook updates inside Recent updates too.
        set_config('showh5p', 0, 'local_hnddashboard');
        $noh5p = dashboard::for_user('student', 0, false);
        $this->assertSame(['Visible report'], array_column($noh5p['updates']['items'], 'name'));

        // Releasing marking workflow reveals Moderated portfolio cleanly.
        $DB->set_field('assign_user_flags', 'workflowstate', 'released', ['assignment' => $workflow->id, 'userid' => $student->id]);
        $released = dashboard::for_user('student', 0, false);
        $this->assertSame(['Moderated portfolio', 'Visible report'], array_column($released['updates']['items'], 'name'));

        // Hiding course grades suppresses grade updates completely.
        $DB->set_field('course', 'showgrades', 0, ['id' => $course->id]);
        $this->assertArrayNotHasKey('updates', dashboard::for_user('student', 0, false));

        // Disabling showupdates neither renders the card nor records visit preferences.
        $DB->set_field('course', 'showgrades', 1, ['id' => $course->id]);
        set_config('showupdates', 0, 'local_hnddashboard');
        $SESSION = new \stdClass();
        $this->assertArrayNotHasKey('updates', dashboard::for_user('student'));
        $this->assertNull(get_user_preferences(recent_updates::PREF_PREFIX . 'student', null, $student->id));

        // Re-enabling showupdates persists preference and exports cleanly via Moodle Privacy API.
        set_config('showupdates', 1, 'local_hnddashboard');
        $SESSION = new \stdClass();
        dashboard::for_user('student');
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('local_hnddashboard'));
        $this->assertCount(6, $collection->get_collection());
        \core_privacy\local\request\writer::reset();
        provider::export_user_preferences((int)$student->id);
        $prefs = \core_privacy\local\request\writer::with_context(\context_system::instance())
            ->get_user_preferences('local_hnddashboard');
        $this->assertObjectHasProperty(recent_updates::PREF_PREFIX . 'student', $prefs);
        unset($clock);
    }

    public function test_grades_moved_into_a_hidden_category_are_left_out(): void {
        global $CFG, $SESSION;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showupdates', 1, 'local_hnddashboard');
        $now = time() + DAYSECS;
        $this->mock_clock_with_frozen($now);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['showgrades' => 1]);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $outer = new \grade_category($gen->create_grade_category(['courseid' => $course->id, 'fullname' => 'Draft']), false);
        $inner = new \grade_category($gen->create_grade_category(['courseid' => $course->id, 'fullname' => 'Inside']), false);
        $inner->set_parent($outer->id);
        $outer->set_hidden(1);
        foreach (['Shown report' => null, 'Hidden report' => $outer, 'Nested report' => $inner] as $name => $category) {
            $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => $name, 'grade' => 100]);
            if ($category) {
                $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $assign->id,
                    'courseid' => $course->id]);
                $item->set_parent($category->id);
                $this->assertFalse($item->is_hidden());
            }
            $this->record_grade_update($course, 'assign', (int)$assign->id, (int)$student->id, 70.0, 'Note.', $now - HOURSECS);
        }
        $SESSION = new \stdClass();
        $this->setUser($student);
        $this->assertSame(['Shown report'], array_column(dashboard::for_user('student')['updates']['items'], 'name'));
    }

    /**
     * Give one user or group its own due date, as the assignment's override page does.
     *
     * @param \assign $assign Assignment to change.
     * @param array $override The due date, with a userid or a groupid.
     */
    private function save_override(\assign $assign, array $override): void {
        global $DB;
        $instance = $assign->get_instance();
        if (class_exists(\mod_assign\override_manager::class)) {
            (new \mod_assign\override_manager($instance, $assign->get_context()))->save_overrides([$override]);
            return;
        }
        // Moodle 4.5 has no override manager, so these are the steps of its override page.
        $isgroup = isset($override['groupid']);
        $record = (object)($override + ['assignid' => $instance->id]);
        if ($isgroup) {
            $record->sortorder = 1;
        }
        $record->id = $DB->insert_record('assign_overrides', $record);
        $key = $isgroup ? "{$instance->id}_g_{$record->groupid}" : "{$instance->id}_u_{$record->userid}";
        \cache::make('mod_assign', 'overrides')->delete($key);
        $params = [
            'context' => $assign->get_context(),
            'objectid' => $record->id,
            'other' => ['assignid' => $instance->id],
        ];
        if ($isgroup) {
            $params['other']['groupid'] = $record->groupid;
            \mod_assign\event\group_override_created::create($params)->trigger();
        } else {
            $params['relateduserid'] = $record->userid;
            \mod_assign\event\user_override_created::create($params)->trigger();
        }
        assign_update_events($assign, $record);
    }

    /**
     * Verify confirmed deadline moves, no false positives on intro edits, personal/group overrides and certificates.
     */
    public function test_deadline_changes_overrides_revocation_and_teacher_scope(): void {
        global $CFG, $DB, $SESSION;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/calendar/lib.php');
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        set_config('showupdates', 1, 'local_hnddashboard');
        set_config('showcertificates', 1, 'local_hnddashboard');
        set_config('showgrading', 1, 'local_hnddashboard');

        $gen = $this->getDataGenerator();
        $course = $gen->create_course([
            'fullname' => 'Coastal Ecology',
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $weststudent = $gen->create_user();
        $eaststudent = $gen->create_user();
        $westteacher = $gen->create_user();
        $gen->enrol_user($weststudent->id, $course->id, 'student');
        $gen->enrol_user($eaststudent->id, $course->id, 'student');
        $gen->enrol_user($westteacher->id, $course->id, 'teacher');
        $teacherroleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'moodle/site:accessallgroups',
            CAP_PROHIBIT,
            $teacherroleid,
            \context_course::instance($course->id)->id
        );
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $east = $gen->create_group(['courseid' => $course->id, 'name' => 'East']);
        groups_add_member($west->id, $weststudent->id);
        groups_add_member($west->id, $westteacher->id);
        groups_add_member($east->id, $eaststudent->id);

        $future = time();
        $unmoved = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Unchanged brief',
            'duedate' => $future + 3 * DAYSECS,
        ]);
        $moved = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Extended field report',
            'duedate' => $future + 4 * DAYSECS,
        ]);
        $expired = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Already closed essay',
            'duedate' => $future + 2 * DAYSECS,
        ]);
        $groupassign = $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'West cohort brief',
            'duedate' => $future + 5 * DAYSECS,
            'assignsubmission_onlinetext_enabled' => 1,
            'submissiondrafts' => 0,
        ]);

        // Wait boundary before edits so event creation precedes $since cleanly.
        get_log_manager()->dispose();
        $base = time();
        // Date the creation logs two hours back, because edits in the first hour are not reported.
        $DB->set_field('logstore_standard_log', 'timecreated', $base - 2 * HOURSECS);

        // Editing an event with the exact same timestart must NOT create a "Date changed" item.
        $unmovedeventid = $DB->get_field('event', 'id', [
            'modulename' => 'assign',
            'instance' => $unmoved->id,
            'eventtype' => 'due',
        ], MUST_EXIST);
        $ceunmoved = \calendar_event::load($unmovedeventid);
        $ceunmoved->update(
            (object)['id' => $unmovedeventid, 'timestart' => $future + 3 * DAYSECS, 'name' => 'Edited description'],
            false
        );

        // Moving Extended field report twice (+5d then +6d) must deduplicate into one row showing latest date (+6d).
        $movedeventid = $DB->get_field('event', 'id', [
            'modulename' => 'assign',
            'instance' => $moved->id,
            'eventtype' => 'due',
        ], MUST_EXIST);
        $cemoved = \calendar_event::load($movedeventid);
        $cemoved->update(
            (object)['id' => $movedeventid, 'timestart' => $future + 5 * DAYSECS, 'timesort' => $future + 5 * DAYSECS],
            false
        );
        $cemoved = \calendar_event::load($movedeventid);
        $latestdue = $future + 6 * DAYSECS;
        $cemoved->update((object)['id' => $movedeventid, 'timestart' => $latestdue, 'timesort' => $latestdue], false);

        // An expired moved deadline (< $now) must be omitted.
        $expiredeventid = $DB->get_field('event', 'id', [
            'modulename' => 'assign',
            'instance' => $expired->id,
            'eventtype' => 'due',
        ], MUST_EXIST);
        $ceexp = \calendar_event::load($expiredeventid);
        $ceexp->update((object)['id' => $expiredeventid, 'timestart' => $base - 60, 'timesort' => $base - 60], false);

        // Personal user override applies only to the targeted learner.
        $movedcm = get_coursemodule_from_instance('assign', $moved->id, $course->id, false, MUST_EXIST);
        $movedobj = new \assign(\context_module::instance($movedcm->id), $movedcm, $course);
        $this->save_override($movedobj, [
            'userid' => $eaststudent->id,
            'duedate' => $future + 8 * DAYSECS,
        ]);

        // Group override on West cohort brief applies only to West members.
        $groupcm = get_coursemodule_from_instance('assign', $groupassign->id, $course->id, false, MUST_EXIST);
        $assignobj = new \assign(\context_module::instance($groupcm->id), $groupcm, $course);
        $this->save_override($assignobj, [
            'groupid' => $west->id,
            'duedate' => $future + 7 * DAYSECS,
        ]);
        get_log_manager()->dispose();

        // Record all recent updates at $base + 5 and evaluate at $now = $base + 10.
        $now = $base + 10;
        $DB->set_field_select('logstore_standard_log', 'timecreated', $base + 5, 'timecreated >= ?', [$base]);
        $clock = $this->mock_clock_with_frozen($now);

        set_user_preference(recent_updates::PREF_PREFIX . 'student', $base, $weststudent->id);
        set_user_preference(recent_updates::PREF_PREFIX . 'student', $base, $eaststudent->id);

        $SESSION = new \stdClass();
        $this->setUser($weststudent);
        $westdata = dashboard::for_user('student');
        $westnames = array_column($westdata['updates']['items'], 'name');
        sort($westnames);
        $this->assertSame(['Extended field report', 'West cohort brief'], $westnames);

        $SESSION = new \stdClass();
        $this->setUser($eaststudent);
        $eastdata = dashboard::for_user('student');
        $eastby = array_column($eastdata['updates']['items'], null, 'name');
        $this->assertSame(['Extended field report'], array_keys($eastby));
        $this->assertSame('Date changed for you', $eastby['Extended field report']['label']);
        $westby = array_column($westdata['updates']['items'], null, 'name');
        $this->assertSame('Date changed', $westby['Extended field report']['label']);

        // Optional Custom certificate revocation removes the issued update immediately.
        if (integrations::supports('mod_customcert', 2026100505)) {
            $this->setAdminUser();
            $cert = $gen->create_module('customcert', ['course' => $course->id, 'name' => 'Field certificate']);
            $service = \mod_customcert\service\certificate_issue_service::create();
            $issueid = $service->issue_certificate($cert->id, $eaststudent->id);
            $DB->set_field('customcert_issues', 'timecreated', $base + 6, ['id' => $issueid]);

            $SESSION = new \stdClass();
            set_user_preference(recent_updates::PREF_PREFIX . 'student', $base, $eaststudent->id);
            $this->setUser($eaststudent);
            $withcert = array_column(dashboard::for_user('student')['updates']['items'], 'name');
            $this->assertContains('Field certificate', $withcert);

            $this->setAdminUser();
            (new \mod_customcert\service\issue_repository())->delete($issueid);
            $SESSION = new \stdClass();
            set_user_preference(recent_updates::PREF_PREFIX . 'student', $base, $eaststudent->id);
            $this->setUser($eaststudent);
            $revoked = array_column(dashboard::for_user('student')['updates']['items'], 'name');
            $this->assertNotContains('Field certificate', $revoked);
        }

        // West teacher sees only West submissions in Teaching, not East submissions.
        $this->setAdminUser();
        $assigngen = $gen->get_plugin_generator('mod_assign');
        $assigngen->create_submission([
            'cmid' => $groupcm->id,
            'userid' => $weststudent->id,
            'status' => 'submitted',
            'onlinetext' => 'West submission text.',
        ]);
        $assigngen->create_submission([
            'cmid' => $groupcm->id,
            'userid' => $eaststudent->id,
            'status' => 'submitted',
            'onlinetext' => 'East submission text.',
        ]);
        $DB->set_field('assign_submission', 'timemodified', $base + 7, ['assignment' => $groupassign->id]);
        set_user_preference(recent_updates::PREF_PREFIX . 'teacher', $base, $westteacher->id);
        $SESSION = new \stdClass();
        $this->setUser($westteacher);
        $counts = array_column(dashboard::for_user('teacher')['assignments'], 'newlabel', 'name');
        $this->assertSame('1 new', $counts['West cohort brief']);
        unset($clock);
    }

    public function test_a_grade_hidden_until_a_date_is_news_on_that_date(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('showupdates', 1, 'local_hnddashboard');
        $now = time();
        $this->mock_clock_with_frozen($now);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $releases = ['Released today' => $now - 60, 'Released long ago' => $now - 20 * DAYSECS, 'Not yet' => $now + 60];
        foreach ($releases as $name => $time) {
            $quiz = $gen->create_module('quiz', ['course' => $course->id, 'name' => $name, 'grade' => 100]);
            $this->record_grade_update($course, 'quiz', $quiz->id, $learner->id, 70.0, '', $now - 30 * DAYSECS, $time);
        }
        $own = $gen->create_module('quiz', ['course' => $course->id, 'name' => 'One learner only', 'grade' => 100]);
        $this->record_grade_update($course, 'quiz', $own->id, $learner->id, 70.0, '', $now - 30 * DAYSECS, 0, $now - 120);
        $this->setUser($learner);
        $items = array_column(dashboard::for_user('student')['updates']['items'], 'time', 'name');
        $this->assertSame(['Released today' => $now - 60, 'One learner only' => $now - 120], $items);
    }

    public function test_looking_at_the_page_as_someone_else_is_not_their_visit(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $learner = $gen->create_user();
        $pref = recent_updates::PREF_PREFIX . 'student';
        $this->setAdminUser();
        \core\session\manager::loginas($learner->id, \context_system::instance());
        recent_updates::previous_visit('student', time());
        $this->assertNull(get_user_preferences($pref, null, $learner->id));
        $this->setUser($learner);
        recent_updates::previous_visit('student', time());
        $this->assertNotNull(get_user_preferences($pref, null, $learner->id));
    }

    public function test_the_log_is_read_once_for_each_changed_date(): void {
        global $CFG, $DB, $SESSION;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/calendar/lib.php');
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        set_config('showupdates', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$first, $second] = [$gen->create_user(), $gen->create_user()];
        $gen->enrol_user($first->id, $course->id, 'student');
        $gen->enrol_user($second->id, $course->id, 'student');
        $base = time();
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Essay', 'duedate' => $base + 5 * DAYSECS]);
        $DB->set_field('logstore_standard_log', 'timecreated', $base - 30 * DAYSECS);
        $DB->set_field('event', 'timemodified', $base - 30 * DAYSECS, []);
        $eventid = $DB->get_field('event', 'id', ['modulename' => 'assign', 'instance' => $assign->id, 'eventtype' => 'due']);
        $move = static function (int $days) use ($base, $eventid): void {
            $time = $base + $days * DAYSECS;
            \calendar_event::load($eventid)->update((object)['id' => $eventid, 'timestart' => $time, 'timesort' => $time], false);
        };
        $this->mock_clock_with_frozen($base + MINSECS);
        $dates = function (\stdClass $user) use (&$SESSION): array {
            $SESSION = new \stdClass();
            $this->setUser($user);
            $items = dashboard::for_user('student')['updates']['items'] ?? [];
            $this->setAdminUser();
            return array_column($items, 'subdetail');
        };
        $date = static fn(int $days): string => 'New date ' . dashboard::format_date($base + $days * DAYSECS, $base + MINSECS);
        // Someone who looks back a month has seen a change of ten days ago.
        $move(7);
        $DB->set_field_select('logstore_standard_log', 'timecreated', $base - 10 * DAYSECS, 'timecreated >= ?', [$base - DAYSECS]);
        $DB->set_field('event', 'timemodified', $base - 10 * DAYSECS, ['id' => $eventid]);
        set_user_preference(period::PREFERENCE, 'month', $first->id);
        $this->assertSame([$date(7)], $dates($first));
        set_user_preference(period::PREFERENCE, 'week', $first->id);
        $this->assertSame([], $dates($first));
        $move(8);
        // Moodle writes the log after the change, so a page can be opened in between. That answer is not kept.
        $logs = $DB->get_records('logstore_standard_log', ['objecttable' => 'event'], 'id');
        $latest = array_pop($logs);
        $DB->delete_records('logstore_standard_log', ['id' => $latest->id]);
        $this->assertSame([], $dates($first));
        $DB->insert_record('logstore_standard_log', $latest);
        $this->assertSame([$date(8)], $dates($first));
        // Another change is seen straight away.
        $move(9);
        $this->assertSame([$date(9)], $dates($first));
        // The next learner gets the same answer without the log.
        $DB->delete_records('logstore_standard_log');
        $this->assertSame([$date(9)], $dates($second));
    }

    public function test_only_new_dates_are_reported_and_teachers_see_the_main_one_first(): void {
        global $CFG, $DB, $SESSION;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        require_once($CFG->dirroot . '/calendar/lib.php');
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        set_config('showupdates', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$learner, $teacher] = [$gen->create_user(), $gen->create_user()];
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $group = $gen->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $learner->id);
        $base = time();
        $assign = static function (string $name) use ($gen, $course, $base): \assign {
            $record = $gen->create_module('assign', ['course' => $course->id, 'name' => $name, 'duedate' => $base + 5 * DAYSECS]);
            $cm = get_fast_modinfo($course)->get_cm($record->cmid);
            return new \assign($cm->context, $cm, $course);
        };
        [$both, $grouponly, $dateless, $extended] =
            [$assign('Both moved'), $assign('Group only'), $assign('No new date'), $assign('Extended')];
        $DB->set_field('logstore_standard_log', 'timecreated', $base - 30 * DAYSECS);
        $DB->set_field('event', 'timemodified', $base - 30 * DAYSECS, []);

        $move = static function (\assign $assign, int $days) use ($DB, $base): void {
            $id = $DB->get_field('event', 'id', ['modulename' => 'assign', 'instance' => $assign->get_instance()->id,
                'eventtype' => 'due', 'groupid' => 0], MUST_EXIST);
            $time = $base + $days * DAYSECS;
            \calendar_event::load($id)->update((object)['id' => $id, 'timestart' => $time, 'timesort' => $time], false);
        };
        $move($both, 8);
        $this->save_override($both, ['groupid' => $group->id, 'duedate' => $base + 9 * DAYSECS]);
        $this->save_override($grouponly, ['groupid' => $group->id, 'duedate' => $base + 10 * DAYSECS]);
        $this->save_override($dateless, ['userid' => $learner->id, 'cutoffdate' => $base + 20 * DAYSECS]);
        $extended->save_user_extension($learner->id, $base + 7 * DAYSECS);
        $move($extended, 6);

        $this->mock_clock_with_frozen($base + 10);
        $page = function (\stdClass $user, string $view) use (&$SESSION): array {
            $SESSION = new \stdClass();
            $this->setUser($user);
            $rows = [];
            foreach (dashboard::for_user($view)['updates']['items'] as $item) {
                $rows[$item['name']] = [$item['label'], $item['subdetail']];
            }
            ksort($rows);
            return $rows;
        };
        $date = static fn(int $days): string => 'New date ' . dashboard::format_date($base + $days * DAYSECS, $base + 10);
        $this->assertSame([
            'Both moved' => ['Date changed for you', $date(9)],
            'Extended' => ['Date changed for you', $date(7)],
            'Group only' => ['Date changed for you', $date(10)],
        ], $page($learner, 'student'));
        $this->assertSame([
            'Both moved' => ['Date changed', $date(8)],
            'Extended' => ['Date changed', $date(6)],
            'Group only' => ['Date changed', $date(10)],
        ], $page($teacher, 'teacher'));
    }
}
