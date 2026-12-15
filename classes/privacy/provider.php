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
 * Privacy declaration and user preference export.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;
use local_hnddashboard\local\layout;
use local_hnddashboard\local\period;
use local_hnddashboard\local\recent_updates;

/**
 * Declares the user preferences the dashboard stores: the last visit to each page, the chosen period and the arranged cards.
 */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\user_preference_provider {
    /**
     * Describe the stored user preferences.
     *
     * @param collection $collection Metadata collection to populate.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_user_preference(recent_updates::PREF_PREFIX . 'student', 'privacy:metadata:visitstudent');
        $collection->add_user_preference(recent_updates::PREF_PREFIX . 'teacher', 'privacy:metadata:visitteacher');
        $collection->add_user_preference(period::PREFERENCE, 'privacy:metadata:period');
        foreach (layout::views() as $view) {
            $collection->add_user_preference(layout::PREF_PREFIX . $view, 'privacy:metadata:layout' . $view);
        }
        return $collection;
    }

    /**
     * Export the stored preferences of one user.
     *
     * @param int $userid User ID whose preferences are exported.
     */
    public static function export_user_preferences(int $userid): void {
        foreach (['student' => 'privacy:metadata:visitstudent', 'teacher' => 'privacy:metadata:visitteacher'] as $view => $label) {
            $name = recent_updates::PREF_PREFIX . $view;
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                writer::export_user_preference(
                    'local_hnddashboard',
                    $name,
                    transform::datetime((int)$value),
                    get_string($label, 'local_hnddashboard')
                );
            }
        }
        $choice = get_user_preferences(period::PREFERENCE, null, $userid);
        if ($choice !== null) {
            writer::export_user_preference(
                'local_hnddashboard',
                period::PREFERENCE,
                period::valid($choice) ? get_string('period' . $choice, 'local_hnddashboard') : $choice,
                get_string('privacy:metadata:period', 'local_hnddashboard')
            );
        }
        foreach (layout::views() as $view) {
            $layout = get_user_preferences(layout::PREF_PREFIX . $view, null, $userid);
            if ($layout !== null) {
                writer::export_user_preference(
                    'local_hnddashboard',
                    layout::PREF_PREFIX . $view,
                    $layout,
                    get_string('privacy:metadata:layout' . $view, 'local_hnddashboard')
                );
            }
        }
    }
}
