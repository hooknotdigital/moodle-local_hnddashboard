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
 * Whether scheduled tasks are running.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

use core\check\check;
use core\check\result;

/**
 * Shows the result of two of Moodle's own system checks.
 */
final class site_health {
    /**
     * Run the checks.
     *
     * @return array Template rows.
     */
    public static function checks(): array {
        require_admin();
        return [
            self::row('healthcron', new \tool_task\check\cronrunning()),
            self::row('healthtasks', new \tool_task\check\maxfaildelay()),
        ];
    }

    /**
     * Turn one check into a row with a colour and a word for its result.
     *
     * @param string $name Language string for the row.
     * @param check $check Core system check.
     * @return array
     */
    private static function row(string $name, check $check): array {
        [$tone, $label] = match ($check->get_result()->get_status()) {
            result::OK => ['ok', 'healthok'],
            result::INFO => ['info', 'healthinfo'],
            result::WARNING => ['warn', 'healthwarning'],
            result::ERROR, result::CRITICAL => ['danger', 'healthproblem'],
            default => ['neutral', 'healthunknown'],
        };
        return row::make([
            'name' => get_string($name, 'local_hnddashboard'),
            'url' => $check->get_action_link()?->url->out(false) ?? '',
            'chip' => get_string($label, 'local_hnddashboard'),
            'tone' => $tone,
        ]);
    }
}
