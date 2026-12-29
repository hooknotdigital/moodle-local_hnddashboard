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
 * Read-only inventory of optional sources.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Discover optional components using Moodle-owned metadata only.
 */
final class integrations {
    /** Map of Frankenstyle component names to their dashboard adapter classes. */
    private const CONNECTORS = [
        'mod_attendance' => attendance::class,
        'mod_customcert' => certificates::class,
        'mod_zoom' => zoom::class,
        'mod_checklist' => checklist::class,
        'block_completion_progress' => completion_progress::class,
        'mod_questionnaire' => questionnaire::class,
        'block_xp' => xp::class,
        'mod_h5pactivity' => h5p::class,
        'mod_bigbluebuttonbn' => bigbluebutton::class,
    ];

    /**
     * Per-request cache of schema and API checks keyed by component name.
     *
     * @var array
     */
    private static array $reqcache = [];

    /**
     * Test-only requirement overrides keyed by component name.
     *
     * @var array
     */
    private static array $testrequirements = [];

    /**
     * Clear cached requirement check results and any test overrides.
     */
    public static function reset_caches(): void {
        self::$reqcache = [];
        self::$testrequirements = [];
    }

    /**
     * Override declared connector requirements during PHPUnit tests only.
     *
     * @param string $component Frankenstyle component name.
     * @param array|null $requirements Override specification, or null to clear.
     */
    public static function set_test_requirements(string $component, ?array $requirements): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test requirement overrides are only available in PHPUnit.');
        }
        if ($requirements === null) {
            unset(self::$testrequirements[$component]);
        } else {
            self::$testrequirements[$component] = $requirements;
        }
        unset(self::$reqcache[$component]);
    }

    /**
     * Return declared minimum version, tested version (not for activities that are part of Moodle), and schema/API requirements.
     *
     * @param string $component Frankenstyle component name.
     * @return array|null
     */
    public static function requirements_for(string $component): ?array {
        if (isset(self::$testrequirements[$component])) {
            return self::$testrequirements[$component];
        }
        $class = self::CONNECTORS[$component] ?? null;
        return $class ? $class::requirements() : null;
    }

    /**
     * Run a provider adapter inside a local error boundary so one failing source cannot break the dashboard.
     *
     * @param string $source Provider identifier for developer debugging.
     * @param callable $callback Adapter callback to execute.
     * @param mixed $fallback Value returned when the callback throws.
     * @return mixed
     */
    public static function guard(string $source, callable $callback, mixed $fallback = []): mixed {
        try {
            return $callback();
        } catch (\Throwable $error) {
            debugging("local_hnddashboard skipped $source: " . $error->getMessage(), DEBUG_DEVELOPER);
            return $fallback;
        }
    }

    /**
     * Check whether a provider is enabled, meets the minimum version, and exposes every required table, column, class, and method.
     *
     * @param string $component Frankenstyle component name.
     * @param int|null $minversion Optional caller-enforced minimum version.
     * @return bool
     */
    public static function supports(string $component, ?int $minversion = null): bool {
        $info = \core_plugin_manager::instance()->get_plugin_info($component);
        if (!$info || !$info->is_enabled() || $info->get_status() !== \core_plugin_manager::PLUGIN_STATUS_UPTODATE) {
            return false;
        }
        $reqs = self::requirements_for($component);
        if ($reqs === null) {
            return $minversion !== null && (int)$info->versiondb >= $minversion;
        }
        $minimum = $minversion !== null ? max($minversion, (int)$reqs['minversion']) : (int)$reqs['minversion'];
        if ((int)$info->versiondb < $minimum) {
            return false;
        }
        return self::requirements_met($component, $reqs);
    }

    /**
     * Check whether a class or interface exists and exposes all required methods.
     *
     * @param string $class Fully qualified class or interface name.
     * @param array $methods Required method names.
     * @return bool
     */
    private static function class_has_methods(string $class, array $methods): bool {
        if (!class_exists($class) && !interface_exists($class)) {
            return false;
        }
        foreach ($methods as $method) {
            if (!method_exists($class, $method)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Verify required database tables/columns and PHP classes/methods once per request.
     *
     * @param string $component Frankenstyle component name.
     * @param array $reqs Requirement map for the component.
     * @return bool
     */
    private static function requirements_met(string $component, array $reqs): bool {
        if (array_key_exists($component, self::$reqcache)) {
            return self::$reqcache[$component];
        }
        $ok = self::guard($component, static function () use ($reqs): bool {
            $tables = $reqs['tables'] ?? [];
            if ($tables) {
                global $DB;
                $manager = $DB->get_manager();
                foreach ($tables as $table => $columns) {
                    if (!$manager->table_exists($table)) {
                        return false;
                    }
                    foreach ($columns as $column) {
                        if (!$manager->field_exists($table, $column)) {
                            return false;
                        }
                    }
                }
            }
            foreach ($reqs['classes'] ?? [] as $class => $methods) {
                if (!self::class_has_methods($class, $methods)) {
                    return false;
                }
            }
            foreach ($reqs['anyclasses'] ?? [] as $alternatives) {
                $matched = false;
                foreach ($alternatives as $class => $methods) {
                    if (self::class_has_methods($class, $methods)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return false;
                }
            }
            return true;
        }, false);
        self::$reqcache[$component] = $ok;
        return $ok;
    }

    /**
     * Admin inventory reporting install state, compatibility status, and instance counts.
     *
     * @return array
     */
    public static function inventory(): array {
        global $DB;
        require_admin();
        $activities = $DB->get_records_sql("SELECT m.name, m.visible, COUNT(cm.id) AS instances
                                             FROM {modules} m
                                        LEFT JOIN {course_modules} cm ON cm.module = m.id AND cm.deletioninprogress = 0
                                         GROUP BY m.name, m.visible");
        $blocks = $DB->get_records_sql("SELECT b.name, b.visible, COUNT(bi.id) AS instances
                                         FROM {block} b
                                    LEFT JOIN {block_instances} bi ON bi.blockname = b.name
                                     GROUP BY b.name, b.visible");
        $rows = [];
        foreach (array_keys(self::CONNECTORS) as $component) {
            [$type, $name] = explode('_', $component, 2);
            $plugin = \core_plugin_manager::instance()->get_plugin_info($component);
            $entry = ($type === 'mod' ? $activities : $blocks)[$name] ?? null;
            $reqs = self::requirements_for($component);
            $instances = (int)($entry->instances ?? 0);
            $url = '';
            $actionlabel = '';
            if (!$plugin) {
                $status = get_string('sourcemissing', 'local_hnddashboard');
                if (!in_array($component, ['mod_h5pactivity', 'mod_bigbluebuttonbn'])) {
                    $url = 'https://marketplace.moodle.com/plugins/' . $component;
                    $actionlabel = get_string('discover', 'local_hnddashboard');
                }
            } else if ($plugin->get_status() !== \core_plugin_manager::PLUGIN_STATUS_UPTODATE || !$entry) {
                $status = get_string('sourceupgrade', 'local_hnddashboard', $instances);
            } else if (!$entry->visible) {
                $status = get_string('sourcedisabled', 'local_hnddashboard', $instances);
            } else if ((int)$plugin->versiondb < (int)$reqs['minversion']) {
                // The version the dashboard needs may not exist for this Moodle, and then looking for an update is no help.
                $minmoodle = $reqs['minmoodle'] ?? '';
                $status = $minmoodle && version_compare((string)moodle_major_version(), $minmoodle, '<')
                    ? get_string('sourceoffneedsmoodle', 'local_hnddashboard', $minmoodle)
                    : get_string('sourceofftooold', 'local_hnddashboard', (int)$reqs['minversion']);
            } else if (
                !self::guard(
                    $component,
                    static fn(): bool => self::requirements_met($component, $reqs),
                    false
                )
            ) {
                $status = get_string('sourceoffmissing', 'local_hnddashboard');
            } else if (
                ($component === 'mod_zoom' && !self::guard('mod_zoom', static fn() => zoom::has_credentials(), false))
                    || (
                        $component === 'mod_bigbluebuttonbn'
                        && !self::guard('mod_bigbluebuttonbn', static fn() => bigbluebutton::has_service_config(), false)
                    )
            ) {
                $status = get_string('sourcesetup', 'local_hnddashboard');
                $url = (new \core\url('/admin/settings.php', ['section' => 'modsetting' . $name]))->out(false);
                $actionlabel = get_string('configureplugin', 'local_hnddashboard');
            } else {
                $base = get_string($instances ? 'sourceinstances' : 'sourceunused', 'local_hnddashboard', $instances);
                $version = (int)$plugin->versiondb;
                // An activity that is part of Moodle has the version of that Moodle, so there is no other to compare it with.
                $tested = (int)($reqs['testedversion'] ?? 0);
                if (!$tested) {
                    $status = get_string('sourceworking', 'local_hnddashboard', $base);
                } else if ($version === $tested) {
                    $status = get_string('sourceworkingtested', 'local_hnddashboard', $base);
                } else {
                    $label = $version > $tested ? 'sourceworkingnewer' : 'sourceworkingolder';
                    $status = get_string($label, 'local_hnddashboard', (object)['base' => $base, 'tested' => $tested]);
                }
            }
            $rows[] = [
                'name' => get_string($component, 'local_hnddashboard'),
                'status' => $status,
                'url' => $url,
                'actionlabel' => $actionlabel,
            ];
        }
        return $rows;
    }
}
