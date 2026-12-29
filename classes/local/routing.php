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
 * Opt-in routing for ordinary Dashboard visits.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core\hook\output\before_http_headers;
use core\url;

/**
 * Keeps Moodle in control of login, account setup and dashboard editing.
 */
final class routing {
    /**
     * Redirect only a plain interactive Dashboard request.
     *
     * @param before_http_headers $hook Hook dispatched before HTTP headers are sent.
     */
    public static function dashboard(before_http_headers $hook): void {
        global $PAGE;
        static $redirecting = false;

        if (CLI_SCRIPT || $redirecting || $_SERVER['REQUEST_METHOD'] !== 'GET') {
            return;
        }
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        if (self::replaces($PAGE, $query)) {
            $redirecting = true;
            redirect(new url('/local/hnddashboard/index.php'));
        }
        if (self::starts_own_dashboard($PAGE, $query)) {
            $redirecting = true;
            redirect(new url('/my/index.php', ['edit' => 1]));
        }
    }

    /**
     * Whether this page is a person's Moodle Dashboard.
     *
     * The default Dashboard that administrators set up for everyone has the same page type at another address.
     *
     * @param \moodle_page $page Page that is about to be shown.
     * @return bool
     */
    private static function is_dashboard(\moodle_page $page): bool {
        return $page->pagetype === 'my-index' && $page->pagelayout === 'mydashboard'
            && $page->url->compare(new url('/my/index.php'), URL_MATCH_BASE)
            && isloggedin() && !isguestuser();
    }

    /**
     * Whether this page is the Moodle Dashboard and this person should get the plugin's page in its place.
     *
     * Moodle keeps edit mode on from one page to the next, so edit mode alone does not mean that someone wants to
     * change the Moodle Dashboard. They ask for that with /my/index.php?edit=1, and it lasts until they turn editing off.
     *
     * @param \moodle_page $page Page that is about to be shown.
     * @param string $query Query string of the request.
     * @return bool
     */
    public static function replaces(\moodle_page $page, string $query): bool {
        global $SESSION, $USER;
        // Editing can be turned off on any page, and turning it on again later is not a wish to change the Dashboard.
        if (empty($USER->editing)) {
            unset($SESSION->local_hnddashboard_editing);
        }
        if (!self::is_dashboard($page) || !get_config('local_hnddashboard', 'enabled')) {
            return false;
        }
        $editing = $page->user_is_editing();
        if ($query !== '') {
            parse_str($query, $params);
            if ($editing && !empty($params['edit'])) {
                $SESSION->local_hnddashboard_editing = true;
            }
            return false;
        }
        if ($editing && !empty($SESSION->local_hnddashboard_editing)) {
            return false;
        }
        // Someone without a page of their own, such as a manager who is not enrolled anywhere, keeps the Moodle Dashboard.
        return is_siteadmin() || dashboard::views();
    }

    /**
     * Give someone who wants to edit their Moodle Dashboard a page of their own, if they have never opened it.
     *
     * Moodle makes that page on the first visit without edit=1, and turns editing off when it does. Without a page of
     * their own, the first block they add would be lost.
     *
     * @param \moodle_page $page Page that is about to be shown.
     * @param string $query Query string of the request.
     * @return bool Whether a page was made, so that the Dashboard has to be opened again.
     */
    public static function starts_own_dashboard(\moodle_page $page, string $query): bool {
        global $CFG, $USER;
        parse_str($query, $params);
        if (
            empty($params['edit']) || !empty($CFG->forcedefaultmymoodle)
                || !self::is_dashboard($page) || !$page->user_is_editing()
        ) {
            return false;
        }
        require_once($CFG->dirroot . '/my/lib.php');
        $current = my_get_page((int)$USER->id, MY_PAGE_PRIVATE);
        return $current && !$current->userid && my_copy_page((int)$USER->id, MY_PAGE_PRIVATE);
    }
}
