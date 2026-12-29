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
 * Optional Questionnaire (mod_questionnaire) connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\questionnaire;
use mod_questionnaire\local\response\questionnaire_responses;
use mod_questionnaire\questionnaire as mod_questionnaire;

#[\PHPUnit\Framework\Attributes\CoversClass(questionnaire::class)]
/**
 * Verify version gating, survey filtering, timing rules, anonymity, separate groups and release modes.
 *
 * @covers \local_hnddashboard\local\questionnaire
 */
final class questionnaire_test extends \advanced_testcase {
    /**
     * Create an active Questionnaire instance with a default yes/no question unless skipped.
     *
     * @param \stdClass $course Course record.
     * @param array $record Optional instance fields.
     * @param bool $withquestion Whether to add a default yes/no question.
     * @param string $realm Survey realm ('private', 'public', or 'template').
     * @return mod_questionnaire
     */
    private function create_survey(
        \stdClass $course,
        array $record = [],
        bool $withquestion = true,
        string $realm = 'private'
    ): mod_questionnaire {
        $qgen = $this->getDataGenerator()->get_plugin_generator('mod_questionnaire');
        $q = $qgen->create_instance(['course' => $course->id] + $record);
        if ($realm !== 'private') {
            $qgen->create_content($q, ['realm' => $realm]);
        }
        if ($withquestion) {
            $qgen->create_question($q, [
                'surveyid' => $q->surveyid(),
                'name' => 'Q1',
                'typeid' => QUESYESNO,
                'content' => 'Confirm field check?',
            ]);
        }
        return mod_questionnaire::from_instanceid($q->id());
    }

    /**
     * Record either a complete submission or an incomplete draft at a controlled timestamp.
     *
     * @param mod_questionnaire $q Questionnaire instance.
     * @param int $userid Respondent user ID.
     * @param bool $complete True to commit the response, false for a draft.
     * @param int|null $submitted Optional submitted timestamp override.
     * @return int
     */
    private function record_response(
        mod_questionnaire $q,
        int $userid,
        bool $complete = true,
        ?int $submitted = null
    ): int {
        global $DB;
        $questions = $q->questions();
        $first = reset($questions);
        $responses = new questionnaire_responses($q);
        $rid = $responses->response_insert((object)[
            'sec' => 1,
            'rid' => 0,
            'a' => $q->id(),
            'q' . $first->id() => 'y',
        ], $userid, !$complete);
        if ($complete) {
            $responses->response_commit($rid);
            if ($submitted !== null) {
                $DB->set_field('questionnaire_response', 'submitted', $submitted, ['id' => $rid]);
            }
        }
        return (int)$rid;
    }

    public function test_requires_verified_release_and_excludes_hidden_templates_and_empty_surveys(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $installed = \core_plugin_manager::instance()->get_plugin_info('mod_questionnaire');
        if ((int)($installed->versiondb ?? 0) < questionnaire::VERSION) {
            $this->markTestSkipped('Optional mod_questionnaire is not installed, or older than the dashboard reads.');
        }
        set_config('showquestionnaire', 1, 'local_hnddashboard');
        $now = time();
        $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Field Survey Lab']);
        $student = $gen->create_user();
        $teacher = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');

        $this->create_survey($course, ['name' => 'Open reflection', 'qtype' => mod_questionnaire::QTYPE_ONCE]);
        $this->create_survey($course, ['name' => 'Hidden survey', 'visible' => 0]);
        $this->create_survey($course, ['name' => 'Template survey'], true, 'template');
        $this->create_survey($course, ['name' => 'Empty survey'], false);
        $restriction = \core_availability\tree::get_root_json([
            \availability_date\condition::get_json('>=', $now + DAYSECS),
        ], \core_availability\tree::OP_AND, false);
        $this->create_survey($course, ['name' => 'Embargoed survey', 'availability' => json_encode($restriction)]);

        $this->setUser($student);
        $studentcard = dashboard::for_user('student')['questionnaire'] ?? [];
        $this->assertCount(1, $studentcard['items'] ?? []);
        $this->assertSame('Open reflection', $studentcard['items'][0]['name']);
        $this->assertSame('Open', $studentcard['items'][0]['status']);

        // Editingteacher bypasses availability restrictions (Embargoed survey visible=1),
        // but never sees hidden, template, or empty surveys.
        $this->setUser($teacher);
        $teachercard = dashboard::for_user('teacher')['questionnaire'] ?? [];
        $this->assertSame(['Open reflection', 'Embargoed survey'], array_column($teachercard['items'] ?? [], 'name'));
        $this->assertSame('0 responses', $teachercard['items'][0]['status']);
        $this->assertStringContainsString('/mod/questionnaire/view.php', $teachercard['items'][0]['url']);

        // Disabled mod_questionnaire hides all Questionnaire data cleanly.
        $this->setAdminUser();
        \core\plugininfo\mod::enable_plugin('questionnaire', 0);
        try {
            $this->assertFalse(questionnaire::configured());
            $this->setUser($student);
            $this->assertArrayNotHasKey('questionnaire', dashboard::for_user('student'));
        } finally {
            $this->setAdminUser();
            \core\plugininfo\mod::enable_plugin('questionnaire', 1);
        }

        // Newer mod_questionnaire build keeps the card on when schema and API match; older or pending builds are rejected.
        $reqs = \local_hnddashboard\local\integrations::requirements_for('mod_questionnaire');
        try {
            \local_hnddashboard\local\integrations::set_test_requirements('mod_questionnaire', [
                'minversion' => questionnaire::VERSION - 2,
                'testedversion' => questionnaire::VERSION - 1,
            ] + $reqs);
            $this->assertTrue(questionnaire::configured());
            $this->setUser($student);
            $this->assertArrayHasKey('questionnaire', dashboard::for_user('student'));

            $this->setAdminUser();
            \local_hnddashboard\local\integrations::set_test_requirements('mod_questionnaire', [
                'minversion' => questionnaire::VERSION + 1,
                'testedversion' => questionnaire::VERSION + 1,
            ] + $reqs);
            $this->assertFalse(questionnaire::configured());
            $this->setUser($student);
            $this->assertArrayNotHasKey('questionnaire', dashboard::for_user('student'));
        } finally {
            $this->setAdminUser();
            \local_hnddashboard\local\integrations::reset_caches();
        }
    }

    public function test_learner_windows_saved_drafts_frequencies_groups_and_calendar_dedup(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!questionnaire::configured()) {
            $this->markTestSkipped('Verified mod_questionnaire build is unavailable.');
        }
        set_config('showquestionnaire', 1, 'local_hnddashboard');
        set_config('showactions', 1, 'local_hnddashboard');
        set_config('enablecompletion', 1);

        $now = (new \DateTimeImmutable('2026-12-03 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $clock = $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course([
            'fullname' => 'Ecology Lab',
            'enablecompletion' => 1,
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');

        $once = $this->create_survey($course, [
            'name' => 'Course feedback',
            'qtype' => mod_questionnaire::QTYPE_ONCE,
            'closedate' => $now + 2 * DAYSECS,
            'resume' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmit' => 1,
        ]);
        $daily = $this->create_survey($course, ['name' => 'Daily check', 'qtype' => mod_questionnaire::QTYPE_DAILY]);
        $weekly = $this->create_survey($course, ['name' => 'Weekly check', 'qtype' => mod_questionnaire::QTYPE_WEEKLY]);
        $monthly = $this->create_survey($course, ['name' => 'Monthly check', 'qtype' => mod_questionnaire::QTYPE_MONTHLY]);
        $unlimited = $this->create_survey($course, ['name' => 'Ongoing check', 'qtype' => mod_questionnaire::QTYPE_UNLIMITED]);
        $this->create_survey($course, ['name' => 'Future open', 'opendate' => $now + 40 * DAYSECS]);
        $this->create_survey($course, ['name' => 'Already closed', 'closedate' => $now - 60]);

        // In SEPARATEGROUPS without a group membership, learner sees nothing.
        $this->setUser($student);
        $this->assertArrayNotHasKey('questionnaire', dashboard::for_user('student'));

        // Add student to West and save a draft on the one-time survey.
        $this->setAdminUser();
        groups_add_member($west->id, $student->id);
        $this->record_response($once, (int)$student->id, false);

        $this->setUser($student);
        $initial = dashboard::for_user('student');
        $names = array_column($initial['questionnaire']['items'], 'name');
        $this->assertContains('Course feedback', $names);
        $this->assertContains('Daily check', $names);
        $this->assertNotContains('Future open', $names);
        $this->assertNotContains('Already closed', $names);
        $this->assertSame('Course feedback', $initial['questionnaire']['items'][0]['name']);
        $this->assertSame('In progress', $initial['questionnaire']['items'][0]['status']);
        $this->assertStringContainsString('Closes', $initial['questionnaire']['items'][0]['subdetail']);
        $this->assertStringContainsString('/mod/questionnaire/view.php', $initial['questionnaire']['items'][0]['url']);

        // Calendar actions must not duplicate Questionnaire items when enabled or leak them when disabled.
        $actionnames = array_column($initial['actions'], 'name');
        $this->assertNotContains('Course feedback closes', $actionnames);
        set_config('showquestionnaire', 0, 'local_hnddashboard');
        $disabled = dashboard::for_user('student');
        $this->assertArrayNotHasKey('questionnaire', $disabled);
        $this->assertNotContains('Course feedback closes', array_column($disabled['actions'], 'name'));
        set_config('showquestionnaire', 1, 'local_hnddashboard');

        // Submit complete responses across all qtypes at $now.
        $this->setAdminUser();
        foreach ([$once, $daily, $weekly, $monthly, $unlimited] as $item) {
            $this->record_response($item, (int)$student->id, true, $now);
        }

        $this->setUser($student);
        $sameday = array_column(dashboard::for_user('student')['questionnaire']['items'], 'name');
        $this->assertSame(['Ongoing check'], $sameday);

        // Next day (2026-12-04, same week & month): Daily reopens; Weekly & Monthly still blocked.
        $clock->set_to((new \DateTimeImmutable('2026-12-04 12:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        $nextdaynames = array_column(dashboard::for_user('student')['questionnaire']['items'], 'name');
        $this->assertEqualsCanonicalizing(['Ongoing check', 'Daily check'], $nextdaynames);

        // Next week (2026-12-08, same month): Weekly reopens too.
        $clock->set_to((new \DateTimeImmutable('2026-12-08 12:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        $nextweeknames = array_column(dashboard::for_user('student')['questionnaire']['items'], 'name');
        $this->assertEqualsCanonicalizing(['Ongoing check', 'Daily check', 'Weekly check'], $nextweeknames);

        // Next month (2027-01-05): Monthly reopens too; QTYPE_ONCE stays completed/hidden.
        $clock->set_to((new \DateTimeImmutable('2027-01-05 12:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        $nextmonthnames = array_column(dashboard::for_user('student')['questionnaire']['items'], 'name');
        $this->assertEqualsCanonicalizing(['Ongoing check', 'Daily check', 'Weekly check', 'Monthly check'], $nextmonthnames);

        // Passing opendate (+41 days) unlocks Future open as well.
        $clock->set_to($now + 41 * DAYSECS);
        $openednames = array_column(dashboard::for_user('student')['questionnaire']['items'], 'name');
        $this->assertContains('Future open', $openednames);
    }

    public function test_teacher_counts_anonymity_separate_groups_respview_and_public_ownership(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!questionnaire::configured()) {
            $this->markTestSkipped('Verified mod_questionnaire build is unavailable.');
        }
        set_config('showquestionnaire', 1, 'local_hnddashboard');

        $now = time();
        $clock = $this->mock_clock_with_frozen($now);

        $gen = $this->getDataGenerator();
        $course = $gen->create_course([
            'fullname' => 'Fieldwork Teams',
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $west = $gen->create_group(['courseid' => $course->id, 'name' => 'West']);
        $east = $gen->create_group(['courseid' => $course->id, 'name' => 'East']);

        $west1 = $gen->create_user(['firstname' => 'HiddenWest', 'lastname' => 'Alpha']);
        $dualmember = $gen->create_user(['firstname' => 'HiddenBoth', 'lastname' => 'Beta']);
        $east1 = $gen->create_user(['firstname' => 'HiddenEast', 'lastname' => 'Gamma']);
        $teacher = $gen->create_user();
        $editing = $gen->create_user();
        foreach ([$west1, $dualmember, $east1] as $u) {
            $gen->enrol_user($u->id, $course->id, 'student');
        }
        $gen->enrol_user($teacher->id, $course->id, 'teacher');
        $gen->enrol_user($editing->id, $course->id, 'editingteacher');
        groups_add_member($west->id, $west1->id);
        groups_add_member($west->id, $dualmember->id);
        groups_add_member($east->id, $dualmember->id);
        groups_add_member($east->id, $east1->id);

        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        $coursecontext = \context_course::instance($course->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $teacherrole->id, $coursecontext->id);
        assign_capability('mod/questionnaire:readallresponseanytime', CAP_PROHIBIT, $teacherrole->id, $coursecontext->id);

        $always = $this->create_survey($course, [
            'name' => 'Anonymous team feedback',
            'respondenttype' => 'anonymous',
            'respview' => mod_questionnaire::RESPVIEW_ALWAYS,
        ]);
        $never = $this->create_survey($course, [
            'name' => 'Locked never release',
            'respview' => mod_questionnaire::RESPVIEW_NEVER,
        ]);
        $whenclosed = $this->create_survey($course, [
            'name' => 'Release after close',
            'respview' => mod_questionnaire::RESPVIEW_WHENCLOSED,
            'closedate' => $now + DAYSECS,
        ]);
        $whenanswered = $this->create_survey($course, [
            'name' => 'Release after answering',
            'respview' => mod_questionnaire::RESPVIEW_WHENANSWERED,
        ]);

        // Saved draft does not increment aggregate count; 2 West completions (including multi-group) + 1 East completion.
        $this->record_response($always, (int)$west1->id, true, $now);
        $this->record_response($always, (int)$dualmember->id, true, $now);
        $this->record_response($always, (int)$east1->id, true, $now);
        $this->record_response($never, (int)$west1->id, true, $now);
        $this->record_response($whenclosed, (int)$west1->id, true, $now);
        $this->record_response($whenanswered, (int)$west1->id, true, $now);
        $empty = $this->create_survey($course, [
            'name' => 'No submissions yet',
            'respview' => mod_questionnaire::RESPVIEW_ALWAYS,
        ]);
        $this->record_response($empty, (int)$west1->id, false);

        // Restricted teacher with no groups sees nothing in SEPARATEGROUPS.
        $this->setUser($teacher);
        $this->assertArrayNotHasKey('questionnaire', dashboard::for_user('teacher'));

        // Add restricted teacher to West: sees West aggregate only (2 responses, not 3 and not double-counted).
        $this->setAdminUser();
        groups_add_member($west->id, $teacher->id);
        $this->setUser($teacher);
        $westcard = dashboard::for_user('teacher')['questionnaire']['items'];
        $byname = array_column($westcard, null, 'name');
        $this->assertArrayHasKey('Anonymous team feedback', $byname);
        $this->assertSame('2 responses', $byname['Anonymous team feedback']['status']);
        $this->assertStringContainsString('/mod/questionnaire/report.php', $byname['Anonymous team feedback']['url']);
        $this->assertStringContainsString('group=' . $west->id, $byname['Anonymous team feedback']['url']);
        $this->assertSame('0 responses', $byname['No submissions yet']['status']);
        $this->assertStringContainsString('/mod/questionnaire/view.php', $byname['No submissions yet']['url']);
        $this->assertArrayNotHasKey('Locked never release', $byname);
        $this->assertArrayNotHasKey('Release after close', $byname);
        $this->assertArrayNotHasKey('Release after answering', $byname);
        $payload = json_encode($westcard);
        $this->assertStringNotContainsString('HiddenWest', $payload);
        $this->assertStringNotContainsString('HiddenBoth', $payload);
        $this->assertStringNotContainsString('HiddenEast', $payload);

        // Passing closedate unlocks RESPVIEW_WHENCLOSED.
        $clock->set_to($now + 2 * DAYSECS);
        $closedcard = array_column(dashboard::for_user('teacher')['questionnaire']['items'], null, 'name');
        $this->assertSame('1 response', $closedcard['Release after close']['status']);

        // Submitting own response unlocks RESPVIEW_WHENANSWERED (total 2 West responses: west1 + teacher).
        $clock->set_to($now);
        $this->record_response($whenanswered, (int)$teacher->id, true, $now);
        $answeredcard = array_column(dashboard::for_user('teacher')['questionnaire']['items'], null, 'name');
        $this->assertSame('2 responses', $answeredcard['Release after answering']['status']);

        // Editing teacher (accessallgroups + readallresponseanytime) sees all 3 across West + East and never-release survey.
        $this->setUser($editing);
        $allcard = array_column(dashboard::for_user('teacher')['questionnaire']['items'], null, 'name');
        $this->assertSame('3 responses', $allcard['Anonymous team feedback']['status']);
        $this->assertStringNotContainsString('group=', $allcard['Anonymous team feedback']['url']);
        $this->assertSame('1 response', $allcard['Locked never release']['status']);

        // Public survey ownership: non-owning course cannot view response aggregates; owner sees combined count.
        $this->setAdminUser();
        $coursea = $gen->create_course(['fullname' => 'Public Owner Course']);
        $courseb = $gen->create_course(['fullname' => 'Public Consumer Course']);
        $ownereditor = $gen->create_user();
        $consumereditor = $gen->create_user();
        $gen->enrol_user($ownereditor->id, $coursea->id, 'editingteacher');
        $gen->enrol_user($consumereditor->id, $courseb->id, 'editingteacher');
        $master = $this->create_survey(
            $coursea,
            ['name' => 'Shared survey owner', 'respview' => mod_questionnaire::RESPVIEW_ALWAYS],
            true,
            'public'
        );
        $child = $this->create_survey($courseb, ['name' => 'Shared survey consumer', 'sid' => $master->surveyid()], false);
        $this->record_response($child, (int)$west1->id, true, $now);

        $this->setUser($consumereditor);
        $this->assertArrayNotHasKey('questionnaire', dashboard::for_user('teacher'));

        $this->setUser($ownereditor);
        $ownercard = dashboard::for_user('teacher')['questionnaire']['items'];
        $this->assertCount(1, $ownercard);
        $this->assertSame('1 response', $ownercard[0]['status']);
    }
}
