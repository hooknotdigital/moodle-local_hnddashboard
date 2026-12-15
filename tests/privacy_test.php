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
 * Privacy API and uninstall cleanup tests.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use local_hnddashboard\local\layout;
use local_hnddashboard\local\period;
use local_hnddashboard\local\recent_updates;
use local_hnddashboard\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
/**
 * Verify Moodle Privacy API metadata/export compliance and uninstall user-preference cleanup.
 *
 * @covers \local_hnddashboard\privacy\provider
 */
final class privacy_test extends provider_testcase {
    public function test_metadata_declares_every_stored_preference(): void {
        $collection = new collection('local_hnddashboard');
        $result = provider::get_metadata($collection);
        $items = $result->get_collection();
        $names = [];
        foreach ($items as $item) {
            $names[] = $item->get_name();
        }
        $this->assertEqualsCanonicalizing([
            recent_updates::PREF_PREFIX . 'student',
            recent_updates::PREF_PREFIX . 'teacher',
            period::PREFERENCE,
            layout::PREF_PREFIX . 'student',
            layout::PREF_PREFIX . 'teacher',
            layout::PREF_PREFIX . 'admin',
        ], $names);
    }

    public function test_export_user_preferences_and_uninstall_cleanup(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/local/hnddashboard/db/uninstall.php');

        $gen = $this->getDataGenerator();
        $alice = $gen->create_user();
        $bob = $gen->create_user();

        // Unset preferences produce no privacy export records.
        provider::export_user_preferences((int)$alice->id);
        $writer = writer::with_context(\context_system::instance());
        $prefs = $writer->get_user_preferences('local_hnddashboard');
        $this->assertEmpty((array)$prefs);

        // Visit times, a chosen period and an unrelated preference.
        $studentvisit = 1764600000;
        $teachervisit = 1764686400;
        set_user_preference(recent_updates::PREF_PREFIX . 'student', $studentvisit, $alice->id);
        set_user_preference(recent_updates::PREF_PREFIX . 'teacher', $teachervisit, $alice->id);
        set_user_preference(recent_updates::PREF_PREFIX . 'student', $studentvisit, $bob->id);
        set_user_preference(period::PREFERENCE, 'month', $alice->id);
        set_user_preference(layout::PREF_PREFIX . 'teacher', 'courses,-updates', $alice->id);
        set_user_preference('other_plugin_flag', 'keep', $alice->id);

        writer::reset();
        provider::export_user_preferences((int)$alice->id);
        $exported = (array)writer::with_context(\context_system::instance())->get_user_preferences('local_hnddashboard');
        $this->assertArrayHasKey(recent_updates::PREF_PREFIX . 'student', $exported);
        $this->assertArrayHasKey(recent_updates::PREF_PREFIX . 'teacher', $exported);
        $this->assertStringContainsString('Learning dashboard', $exported[recent_updates::PREF_PREFIX . 'student']->description);
        $this->assertStringContainsString('Teaching dashboard', $exported[recent_updates::PREF_PREFIX . 'teacher']->description);

        $this->assertSame('Month', $exported[period::PREFERENCE]->value);
        $this->assertSame('courses,-updates', $exported[layout::PREF_PREFIX . 'teacher']->value);
        $this->assertStringContainsString('Teaching dashboard', $exported[layout::PREF_PREFIX . 'teacher']->description);
        $this->assertArrayNotHasKey(layout::PREF_PREFIX . 'student', $exported);

        // Uninstalling removes the dashboard's preferences for every user and keeps the others.
        $this->assertTrue(xmldb_local_hnddashboard_uninstall());
        $this->assertSame(0, $DB->count_records_select(
            'user_preferences',
            $DB->sql_like('name', ':prefix'),
            ['prefix' => 'local_hnddashboard%']
        ));
        $this->assertSame('keep', get_user_preferences('other_plugin_flag', null, $alice->id));
    }
}
