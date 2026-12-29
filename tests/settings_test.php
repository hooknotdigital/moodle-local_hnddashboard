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
 * Tests for the settings page.
 *
 * @package    local_hnddashboard
 * @category   test
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Check what an administrator reads next to the main switch.
 *
 * @coversNothing
 */
final class settings_test extends \advanced_testcase {
    /**
     * Description of the main switch.
     *
     * @return string
     */
    private static function description(): string {
        $page = admin_get_root(true, true)->locate('local_hnddashboard');
        return (string)$page->settings->local_hnddashboardenabled->description;
    }

    public function test_the_main_switch_links_to_the_preview_and_warns_when_it_has_no_effect(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabledashboard', 1);
        $this->assertStringContainsString('/local/hnddashboard/index.php', self::description());
        $this->assertStringContainsString('/my/index.php?edit=1', self::description());
        $this->assertStringNotContainsString('section=navigation', self::description());
        set_config('enabledashboard', 0);
        $this->assertStringContainsString('section=navigation', self::description());
    }
}
