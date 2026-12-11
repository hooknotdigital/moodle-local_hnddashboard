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

        if (CLI_SCRIPT || $redirecting || $PAGE->pagetype !== 'my-index' || $PAGE->pagelayout !== 'mydashboard') {
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !empty($_SERVER['QUERY_STRING']) || $PAGE->user_is_editing()) {
            return;
        }
        if (isloggedin() && !isguestuser() && get_config('local_hnddashboard', 'enabled')) {
            $redirecting = true;
            redirect(new url('/local/hnddashboard/index.php'));
        }
    }
}
