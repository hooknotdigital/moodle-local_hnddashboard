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
 * Optional Level Up XP (block_xp) connector regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use block_xp\di;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\xp;

#[\PHPUnit\Framework\Attributes\CoversClass(xp::class)]
/**
 * Verify version gating, course vs site scope, personal XP non-merging, block visibility and capabilities.
 *
 * @covers \local_hnddashboard\local\xp
 */
final class xp_test extends \advanced_testcase {
    /**
     * Add a Level Up XP block instance inside a course or system context and initialise its block context.
     *
     * @param \context $context Parent context for the block.
     * @param string $pagetype Page type pattern.
     * @param string|null $subpage Optional subpage pattern.
     * @return \stdClass
     */
    private function add_xp_block(
        \context $context,
        string $pagetype = 'course-view-*',
        ?string $subpage = null
    ): \stdClass {
        $gen = $this->getDataGenerator();
        $record = [
            'parentcontextid' => $context->id,
            'pagetypepattern' => $pagetype,
            'showinsubcontexts' => 0,
            'defaultregion' => 'side-post',
            'defaultweight' => 5,
        ];
        if ($subpage !== null) {
            $record['subpagepattern'] = $subpage;
        }
        $bi = $gen->create_block('xp', $record);
        \context_block::instance($bi->id);
        return $bi;
    }

    public function test_requires_verified_release_and_excludes_unused_hidden_and_unearned_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\core_plugin_manager::instance()->get_plugin_info('block_xp')) {
            $this->markTestSkipped('Optional block_xp is not installed.');
        }
        di::reset_container();
        set_config('showxp', 1, 'local_hnddashboard');
        set_config('block_xp_context', CONTEXT_COURSE);

        $gen = $this->getDataGenerator();
        $ecology = $gen->create_course(['fullname' => 'Ecology Lab']);
        $fieldwork = $gen->create_course(['fullname' => 'Fieldwork Teams']);
        $unused = $gen->create_course(['fullname' => 'Unused Course']);
        $nopoints = $gen->create_course(['fullname' => 'No Points Course']);
        $hiddenblock = $gen->create_course(['fullname' => 'Hidden Block Course']);

        $student = $gen->create_user();
        $teacher = $gen->create_user();
        foreach ([$ecology, $fieldwork, $unused, $nopoints, $hiddenblock] as $course) {
            $gen->enrol_user($student->id, $course->id, 'student');
            $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        }

        // Only Ecology, Fieldwork, No Points and Hidden Block get block_xp instances.
        $this->add_xp_block(\context_course::instance($ecology->id));
        $this->add_xp_block(\context_course::instance($fieldwork->id));
        $this->add_xp_block(\context_course::instance($nopoints->id));
        $hiddenbi = $this->add_xp_block(\context_course::instance($hiddenblock->id));
        $DB->insert_record('block_positions', (object)[
            'blockinstanceid' => $hiddenbi->id,
            'contextid' => \context_course::instance($hiddenblock->id)->id,
            'pagetype' => 'course-view-topics',
            'subpage' => '',
            'visible' => 0,
            'region' => 'side-post',
            'weight' => 5,
        ]);

        // Separate per-course points: never merge totals across courses; Hidden Block also has points but is hidden.
        $factory = di::get('course_world_factory');
        $factory->get_world($ecology->id)->get_store()->set($student->id, 380);
        $factory->get_world($fieldwork->id)->get_store()->set($student->id, 150);
        $factory->get_world($hiddenblock->id)->get_store()->set($student->id, 220);

        $this->setUser($student);
        $card = dashboard::for_user('student')['xp'] ?? [];
        $items = array_column($card['items'] ?? [], null, 'name');
        $this->assertCount(2, $items);
        $this->assertSame('Level 3', $items['My level in Ecology Lab']['status']);
        $this->assertSame('99 XP to next level', $items['My level in Ecology Lab']['detail']);
        $this->assertSame(380, $items['My level in Ecology Lab']['xp']);
        $this->assertSame(99, $items['My level in Ecology Lab']['xptonext']);
        $this->assertStringContainsString('/blocks/xp/index.php', $items['My level in Ecology Lab']['url']);
        $this->assertStringContainsString('infos', $items['My level in Ecology Lab']['url']);
        $this->assertSame('Level 2', $items['My level in Fieldwork Teams']['status']);
        $this->assertSame('126 XP to next level', $items['My level in Fieldwork Teams']['detail']);
        $this->assertArrayNotHasKey('My level in Unused Course', $items);
        $this->assertArrayNotHasKey('My level in No Points Course', $items);
        $this->assertArrayNotHasKey('My level in Hidden Block Course', $items);

        // Pausing XP gain still preserves existing earned level and points progress.
        $ecoworld = $factory->get_world($ecology->id);
        $ecoworld->get_config()->set('enabled', 0);
        $paused = array_column(dashboard::for_user('student')['xp']['items'], null, 'name');
        $this->assertSame('Level 3', $paused['My level in Ecology Lab']['status']);
        $ecoworld->get_config()->set('enabled', 1);

        // Teaching workspace never displays learner XP cards.
        $this->setUser($teacher);
        $this->assertArrayNotHasKey('xp', dashboard::for_user('teacher'));

        // URL fallback respects enableinfos=0 -> ladder -> course/view.php when both are disabled.
        $ecoworld->get_config()->set('enableinfos', 0);
        $this->setUser($student);
        $ladderitems = array_column(dashboard::for_user('student')['xp']['items'], null, 'name');
        $this->assertStringContainsString('ladder', $ladderitems['My level in Ecology Lab']['url']);
        $ecoworld->get_config()->set('enableladder', 0);
        $courseitems = array_column(dashboard::for_user('student')['xp']['items'], null, 'name');
        $this->assertStringContainsString('/course/view.php', $courseitems['My level in Ecology Lab']['url']);

        // Prohibiting block/xp:view removes that course cleanly while keeping Fieldwork Teams.
        $this->setAdminUser();
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability('block/xp:view', CAP_PROHIBIT, $studentrole->id, \context_course::instance($ecology->id)->id);
        $this->setUser($student);
        $restricted = array_column(dashboard::for_user('student')['xp']['items'], null, 'name');
        $this->assertSame(['My level in Fieldwork Teams'], array_keys($restricted));

        // Disabling dashboard showxp omits the card cleanly.
        $this->setAdminUser();
        set_config('showxp', 0, 'local_hnddashboard');
        $this->setUser($student);
        $this->assertArrayNotHasKey('xp', dashboard::for_user('student'));
        set_config('showxp', 1, 'local_hnddashboard');

        // Disabled block_xp hides all Level Up XP cards.
        $this->setAdminUser();
        \core\plugininfo\block::enable_plugin('xp', 0);
        try {
            $this->assertFalse(xp::configured());
            $this->setUser($student);
            $this->assertArrayNotHasKey('xp', dashboard::for_user('student'));
        } finally {
            $this->setAdminUser();
            \core\plugininfo\block::enable_plugin('xp', 1);
        }

        // Newer block_xp build keeps the card on when API requirements match; older builds are rejected.
        $reqs = \local_hnddashboard\local\integrations::requirements_for('block_xp');
        try {
            \local_hnddashboard\local\integrations::set_test_requirements('block_xp', [
                'minversion' => xp::VERSION - 2,
                'testedversion' => xp::VERSION - 1,
            ] + $reqs);
            $this->assertTrue(xp::configured());
            $this->setUser($student);
            $this->assertArrayHasKey('xp', dashboard::for_user('student'));

            $this->setAdminUser();
            \local_hnddashboard\local\integrations::set_test_requirements('block_xp', [
                'minversion' => xp::VERSION + 1,
                'testedversion' => xp::VERSION + 1,
            ] + $reqs);
            $this->assertFalse(xp::configured());
            $this->setUser($student);
            $this->assertArrayNotHasKey('xp', dashboard::for_user('student'));
        } finally {
            $this->setAdminUser();
            \local_hnddashboard\local\integrations::reset_caches();
        }
    }

    public function test_site_wide_scope_and_top_level_boundary(): void {
        global $CFG;
        require_once($CFG->dirroot . '/my/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\core_plugin_manager::instance()->get_plugin_info('block_xp')) {
            $this->markTestSkipped('Optional block_xp is not installed.');
        }
        di::reset_container();
        if (!xp::configured()) {
            $this->markTestSkipped('Verified block_xp build is unavailable.');
        }
        set_config('showxp', 1, 'local_hnddashboard');
        set_config('block_xp_context', CONTEXT_SYSTEM);
        di::reset_container();

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Per-course Ignore Unit']);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');

        // Without any system/frontpage block instance, site-wide XP omits the card.
        $this->setUser($student);
        $this->assertArrayNotHasKey('xp', dashboard::for_user('student'));

        // Place block on default dashboard; learner with no site points record still sees nothing.
        $this->setAdminUser();
        $defaultmy = my_get_page(null, MY_PAGE_PRIVATE);
        $this->add_xp_block(\context_system::instance(), 'my-index', (string)$defaultmy->id);
        $this->setUser($student);
        $this->assertArrayNotHasKey('xp', dashboard::for_user('student'));

        // Award site-wide XP beyond maximum level (Level 10).
        $this->setAdminUser();
        $siteworld = di::get('course_world_factory')->get_world(SITEID);
        $toprequired = (int)$siteworld->get_levels_info()->get_level(10)->get_xp_required();
        $siteworld->get_store()->set($student->id, $toprequired + 50);

        $this->setUser($student);
        $sitecard = dashboard::for_user('student')['xp'] ?? [];
        $this->assertCount(1, $sitecard['items'] ?? []);
        $this->assertSame('Site-wide level', $sitecard['items'][0]['name']);
        $this->assertSame('Level 10', $sitecard['items'][0]['status']);
        $this->assertSame('Top level reached', $sitecard['items'][0]['detail']);
        $this->assertSame('site', $sitecard['items'][0]['scope']);
        $this->assertStringContainsString('/blocks/xp/index.php', $sitecard['items'][0]['url']);

        // Reset global XP scope cleanly for subsequent tests.
        $this->setAdminUser();
        set_config('block_xp_context', CONTEXT_COURSE);
        di::reset_container();
    }
}
