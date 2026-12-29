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
 * Provider compatibility, schema/API verification, caching, and admin inventory tests.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\attendance;
use local_hnddashboard\local\certificates;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\integrations;
use local_hnddashboard\local\questionnaire;
use mod_h5pactivity\local\manager;

#[\PHPUnit\Framework\Attributes\CoversClass(integrations::class)]
/**
 * Verify minimum-version gating, missing column/method rejection, request caching, and admin inventory labels.
 *
 * @covers \local_hnddashboard\local\integrations
 */
final class integrations_test extends \advanced_testcase {
    protected function tearDown(): void {
        integrations::reset_caches();
        parent::tearDown();
    }

    public function test_version_gating_missing_requirements_and_inventory_states(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        integrations::reset_caches();

        $info = \core_plugin_manager::instance()->get_plugin_info('mod_h5pactivity');
        $this->assertNotNull($info);
        $installed = (int)$info->versiondb;
        $label = get_string('mod_h5pactivity', 'local_hnddashboard');
        $reqs = integrations::requirements_for('mod_h5pactivity');
        $this->assertIsArray($reqs);

        set_config('showh5p', 1, 'local_hnddashboard');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Compatibility Botany']);
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $course->id, 'student');
        $h5p = $gen->create_module('h5pactivity', [
            'course' => $course->id,
            'name' => 'Field taxonomy check',
            'enabletracking' => 1,
            'grade' => 0,
        ]);
        $now = time();
        $DB->insert_record('h5pactivity_attempts', (object)[
            'h5pactivityid' => $h5p->id,
            'userid' => $student->id,
            'timecreated' => $now - 60,
            'timemodified' => $now - 60,
            'attempt' => 1,
            'rawscore' => 1,
            'maxscore' => 1,
            'scaled' => 1.0,
            'duration' => 10,
            'completion' => 1,
            'success' => 1,
        ]);

        // H5P comes with Moodle, so its version is not compared with one of another Moodle.
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string('sourceworking', 'local_hnddashboard', get_string('sourceinstances', 'local_hnddashboard', 1)),
            $inventory[$label]['status']
        );

        // 1. Exact / tested version: card is on and inventory reports working (tested version).
        integrations::set_test_requirements('mod_h5pactivity', ['testedversion' => $installed] + $reqs);
        $this->assertTrue(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string('sourceworkingtested', 'local_hnddashboard', get_string('sourceinstances', 'local_hnddashboard', 1)),
            $inventory[$label]['status']
        );
        // Only what the dashboard reads is listed.
        $this->assertCount(9, $inventory);
        $this->setUser($student);
        $this->assertSame('Field taxonomy check', dashboard::for_user('student')['h5p']['items'][0]['name']);

        // 2. Older than minimum: card is off and inventory names the minimum version.
        $this->setAdminUser();
        $minimum = $installed + 1;
        integrations::set_test_requirements('mod_h5pactivity', [
            'minversion' => $minimum,
            'testedversion' => $minimum,
        ] + $reqs);
        $this->assertFalse(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(get_string('sourceofftooold', 'local_hnddashboard', $minimum), $inventory[$label]['status']);
        // When that version needs a later Moodle, the inventory says so instead.
        foreach (['4.5' => 'sourceofftooold', '99.0' => 'sourceoffneedsmoodle'] as $minmoodle => $string) {
            integrations::set_test_requirements('mod_h5pactivity', [
                'minversion' => $minimum,
                'testedversion' => $minimum,
                'minmoodle' => $minmoodle,
            ] + $reqs);
            $inventory = array_column(integrations::inventory(), null, 'name');
            $this->assertSame(
                get_string($string, 'local_hnddashboard', $string === 'sourceofftooold' ? $minimum : $minmoodle),
                $inventory[$label]['status']
            );
        }
        $this->setUser($student);
        $this->assertArrayNotHasKey('h5p', dashboard::for_user('student'));

        // 3. Newer than tested (all requirements met): card stays on and inventory names the tested version.
        $this->setAdminUser();
        $tested = $installed - 1;
        integrations::set_test_requirements('mod_h5pactivity', [
            'minversion' => $installed - 2,
            'testedversion' => $tested,
        ] + $reqs);
        $this->assertTrue(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string('sourceworkingnewer', 'local_hnddashboard', (object)[
                'base' => get_string('sourceinstances', 'local_hnddashboard', 1),
                'tested' => $tested,
            ]),
            $inventory[$label]['status']
        );
        $this->setUser($student);
        $this->assertSame('Field taxonomy check', dashboard::for_user('student')['h5p']['items'][0]['name']);

        // 4. Newer with a missing column: card is off and inventory says something it needs is missing.
        $this->setAdminUser();
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('h5pactivity');
        $field = new \xmldb_field('reviewmode', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '1', 'grademethod');
        $dbman->drop_field($table, $field);
        try {
            integrations::reset_caches();
            integrations::set_test_requirements('mod_h5pactivity', [
                'minversion' => $installed - 2,
                'testedversion' => $tested,
            ] + $reqs);
            $this->assertFalse(integrations::supports('mod_h5pactivity'));
            $inventory = array_column(integrations::inventory(), null, 'name');
            $this->assertSame(get_string('sourceoffmissing', 'local_hnddashboard'), $inventory[$label]['status']);
            $this->setUser($student);
            $this->assertArrayNotHasKey('h5p', dashboard::for_user('student'));
        } finally {
            $dbman->add_field($table, $field);
            integrations::reset_caches();
        }

        // 5. Newer with a missing method: card is off and inventory says something it needs is missing.
        $this->setAdminUser();
        $missingmethodreqs = $reqs;
        $missingmethodreqs['minversion'] = $installed - 2;
        $missingmethodreqs['testedversion'] = $tested;
        $missingmethodreqs['classes'][manager::class][] = 'nonexistent_dashboard_method';
        integrations::set_test_requirements('mod_h5pactivity', $missingmethodreqs);
        $this->assertFalse(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(get_string('sourceoffmissing', 'local_hnddashboard'), $inventory[$label]['status']);
        $this->setUser($student);
        $this->assertArrayNotHasKey('h5p', dashboard::for_user('student'));

        // 6. Older than tested but >= minimum: card stays on and inventory does not call it tested.
        $this->setAdminUser();
        $futuretested = $installed + 1;
        integrations::set_test_requirements('mod_h5pactivity', [
            'minversion' => $installed - 1,
            'testedversion' => $futuretested,
        ] + $reqs);
        $this->assertTrue(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string('sourceworkingolder', 'local_hnddashboard', (object)[
                'base' => get_string('sourceinstances', 'local_hnddashboard', 1),
                'tested' => $futuretested,
            ]),
            $inventory[$label]['status']
        );
        $this->setUser($student);
        $this->assertSame('Field taxonomy check', dashboard::for_user('student')['h5p']['items'][0]['name']);
    }

    /**
     * Verify branch minimum/tested versions and anyclasses fallback support for legacy provider APIs.
     */
    public function test_branch_minimums_and_alternative_class_requirements(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        integrations::reset_caches();

        $attreqs = integrations::requirements_for('mod_attendance');
        $this->assertSame(attendance::VERSION, $attreqs['minversion']);
        $this->assertSame(2024082405, $attreqs['minversion']);
        $this->assertSame(attendance::TESTED_VERSION, $attreqs['testedversion']);
        $this->assertSame(2026111201, $attreqs['testedversion']);

        $certreqs = integrations::requirements_for('mod_customcert');
        $this->assertSame(certificates::VERSION, $certreqs['minversion']);
        $this->assertSame(2025041419, $certreqs['minversion']);
        $this->assertSame(certificates::TESTED_VERSION, $certreqs['testedversion']);
        $this->assertSame(2026100505, $certreqs['testedversion']);

        $qreqs = integrations::requirements_for('mod_questionnaire');
        $this->assertSame(questionnaire::VERSION, $qreqs['minversion']);
        $this->assertSame(2026113102, $qreqs['minversion']);
        $this->assertSame(2026113102, $qreqs['testedversion']);

        // Alternative class matching: one valid class/method pair satisfies anyclasses; missing all fails.
        $h5pinfo = \core_plugin_manager::instance()->get_plugin_info('mod_h5pactivity');
        $h5preqs = integrations::requirements_for('mod_h5pactivity');
        $h5plabel = get_string('mod_h5pactivity', 'local_hnddashboard');
        integrations::set_test_requirements('mod_h5pactivity', [
            'testedversion' => (int)$h5pinfo->versiondb,
            'classes' => [],
            'anyclasses' => [
                [
                    'local_hnddashboard_absent_provider_class' => ['get_certificates_for_user'],
                    manager::class => ['can_view_own_attempts'],
                ],
            ],
        ] + $h5preqs);
        $this->assertTrue(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(
            get_string('sourceworkingtested', 'local_hnddashboard', get_string('sourceunused', 'local_hnddashboard')),
            $inventory[$h5plabel]['status']
        );

        integrations::set_test_requirements('mod_h5pactivity', [
            'classes' => [],
            'anyclasses' => [
                [
                    'local_hnddashboard_absent_provider_class' => ['get_certificates_for_user'],
                    manager::class => ['nonexistent_dashboard_method'],
                ],
            ],
        ] + $h5preqs);
        $this->assertFalse(integrations::supports('mod_h5pactivity'));
        $inventory = array_column(integrations::inventory(), null, 'name');
        $this->assertSame(get_string('sourceoffmissing', 'local_hnddashboard'), $inventory[$h5plabel]['status']);

        $certinfo = \core_plugin_manager::instance()->get_plugin_info('mod_customcert');
        // The certificate plugin for Moodle 4.5 is older than the one the dashboard reads.
        $supported = $certinfo && (int)$certinfo->versiondb >= $certreqs['minversion'];
        if ($supported && $certinfo->is_enabled() && $certinfo->get_status() === \core_plugin_manager::PLUGIN_STATUS_UPTODATE) {
            $certlabel = get_string('mod_customcert', 'local_hnddashboard');
            // Simulate 5.0 customcert (certificate_repository absent, certificate::get_certificates_for_user present).
            integrations::set_test_requirements('mod_customcert', [
                'anyclasses' => [
                    [
                        'mod_customcert\\service\\missing_certificate_repository' => ['get_certificates_for_user'],
                        \mod_customcert\certificate::class => ['get_certificates_for_user'],
                    ],
                ],
            ] + $certreqs);
            $this->assertTrue(integrations::supports('mod_customcert'));

            // Older allowed customcert build must not be labelled as tested.
            $futuretested = (int)$certinfo->versiondb + 1;
            integrations::set_test_requirements('mod_customcert', [
                'minversion' => 2025041419,
                'testedversion' => $futuretested,
            ] + $certreqs);
            $inventory = array_column(integrations::inventory(), null, 'name');
            $this->assertSame(
                get_string('sourceworkingolder', 'local_hnddashboard', (object)[
                    'base' => get_string('sourceunused', 'local_hnddashboard'),
                    'tested' => $futuretested,
                ]),
                $inventory[$certlabel]['status']
            );
        }
        $this->assertNotNull($h5pinfo);
    }

    /**
     * Verify inventory() guards class-loading errors during requirements_met() and reports the source as off.
     */
    public function test_inventory_guards_class_load_failures_and_reports_source_off(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        integrations::reset_caches();

        $reqs = integrations::requirements_for('mod_h5pactivity');
        $label = get_string('mod_h5pactivity', 'local_hnddashboard');
        $broken = 'local_hnddashboard_broken_provider_for_inventory_test';
        $loader = static function (string $class) use ($broken): void {
            if ($class === $broken) {
                throw new \RuntimeException('simulated broken provider class');
            }
        };
        spl_autoload_register($loader);
        try {
            integrations::set_test_requirements('mod_h5pactivity', [
                'classes' => [$broken => ['check']],
            ] + $reqs);
            $inventory = array_column(integrations::inventory(), null, 'name');
            $this->assertDebuggingCalled(
                'local_hnddashboard skipped mod_h5pactivity: simulated broken provider class',
                DEBUG_DEVELOPER
            );
            $this->assertSame(get_string('sourceoffmissing', 'local_hnddashboard'), $inventory[$label]['status']);
            $this->assertFalse(integrations::supports('mod_h5pactivity'));
        } finally {
            spl_autoload_unregister($loader);
            integrations::reset_caches();
        }
    }

    public function test_supports_caches_requirement_checks_per_request(): void {
        global $DB;
        $this->resetAfterTest();
        integrations::reset_caches();

        $this->assertTrue(integrations::supports('mod_h5pactivity'));
        $before = $DB->perf_get_queries();
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(integrations::supports('mod_h5pactivity'));
        }
        $this->assertSame(0, $DB->perf_get_queries() - $before);
    }

    public function test_installed_connectors_satisfy_declared_requirements(): void {
        $this->resetAfterTest();
        integrations::reset_caches();

        $connectors = [
            'mod_attendance',
            'mod_customcert',
            'mod_zoom',
            'mod_checklist',
            'block_completion_progress',
            'mod_questionnaire',
            'block_xp',
            'mod_h5pactivity',
            'mod_bigbluebuttonbn',
        ];
        foreach ($connectors as $component) {
            $reqs = integrations::requirements_for($component);
            $this->assertIsArray($reqs, $component);
            // Only a plugin that is installed separately has a version to compare with.
            $core = in_array($component, ['mod_h5pactivity', 'mod_bigbluebuttonbn'], true);
            $this->assertSame(!$core, isset($reqs['testedversion']), $component);
            $info = \core_plugin_manager::instance()->get_plugin_info($component);
            if (!$info || !$info->is_enabled() || $info->get_status() !== \core_plugin_manager::PLUGIN_STATUS_UPTODATE) {
                continue;
            }
            // Questionnaire and Custom certificate for Moodle 4.5 are older than the ones the dashboard reads.
            if ((int)$info->versiondb < $reqs['minversion']) {
                $this->assertFalse(integrations::supports($component), "Too old, but used: $component");
            } else {
                $this->assertTrue(integrations::supports($component), "Declared requirements failed for $component");
            }
        }
    }
}
