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
 * Tests for the redirect from the Moodle Dashboard.
 *
 * @package    local_hnddashboard
 * @category   test
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\routing;

#[\PHPUnit\Framework\Attributes\CoversClass(routing::class)]
/**
 * Check who is taken from the Moodle Dashboard to the plugin's page, and when.
 *
 * @covers \local_hnddashboard\local\routing
 */
final class routing_test extends \advanced_testcase {
    /**
     * A page with the same type and layout as the Moodle Dashboard of the current person.
     *
     * @param string $path Address of the page.
     * @return \moodle_page
     */
    private static function dashboard_page(string $path = '/my/index.php'): \moodle_page {
        global $USER;
        $page = new \moodle_page();
        $page->set_context(\context_user::instance($USER->id));
        $page->set_url($path);
        $page->set_pagelayout('mydashboard');
        $page->set_pagetype('my-index');
        $page->set_blocks_editing_capability('moodle/my:manageblocks');
        return $page;
    }

    public function test_edit_mode_from_another_page_does_not_bring_back_the_moodle_dashboard(): void {
        global $USER;
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $gen->create_course()->id, 'editingteacher');
        $this->setUser($teacher);
        $page = self::dashboard_page();
        $this->assertTrue(routing::replaces($page, ''));
        // Edit mode was turned on in a course.
        $USER->editing = 1;
        $this->assertTrue($page->user_is_editing());
        $this->assertTrue(routing::replaces($page, ''));
        // Asking to edit the Moodle Dashboard opens it, and it stays while blocks are added and moved.
        $this->assertFalse(routing::replaces($page, 'edit=1'));
        $this->assertFalse(routing::replaces($page, ''));
        // It ends when editing is turned off.
        $USER->editing = 0;
        $this->assertTrue(routing::replaces($page, ''));
        $USER->editing = 1;
        $this->assertTrue(routing::replaces($page, ''));
        // It also ends when editing is turned off on another page, and turned on again before the next visit.
        $this->assertFalse(routing::replaces($page, 'edit=1'));
        $coursepage = new \moodle_page();
        $coursepage->set_context(\context_system::instance());
        $coursepage->set_url('/course/view.php');
        $coursepage->set_pagetype('course-view');
        $this->assertFalse(routing::replaces($coursepage, ''));
        $this->assertFalse(routing::replaces($page, ''));
        $USER->editing = 0;
        $this->assertFalse(routing::replaces($coursepage, ''));
        $USER->editing = 1;
        $this->assertTrue(routing::replaces($page, ''));
        set_config('enabled', 0, 'local_hnddashboard');
        $this->assertFalse(routing::replaces($page, ''));
    }

    public function test_a_first_visit_with_editing_on_gives_the_person_their_own_dashboard(): void {
        global $CFG, $DB, $USER;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $own = static fn(\stdClass $user): bool =>
            $DB->record_exists('my_pages', ['userid' => $user->id, 'private' => 1, 'name' => '__default']);
        $user = $gen->create_user();
        $this->setUser($user);
        $page = self::dashboard_page();
        $this->assertFalse(routing::starts_own_dashboard($page, 'edit=1'));
        $USER->editing = 1;
        $this->assertFalse(routing::starts_own_dashboard($page, ''));
        $this->assertFalse($own($user));
        // The page is made once, and then the Dashboard opens as usual.
        $this->assertTrue(routing::starts_own_dashboard($page, 'edit=1'));
        $this->assertTrue($own($user));
        $this->assertFalse(routing::starts_own_dashboard($page, 'edit=1'));

        // Nobody has a page of their own when the site shows everyone the same one.
        $CFG->forcedefaultmymoodle = 1;
        $second = $gen->create_user();
        $this->setUser($second);
        $USER->editing = 1;
        $this->assertFalse(routing::starts_own_dashboard(self::dashboard_page(), 'edit=1'));
        $this->assertFalse($own($second));
    }

    public function test_the_default_dashboard_can_still_be_opened(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_hnddashboard');
        $this->setAdminUser();
        $this->assertTrue(routing::replaces(self::dashboard_page(), ''));
        $this->assertFalse(routing::replaces(self::dashboard_page('/my/indexsys.php'), ''));
    }

    public function test_people_without_a_page_of_their_own_keep_the_moodle_dashboard(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $manager = $gen->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($roleid, $manager->id, \context_system::instance());
        $this->setUser($manager);
        $this->assertFalse(routing::replaces(self::dashboard_page(), ''));
        $gen->enrol_user($manager->id, $course->id, 'student');
        $this->assertTrue(routing::replaces(self::dashboard_page(), ''));
    }
}
