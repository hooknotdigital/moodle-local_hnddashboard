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
 * Local error boundary and degraded-provider isolation tests.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;

#[\PHPUnit\Framework\Attributes\CoversClass(integrations::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(dashboard::class)]
/**
 * Confirm individual adapter failures or version mismatches never abort the core dashboard or sibling sources.
 *
 * @covers \local_hnddashboard\local\integrations
 * @covers \local_hnddashboard\local\dashboard
 */
final class error_boundary_test extends \advanced_testcase {
    public function test_guard_isolates_exceptions_and_errors_with_debug_notice(): void {
        $this->resetAfterTest();

        $ok = integrations::guard('mod_zoom', static fn(): array => ['id' => 1], []);
        $this->assertSame(['id' => 1], $ok);
        $this->assertDebuggingNotCalled();

        $fromexception = integrations::guard('mod_customcert', static function (): array {
            throw new \RuntimeException('simulated table drift');
        }, ['fallback']);
        $this->assertSame(['fallback'], $fromexception);
        $this->assertDebuggingCalled('local_hnddashboard skipped mod_customcert: simulated table drift', DEBUG_DEVELOPER);

        $fromerror = integrations::guard('mod_checklist', static function (): ?array {
            throw new \TypeError('simulated signature mismatch');
        }, null);
        $this->assertNull($fromerror);
        $this->assertDebuggingCalled('local_hnddashboard skipped mod_checklist: simulated signature mismatch', DEBUG_DEVELOPER);
    }

    public function test_pending_upgrade_or_disabled_provider_omits_source_without_blocking_siblings(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Resilient Botany', 'enablecompletion' => 1]);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');

        $now = time();
        $gen->create_module('assign', [
            'course' => $course->id,
            'name' => 'Core field worksheet',
            'duedate' => $now + DAYSECS,
        ]);
        $h5p = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Leaf key check',
            'enabletracking' => 1,
            'grade' => 0,
        ]);
        $GLOBALS['DB']->insert_record('h5pactivity_attempts', (object)[
            'h5pactivityid' => $h5p->id,
            'userid' => $student->id,
            'timecreated' => $now - 60,
            'timemodified' => $now - 60,
            'attempt' => 1,
            'rawscore' => 2,
            'maxscore' => 2,
            'scaled' => 1.0,
            'duration' => 10,
            'completion' => 1,
            'success' => 1,
        ]);

        // Put an optional provider into an explicit upgrade-pending state when present on disk.
        $zoom = \core_plugin_manager::instance()->get_plugin_info('mod_zoom');
        if ($zoom) {
            set_config('clientid', 'cid', 'zoom');
            set_config('clientsecret', 'csec', 'zoom');
            set_config('accountid', 'aid', 'zoom');
            set_config('version', (int)$zoom->versiondisk - 1, 'mod_zoom');
            \core_plugin_manager::reset_caches();
            $inventory = array_column(integrations::inventory(), null, 'name');
            $zoomlabel = get_string('mod_zoom', 'local_hnddashboard');
            $this->assertSame(get_string('sourceupgrade', 'local_hnddashboard', 0), $inventory[$zoomlabel]['status']);
            $this->assertFalse(integrations::supports('mod_zoom', \local_hnddashboard\local\zoom::VERSION));
        }

        // Disable Questionnaire cleanly if installed while keeping H5P and core Priority active.
        $qinfo = \core_plugin_manager::instance()->get_plugin_info('mod_questionnaire');
        if ($qinfo) {
            $GLOBALS['DB']->set_field('modules', 'visible', 0, ['name' => 'questionnaire']);
            \core_plugin_manager::reset_caches();
        }

        $this->setUser($student);
        $data = dashboard::for_user('student');
        $this->assertSame('student', $data['view']);
        $this->assertSame('Resilient Botany', $data['courses'][0]['name']);
        $this->assertSame('Core field worksheet is due', $data['priority']['name']);
        $this->assertSame('Leaf key check', $data['h5p']['items'][0]['name']);
        $this->assertEmpty($data['meetings'] ?? []);
        $this->assertArrayNotHasKey('questionnaire', $data);
    }
}
