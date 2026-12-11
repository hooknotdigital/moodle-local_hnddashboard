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
 * Tests for the system checks shown to administrators.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\site_health;

#[\PHPUnit\Framework\Attributes\CoversClass(site_health::class)]
/**
 * Verify that the rows follow Moodle's own results and stay private to administrators.
 *
 * @covers \local_hnddashboard\local\site_health
 */
final class site_health_test extends \advanced_testcase {
    public function test_cron_and_failing_tasks_follow_the_core_checks(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $DB->set_field('task_scheduled', 'faildelay', 0);
        set_config('lastcronstart', time() - 30, 'tool_task');
        set_config('lastcroninterval', 60, 'tool_task');
        $this->assertSame(['OK', 'OK'], array_column(site_health::checks(), 'chip'));

        $DB->set_field('task_scheduled', 'faildelay', DAYSECS, ['classname' => '\core\task\session_cleanup_task']);
        set_config('lastcronstart', time() - 2 * DAYSECS, 'tool_task');
        $rows = site_health::checks();
        $this->assertSame(['danger', 'danger'], array_column($rows, 'tone'));
        $this->assertNotEmpty($rows[0]['url']);
    }

    public function test_only_administrators_can_run_the_checks(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        site_health::checks();
    }
}
